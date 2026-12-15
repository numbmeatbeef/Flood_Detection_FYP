<?php
/** Alerts & Telegram Bot: raise alerts, send or retry Telegram messages, send a test alert, delivery log. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

$admin = Auth::require('ADMIN');

if (is_post()) {
    Csrf::verify();
    $fmt = static fn(array $m): string => sprintf('Telegram: %d sent, %d logged to outbox, %d skipped (no Chat ID), %d failed.', $m['sent'], $m['logged'], $m['skipped'], $m['failed']);
    switch (input('action')) {
        case 'generate':
            $a = AlertService::generate();
            $m = AlertService::dispatch();
            flash('success', sprintf('%d new alert(s), %d public and %d authority notifications. %s',
                $a['AlertsCreated'], $a['PublicNotifications'], $a['AuthorityNotifications'], $fmt($m)));
            break;
        case 'dispatch':
            $m = AlertService::dispatch();
            flash($m['failed'] ? 'warning' : 'success', $fmt($m));
            break;
        case 'retry':
            $n = Database::exec("UPDATE dbo.Notifications SET EmailStatus = 'PENDING', EmailAttempts = 0 WHERE EmailStatus = 'FAILED'");
            $m = AlertService::dispatch();
            flash($m['failed'] ? 'warning' : 'success', "Retried $n alert(s). " . $fmt($m));
            break;
        case 'test':
            $chat = trim((string) Database::value('SELECT TelegramChatID FROM dbo.Users WHERE UserID = ?', [(int) $admin['UserID']]));
            $chat = input('test_chat') !== '' ? input('test_chat') : $chat;
            if ($chat === '' || !TelegramService::validChatId($chat)) {
                flash('error', 'Enter a numeric Telegram Chat ID to send the test to (or add one to your own account).');
                break;
            }
            try {
                $status = TelegramService::send($chat, "\u{2705} FloodSense test alert\nTelegram Bot delivery is working for the Selangor flood risk system.\nSent " . date('d M Y H:i') . '.');
                flash('success', $status === 'SENT' ? "Test Telegram alert sent to chat $chat." : 'Telegram sending is off, so the test alert was logged to web/storage/outbox.');
                Logger::log('INFO', 'alerts', 'Test Telegram alert ' . strtolower($status));
            } catch (Throwable $e) {
                flash('error', 'Test Telegram alert failed: ' . $e->getMessage());
                Logger::log('ERROR', 'alerts', 'Test Telegram alert failed: ' . $e->getMessage());
            }
            break;
    }
    redirect('admin/alerts.php');
}

$counts = Database::one("SELECT COUNT(*) AS Total,
        SUM(CASE WHEN EmailStatus = 'PENDING' THEN 1 ELSE 0 END) AS Pending,
        SUM(CASE WHEN EmailStatus = 'SENT' THEN 1 ELSE 0 END) AS Sent,
        SUM(CASE WHEN EmailStatus = 'LOGGED' THEN 1 ELSE 0 END) AS Logged,
        SUM(CASE WHEN EmailStatus = 'FAILED' THEN 1 ELSE 0 END) AS Failed,
        SUM(CASE WHEN EmailStatus = 'SKIPPED' THEN 1 ELSE 0 END) AS Skipped
    FROM dbo.Notifications");
$alertCount = (int) Database::value('SELECT COUNT(*) FROM dbo.Alerts');

$status = input('status');
$where = in_array($status, ['PENDING', 'SENT', 'LOGGED', 'FAILED', 'SKIPPED'], true) ? 'WHERE n.EmailStatus = ?' : '';
$params = $where ? [$status] : [];
$total = (int) Database::value("SELECT COUNT(*) FROM dbo.Notifications AS n $where", $params);
[$page, $offset, $pages] = paginate($total, 30);
$rows = Database::all("
    SELECT n.NotificationID, n.CreatedAt, n.IsPriority, n.IsRead, n.EmailStatus, n.EmailAttempts, n.EmailSentAt, n.EmailError,
           u.FullName, u.Email, u.Role, u.TelegramChatID, a.RiskLevel, a.TargetTime, s.StationName
    FROM dbo.Notifications AS n
    INNER JOIN dbo.Users AS u ON u.UserID = n.UserID
    INNER JOIN dbo.Alerts AS a ON a.AlertID = n.AlertID
    INNER JOIN dbo.Stations AS s ON s.StationID = a.StationID
    $where
    ORDER BY n.NotificationID DESC
    OFFSET $offset ROWS FETCH NEXT 30 ROWS ONLY", $params);

$tgOn = TelegramService::enabled();
$statusBadge = ['PENDING' => 'none', 'SENT' => 'normal', 'LOGGED' => 'alert', 'FAILED' => 'danger', 'SKIPPED' => 'none'];
$statusLabel = ['PENDING' => 'Pending', 'SENT' => 'Sent via Telegram Bot', 'LOGGED' => 'Logged to local outbox', 'FAILED' => 'Failed', 'SKIPPED' => 'Skipped (no Chat ID / alerts off)'];
$myChat = (string) ($admin['TelegramChatID'] ?? '');

layout_start('Alerts & Telegram Bot', 'alerts');
?>
<div class="page-head"><div><h1>Alerts &amp; Telegram Bot</h1>
    <p>Alerts are raised when the active model predicts Warning or Danger at a station. Public subscribers of that station and
        every approved authority user receive an instant Telegram Bot alert.</p></div></div>

<div class="figures">
    <div class="figure"><strong><?= fmt_num($alertCount) ?></strong><span>alerts</span></div>
    <div class="figure"><strong><?= fmt_num($counts['Total']) ?></strong><span>notifications</span></div>
    <div class="figure"><strong><?= fmt_num($counts['Sent']) ?></strong><span>sent via Telegram Bot</span></div>
    <div class="figure"><strong><?= fmt_num($counts['Logged']) ?></strong><span>logged to local outbox</span></div>
    <div class="figure"><strong><?= fmt_num($counts['Pending']) ?></strong><span>pending</span></div>
    <div class="figure <?= (int) $counts['Failed'] ? 'is-danger' : '' ?>"><strong><?= fmt_num($counts['Failed']) ?></strong><span>failed</span></div>
</div>

<div class="grid-2">
    <section class="panel">
        <h2>Actions</h2>
        <div class="actions">
            <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="generate"><button class="btn" type="submit">Raise alerts from latest predictions</button></form>
            <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="dispatch"><button class="btn btn-secondary" type="submit">Send pending Telegram alerts</button></form>
            <?php if ((int) $counts['Failed']): ?>
                <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="retry"><button class="btn btn-secondary" type="submit">Retry failed alerts</button></form>
            <?php endif; ?>
        </div>
        <p class="hint" style="margin-top:10px">The same alert is not repeated for a station within <?= Config::int('alerts', 'dedupe_hours', 6) ?> hours unless it escalates from Warning to Danger.</p>
    </section>
    <section class="panel">
        <h2>Telegram Bot setup</h2>
        <?php if ($tgOn): ?>
            <p>Sending through the Telegram Bot <strong>@<?= e(TelegramService::botName()) ?></strong>. Residents and officers must message the bot once and save their Chat ID in Account.</p>
        <?php else: ?>
            <p>Telegram sending is <strong>off</strong>. Alert messages are written to <code>web/storage/outbox</code> as .txt files and shown as
                <em>Logged to local outbox</em>, which you can open to show what residents would receive. Set <code>[telegram] enabled = 1</code> and
                your <code>bot_token</code> in config/app.ini to send real messages.</p>
        <?php endif; ?>
        <form method="post" class="actions"><?= Csrf::field() ?><input type="hidden" name="action" value="test">
            <input type="text" name="test_chat" inputmode="numeric" value="<?= e($myChat) ?>" placeholder="Telegram Chat ID" style="max-width:200px" aria-label="Telegram Chat ID for the test alert">
            <button class="btn" type="submit">Send Test Telegram Alert</button></form>
    </section>
</div>

<section class="panel table-wrap" style="margin-top:20px">
    <div class="panel-head"><h2>Notification log</h2>
        <form method="get" class="actions"><label for="status" class="small">Delivery status</label>
            <select id="status" name="status" onchange="this.form.submit()"><option value="">All</option>
                <?php foreach (array_keys($statusBadge) as $st): ?><option value="<?= $st ?>"<?= selected($st, $status) ?>><?= e($statusLabel[$st]) ?></option><?php endforeach; ?></select>
            <noscript><button class="btn btn-small" type="submit">Filter</button></noscript></form></div>
    <?php if ($rows): ?>
    <table class="data">
        <thead><tr><th>Created</th><th>Recipient</th><th>Station</th><th>Level</th><th>Telegram delivery</th><th class="num">Attempts</th><th>Read</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $n): ?>
            <tr>
                <td class="nowrap"><?= e(fmt_dt($n['CreatedAt'], 'd M H:i')) ?></td>
                <td><?= e($n['FullName']) ?><br><span class="muted small"><?= $n['TelegramChatID'] ? 'Chat ' . e($n['TelegramChatID']) : 'No Chat ID' ?>, <?= e(Auth::ROLES[$n['Role']] ?? $n['Role']) ?><?= (int) $n['IsPriority'] ? ', priority' : '' ?></span></td>
                <td><?= e($n['StationName']) ?></td>
                <td><?= Risk::badge($n['RiskLevel']) ?></td>
                <td><span class="badge badge-<?= $statusBadge[$n['EmailStatus']] ?? 'none' ?>"><?= e($statusLabel[$n['EmailStatus']] ?? $n['EmailStatus']) ?></span>
                    <?php if ($n['EmailError']): ?><details><summary class="small"><?= $n['EmailStatus'] === 'SKIPPED' ? 'Reason' : 'Error' ?></summary><pre><?= e($n['EmailError']) ?></pre></details><?php endif; ?></td>
                <td class="num"><?= (int) $n['EmailAttempts'] ?></td>
                <td><?= (int) $n['IsRead'] ? 'Yes' : 'No' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= pager($page, $pages) ?>
    <?php else: ?><p class="muted">No notifications<?= $status ? ' with this status' : '' ?>.</p><?php endif; ?>
</section>
<?php layout_end();
