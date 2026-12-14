<?php
declare(strict_types=1);

/** Reads config/app.ini (shared with the Python scripts). */
final class Config
{
    private static array $data = [];

    public static function load(string $path): void
    {
        if (!is_file($path)) {
            $msg = 'Configuration file not found. Copy config/app.example.ini to config/app.ini and edit it.';
            if (PHP_SAPI === 'cli') {
                fwrite(STDERR, $msg . PHP_EOL);
                exit(1);
            }
            http_response_code(500);
            exit($msg);
        }
        $parsed = parse_ini_file($path, true, INI_SCANNER_RAW);
        if ($parsed === false) {
            exit('config/app.ini could not be parsed. Check for unbalanced quotes.');
        }
        self::$data = $parsed;
    }

    public static function get(string $section, string $key, string $default = ''): string
    {
        $value = self::$data[$section][$key] ?? null;
        return $value === null ? $default : trim((string) $value);
    }

    public static function int(string $section, string $key, int $default = 0): int
    {
        $value = self::get($section, $key, (string) $default);
        return is_numeric($value) ? (int) $value : $default;
    }

    public static function bool(string $section, string $key, bool $default = false): bool
    {
        $value = strtolower(self::get($section, $key, $default ? '1' : '0'));
        return in_array($value, ['1', 'true', 'yes', 'on'], true);
    }
}
