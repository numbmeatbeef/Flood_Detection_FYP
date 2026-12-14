<?php
declare(strict_types=1);

/**
 * Sends alerts through a Telegram Bot (https://core.telegram.org/bots/api#sendmessage).
 * With [telegram] enabled = 0 the message is written to web/storage/outbox instead,
 * so alerts can be demonstrated without a bot token or internet access.
 */
final class TelegramService
{
    public static function enabled(): bool
    {
        return Config::bool('telegram', 'enabled') && Config::get('telegram', 'bot_token') !== '';
    }

    public static function botName(): string
    {
        return ltrim(Config::get('telegram', 'bot_username', 'FloodSenseSelangorBot'), '@');
    }

    /** Chat ids are numeric (negative for groups). */
    public static function validChatId(string $id): bool
    {
        return (bool) preg_match('/^-?[0-9]{5,20}$/', $id);
    }

    /** @return string 'SENT' or 'LOGGED'. Throws on failure. */
    public static function send(string $chatId, string $text): string
    {
        if (!self::enabled()) {
            return self::writeToOutbox($chatId, $text);
        }
        $url = 'https://api.telegram.org/bot' . Config::get('telegram', 'bot_token') . '/sendMessage';
        $payload = http_build_query(['chat_id' => $chatId, 'text' => $text, 'disable_web_page_preview' => 'true']);

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $payload, CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 15, CURLOPT_CONNECTTIMEOUT => 8]);
            $body = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
        } else {
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 15,
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $payload, 'ignore_errors' => true]]);
            $body = @file_get_contents($url, false, $ctx);
            $err = $body === false ? 'request failed' : '';
        }
        if ($body === false || $body === null) {
            throw new RuntimeException('Telegram request failed: ' . $err);
        }
        $json = json_decode((string) $body, true);
        if (!is_array($json) || empty($json['ok'])) {
            throw new RuntimeException('Telegram refused the message: ' . ($json['description'] ?? 'unknown error'));
        }
        return 'SENT';
    }

    private static function writeToOutbox(string $chatId, string $text): string
    {
        $dir = STORAGE_DIR . '/outbox';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = sprintf('%s/%s-telegram-%s.txt', $dir, date('Ymd-His'), bin2hex(random_bytes(3)));
        $content = "Telegram Bot message (local outbox, not sent)\r\nChat ID: $chatId\r\nDate: " . date('r') . "\r\n\r\n" . $text . "\r\n";
        if (file_put_contents($file, $content) === false) {
            throw new RuntimeException('Could not write to web/storage/outbox.');
        }
        return 'LOGGED';
    }
}
