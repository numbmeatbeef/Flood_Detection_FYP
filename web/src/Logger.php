<?php
declare(strict_types=1);

/** Writes to dbo.SystemLogs; falls back to a file if the database is unavailable. */
final class Logger
{
    public static function log(string $level, string $source, string $message, mixed $details = null, ?int $userId = -1): void
    {
        $userId = $userId === -1 ? (PHP_SAPI === 'cli' ? null : Auth::id()) : $userId;
        $json = $details === null ? null : (is_string($details) ? $details : json_encode($details, JSON_UNESCAPED_SLASHES));
        try {
            Database::exec(
                'INSERT INTO dbo.SystemLogs (LogLevel, Source, UserID, Message, Details, IpAddress) VALUES (?, ?, ?, ?, ?, ?)',
                [$level, substr($source, 0, 30), $userId, mb_substr($message, 0, 1000), $json, $_SERVER['REMOTE_ADDR'] ?? null]
            );
        } catch (Throwable $e) {
            @file_put_contents(
                STORAGE_DIR . '/logs/app.log',
                sprintf("[%s] %s %s: %s %s\n", date('c'), $level, $source, $message, $json ?? ''),
                FILE_APPEND
            );
        }
    }
}
