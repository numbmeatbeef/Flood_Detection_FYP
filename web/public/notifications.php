<?php
/** Portal notifications for the signed-in user. */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

$user = Auth::require();
$uid = (int) $user['UserID'];

if (is_post()) {
    Csrf::verify();
    if (input('action') === 'read_all') {
        Database::exec('UPDATE dbo.Notifications SET IsRead = 1 WHERE UserID = ? AND IsRead = 0', [$uid]);
        flash('success', 'All notifications marked as read.');
    } elseif ($nid = input_int('id')) {
        Database::exec('UPDATE dbo.Notifications SET IsRead = 1 WHERE NotificationID = ? AND UserID = ?', [$nid, $uid]);
        $sid = Database::value('SELECT a.StationID FROM dbo.Notifications n JOIN dbo.Alerts a ON a.AlertID = n.AlertID WHERE n.NotificationID = ? AND n.UserID = ?', [$nid, $uid]);
        if ($sid) {
            redirect('station.php?id=' . (int) $sid);
        }
    }
    redirect('notifications.php');
}

$total = (int) Database::value('SELECT COUNT(*) FROM dbo.Notifications WHERE UserID = ?', [$uid]);
[$page, $offset, $pages] = paginate($total, 20);
$rows = Database::all("
    SELECT n.NotificationID, n.IsRead, n.IsPriority, n.EmailStatus, n.CreatedAt,
           a.RiskLevel, a.Title, a.Message, a.TargetTime, s.StationName
    FROM dbo.Notifications AS n
    INNER JOIN dbo.Alerts AS a ON a.AlertID = n.AlertID
    INNER JOIN dbo.Stations AS s ON s.StationID = a.StationID
    WHERE n.UserID = ?
    ORDER BY n.CreatedAt DESC, n.NotificationID DESC
    OFFSET $offset ROWS FETCH NEXT 20 ROWS ONLY", [$uid]);

$emailLabel = ['PENDING' => 'Telegram: pending', 'SENT' => 'Telegram: sent via Telegram Bot', 'LOGGED' => 'Telegram: logged to local outbox (demo)',
               'FAILED' => 'Telegram: failed', 'SKIPPED' => 'Telegram: not sent (alerts off or no Chat ID)'];

layout_start('Notifications', 'notifications');
?>
<div class="page-head">
    <div><h1>Notifications</h1>
        <p><?= Auth::is('AUTHORITY') ? 'Priority alerts for every monitored station.' : 'Alerts for the stations you follow.' ?></p></div>
    <?php if ($rows): ?>
        <form method="post" class="actions"><?= Csrf::field() ?><input type="hidden" name="action" value="read_all">
            <button class="btn btn-quiet" type="submit">Mark all as read</button></form>
    <?php endif; ?>
</div>
<?php if (!$rows): ?>
    <div class="empty">
        <p>No alerts yet. You will be notified here, and on Telegram if you linked your Chat ID in Account, when a station is expected to reach Warning or Danger.</p>
        <?php if (Auth::is('PUBLIC')): ?><a class="btn" href="<?= e(url('user/subscriptions.php')) ?>">Choose stations to follow</a><?php endif; ?>
    </div>
<?php else: ?>
    <div class="panel table-wrap">
        <table class="data">
            <thead><tr><th>Level</th><th>Alert</th><th>Expected at</th><th>Received</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $n): ?>
                <tr class="<?= (int) $n['IsRead'] ? '' : 'row-unread' ?>">
                    <td><?= Risk::badge($n['RiskLevel']) ?></td>
                    <td><?= e($n['Title']) ?><?= (int) $n['IsPriority'] ? ' <span class="badge badge-none">Priority</span>' : '' ?>
                        <details><summary class="small">Details</summary><p class="small"><?= e($n['Message']) ?></p>
                            <p class="small muted"><?= e($emailLabel[$n['EmailStatus']] ?? $n['EmailStatus']) ?></p></details></td>
                    <td class="nowrap"><?= e(fmt_dt($n['TargetTime'], 'd M H:i')) ?></td>
                    <td class="nowrap"><?= e(fmt_dt($n['CreatedAt'], 'd M H:i')) ?></td>
                    <td><form method="post"><?= Csrf::field() ?><input type="hidden" name="id" value="<?= (int) $n['NotificationID'] ?>">
                        <button class="btn btn-small btn-quiet" type="submit">Open station</button></form></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?= pager($page, $pages) ?>
    </div>
<?php endif; ?>
<?php layout_end();
