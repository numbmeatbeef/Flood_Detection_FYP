<?php
declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Sends email through SMTP with PHPMailer. With [mail] enabled = 0 the message is
 * written to web/storage/outbox instead, so alerts can be demonstrated offline.
 */
final class Mailer
{
    /** @return string 'SENT' or 'LOGGED'. Throws on failure. */
    public static function send(string $toEmail, string $toName, string $subject, string $html, string $text): string
    {
        if (!Config::bool('mail', 'enabled')) {
            return self::writeToOutbox($toEmail, $toName, $subject, $text);
        }
        if (!class_exists(PHPMailer::class)) {
            throw new RuntimeException('PHPMailer is missing. Run "composer install" in the web folder.');
        }
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = Config::get('mail', 'host');
        $mail->Port = Config::int('mail', 'port', 587);
        $mail->SMTPAuth = true;
        $mail->Username = Config::get('mail', 'username');
        $mail->Password = Config::get('mail', 'password');
        $mail->SMTPSecure = Config::get('mail', 'encryption', 'tls') === 'ssl'
            ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
        $mail->CharSet = 'UTF-8';
        $mail->Timeout = 20;
        $mail->setFrom(Config::get('mail', 'from_address'), Config::get('mail', 'from_name', 'Flood Risk Monitor'));
        $mail->addAddress($toEmail, $toName);
        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body = $html;
        $mail->AltBody = $text;
        $mail->send();
        return 'SENT';
    }

    private static function writeToOutbox(string $toEmail, string $toName, string $subject, string $text): string
    {
        $dir = STORAGE_DIR . '/outbox';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $file = sprintf('%s/%s-%s.eml', $dir, date('Ymd-His'), bin2hex(random_bytes(3)));
        $content = "To: $toName <$toEmail>\r\nSubject: $subject\r\nDate: " . date('r')
            . "\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n" . $text . "\r\n";
        if (file_put_contents($file, $content) === false) {
            throw new RuntimeException('Could not write to web/storage/outbox.');
        }
        return 'LOGGED';
    }
}
