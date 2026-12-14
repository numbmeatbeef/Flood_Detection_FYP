<?php
declare(strict_types=1);

/**
 * The hourly cycle: new readings -> predictions -> alerts -> Telegram Bot.
 * Used by the admin pages and by cli/run_pipeline.php (Windows Task Scheduler).
 */
final class Pipeline
{
    /**
     * @param string[] $generatorArgs e.g. ['--append-hours', '1'] or ['--catch-up']
     * @return array{ok: bool, code: int, command: string, output: string, result: ?array}
     */
    public static function advance(array $generatorArgs, ?int $userId = null): array
    {
        $user = $userId ? ['--user-id', (string) $userId] : [];
        $runs = [PythonRunner::run('generate_data.py', array_merge($generatorArgs, $user))];
        $summary = [];

        if ($runs[0]['ok']) {
            $runs[] = PythonRunner::run('predict.py', $user);
        }
        if (end($runs)['ok']) {
            $alerts = AlertService::generate();
            $emails = AlertService::dispatch();
            $summary = ['alerts' => $alerts, 'emails' => $emails];
        }
        return self::combine($runs, $summary);
    }

    /** Merge several runs into one record for display. */
    public static function combine(array $runs, array $summary = []): array
    {
        $output = '';
        foreach ($runs as $run) {
            $output .= '$ python ' . $run['command'] . "\n" . rtrim($run['output']) . "\n\n";
        }
        if (isset($summary['alerts'])) {
            $a = $summary['alerts'];
            $m = $summary['emails'];
            $output .= sprintf("Alerts raised: %d (public notifications %d, authority notifications %d)\n",
                $a['AlertsCreated'], $a['PublicNotifications'], $a['AuthorityNotifications']);
            $output .= sprintf("Telegram: %d sent, %d logged to outbox, %d skipped, %d failed\n", $m['sent'], $m['logged'], $m['skipped'] ?? 0, $m['failed']);
        }
        $last = end($runs);
        return [
            'ok'      => (bool) array_product(array_column($runs, 'ok')),
            'code'    => (int) $last['code'],
            'command' => implode(' + ', array_map(static fn($r) => strtok($r['command'], ' '), $runs)) . (isset($summary['alerts']) ? ' + alerts' : ''),
            'output'  => $output,
            'result'  => $summary + ['runs' => array_column($runs, 'result')],
        ];
    }
}
