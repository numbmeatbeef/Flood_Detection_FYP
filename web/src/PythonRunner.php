<?php
declare(strict_types=1);

/** Runs the Python data / ML scripts from the admin pages and the CLI pipeline. */
final class PythonRunner
{
    /**
     * @return array{ok: bool, code: int, output: string, result: ?array, command: string}
     */
    public static function run(string $script, array $args = []): array
    {
        $allowed = ['generate_data.py', 'train_model.py', 'predict.py'];
        if (!in_array($script, $allowed, true)) {
            throw new InvalidArgumentException("Script not allowed: $script");
        }
        $dir = APP_ROOT . DIRECTORY_SEPARATOR . 'python';
        $python = Config::get('python', 'executable', 'python');
        $command = array_merge([$python, $dir . DIRECTORY_SEPARATOR . $script], array_map('strval', $args));

        @set_time_limit(0);
        ignore_user_abort(true);

        $env = getenv();
        $env['PYTHONIOENCODING'] = 'utf-8';
        $env['PYTHONUNBUFFERED'] = '1';
        $env['FLOOD_CONFIG'] = APP_ROOT . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'app.ini';

        // proc_open with an argument array bypasses the shell, so nothing needs escaping
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $dir, $env);
        if (!is_resource($process)) {
            throw new RuntimeException('Could not start Python. Check [python] executable in config/app.ini.');
        }
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $code = proc_close($process);

        $result = null;
        foreach (array_reverse(preg_split('/\R/', $output) ?: []) as $line) {
            if (str_starts_with(trim($line), 'RESULT ')) {
                $result = json_decode(substr(trim($line), 7), true);
                break;
            }
        }
        $display = $script . ' ' . implode(' ', array_map('strval', $args));
        Logger::log($code === 0 ? 'INFO' : 'ERROR', 'pipeline', "python $display exited with code $code",
            ['output' => mb_substr($output, -4000)]);

        return ['ok' => $code === 0, 'code' => $code, 'output' => $output, 'result' => $result, 'command' => $display];
    }
}
