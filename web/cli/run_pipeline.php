<?php
/**
 * Hourly pipeline for Windows Task Scheduler (or cron):
 * append synthetic readings -> predict -> raise alerts -> send Telegram alerts.
 *
 *   php web/cli/run_pipeline.php                 append one hour
 *   php web/cli/run_pipeline.php --catch-up      fill every missing hour up to now (max 168)
 *   php web/cli/run_pipeline.php --hours=3 --storm=SGR-TSM
 */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

$opts = getopt('', ['hours::', 'catch-up', 'storm::', 'storm-hours::']);
$args = isset($opts['catch-up']) ? ['--catch-up'] : ['--append-hours', (string) max(1, min(168, (int) ($opts['hours'] ?? 1)))];
if (!empty($opts['storm'])) {
    array_push($args, '--storm', (string) $opts['storm'], '--storm-hours', (string) max(1, (int) ($opts['storm-hours'] ?? 3)));
}

$started = microtime(true);
try {
    $run = Pipeline::advance($args);
} catch (Throwable $e) {
    Logger::log('ERROR', 'pipeline', 'Scheduled pipeline crashed: ' . $e->getMessage(), null, null);
    fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
}
echo $run['output'];
printf("Finished in %.1f s\n", microtime(true) - $started);
exit($run['ok'] ? 0 : 1);
