<?php
declare(strict_types=1);

/** Turns fresh Warning/Danger predictions into alerts, and sends Telegram Bot alerts to the people who should know. */
final class AlertService
{
    /** @return array{AlertsCreated: int, PublicNotifications: int, AuthorityNotifications: int} */
    public static function generate(): array
    {
        $row = Database::one('EXEC dbo.sp_GenerateAlerts @MinLevel = ?, @DedupeHours = ?', [
            Config::int('alerts', 'min_level', 2),
            Config::int('alerts', 'dedupe_hours', 6),
        ]) ?? ['AlertsCreated' => 0, 'PublicNotifications' => 0, 'AuthorityNotifications' => 0];
        $row = array_map('intval', $row);
        if ($row['AlertsCreated'] > 0) {
            Logger::log('INFO', 'alerts', "Raised {$row['AlertsCreated']} alert(s)", $row);
        }
        return $row;
    }

    /** Send pending Telegram Bot alerts (and retry failed ones up to 3 attempts). */
    public static function dispatch(int $limit = 200): array
    {
        $limit = max(1, min($limit, 1000));
        $rows = Database::all("
            SELECT TOP ($limit) n.NotificationID, n.IsPriority, u.FullName, u.TelegramChatID,
                   a.Title, a.Message, a.RiskLevel, a.TargetTime, a.Probability,
                   s.StationID, s.StationName, s.RiverName, s.District, s.State
            FROM dbo.Notifications AS n
            INNER JOIN dbo.Alerts   AS a ON a.AlertID = n.AlertID
            INNER JOIN dbo.Users    AS u ON u.UserID = n.UserID
            INNER JOIN dbo.Stations AS s ON s.StationID = a.StationID
            WHERE n.EmailStatus = 'PENDING' OR (n.EmailStatus = 'FAILED' AND n.EmailAttempts < 3)
            ORDER BY n.IsPriority DESC, n.NotificationID");

        $counts = ['sent' => 0, 'logged' => 0, 'failed' => 0, 'skipped' => 0];
        foreach ($rows as $n) {
            $chat = trim((string) ($n['TelegramChatID'] ?? ''));
            if ($chat === '') {
                // the person switched alerts on but never linked Telegram: keep the portal notification only
                Database::exec("UPDATE dbo.Notifications SET EmailStatus = 'SKIPPED', EmailError = ? WHERE NotificationID = ?",
                    ['No Telegram Chat ID linked to this account', (int) $n['NotificationID']]);
                $counts['skipped']++;
                continue;
            }
            try {
                $status = TelegramService::send($chat, self::compose($n));
                Database::exec("UPDATE dbo.Notifications SET EmailStatus = ?, EmailSentAt = SYSDATETIME(),
                                EmailAttempts = EmailAttempts + 1, EmailError = NULL WHERE NotificationID = ?",
                    [$status, (int) $n['NotificationID']]);
                $counts[$status === 'SENT' ? 'sent' : 'logged']++;
            } catch (Throwable $e) {
                Database::exec("UPDATE dbo.Notifications SET EmailStatus = 'FAILED', EmailAttempts = EmailAttempts + 1,
                                EmailError = ? WHERE NotificationID = ?",
                    [mb_substr($e->getMessage(), 0, 500), (int) $n['NotificationID']]);
                $counts['failed']++;
            }
        }
        if ($rows) {
            Logger::log($counts['failed'] ? 'WARNING' : 'INFO', 'alerts',
                sprintf('Telegram: %d sent, %d logged to outbox, %d skipped, %d failed', $counts['sent'], $counts['logged'], $counts['skipped'], $counts['failed']),
                $counts);
        }
        return $counts;
    }

    /** Plain-text Telegram message for one notification row. */
    public static function compose(array $n): string
    {
        $level = strtoupper(Risk::name($n['RiskLevel']));
        $icon = (int) $n['RiskLevel'] >= 3 ? "\u{1F6A8}" : "\u{26A0}\u{FE0F}";
        $link = rtrim(Config::get('app', 'public_url', 'http://localhost:8000'), '/') . '/station.php?id=' . (int) $n['StationID'];
        $prefix = (int) $n['IsPriority']
            ? "\u{1F692} For: " . $n['FullName'] . " (authority priority alert)\n"
            : "\u{1F464} For: " . $n['FullName'] . " (resident alert)\n";

        return sprintf("%s%s %s expected in about 6 hours\n%s\n%s, %s\nAround %s, confidence %s\n\n%s\n\nStation page: %s\n\n"
            . "FloodSense is a student prototype running on synthetic data. For official river levels see publicinfobanjir.water.gov.my.",
            $prefix, $icon, $level, $n['StationName'], $n['District'], $n['State'],
            fmt_dt($n['TargetTime'], 'd M H:i'), pct($n['Probability']), $n['Message'], $link);
    }
}
