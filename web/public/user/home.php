<?php
/** Public user's home: the stations they follow. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

$user = Auth::require('PUBLIC');
$statuses = Database::all('
    SELECT v.* FROM dbo.vw_StationStatus AS v
    INNER JOIN dbo.Subscriptions AS s ON s.StationID = v.StationID AND s.UserID = ?
    WHERE v.IsActive = 1
    ORDER BY COALESCE(v.PredictedLevel, -1) DESC, v.StationName', [(int) $user['UserID']]);
$recent = Database::all('
    SELECT TOP (5) a.RiskLevel, a.Title, a.TargetTime, n.CreatedAt, n.IsRead
    FROM dbo.Notifications AS n INNER JOIN dbo.Alerts AS a ON a.AlertID = n.AlertID
    WHERE n.UserID = ? ORDER BY n.CreatedAt DESC', [(int) $user['UserID']]);
$summary = StationRepo::summarise($statuses);

layout_start('My stations', 'home');
?>
<div class="page-head">
    <div>
        <h1>My stations</h1>
        <?php if ($statuses): ?>
            <p><?= $summary['predicted_high']
                    ? $summary['predicted_high'] . ' of the stations you follow ' . ($summary['predicted_high'] === 1 ? 'is' : 'are') . ' expected to reach Warning or Danger within 6 hours.'
                    : 'None of the stations you follow is expected to reach Warning or Danger within 6 hours.' ?></p>
        <?php endif; ?>
    </div>
    <div class="actions"><a class="btn btn-secondary" href="<?= e(url('user/subscriptions.php')) ?>">Choose stations</a></div>
</div>

<?php if (!$statuses): ?>
    <div class="empty">
        <p>You are not following any stations yet. Pick the river stations near your home to get alerts for them.</p>
        <a class="btn" href="<?= e(url('user/subscriptions.php')) ?>">Choose stations</a>
    </div>
<?php else: ?>
    <p class="gauge-legend"><span class="lg-water">River water</span><span class="lg-level">Current level</span><span class="lg-pred">Level expected in 6 hours</span></p>
    <section class="station-board">
        <?php foreach ($statuses as $s): ?><?= station_card($s) ?><?php endforeach; ?>
    </section>
<?php endif; ?>

<section class="panel" style="margin-top:20px">
    <div class="panel-head"><h2>Latest alerts</h2><a href="<?= e(url('notifications.php')) ?>">All notifications</a></div>
    <?php if ($recent): ?>
        <table class="data"><tbody>
        <?php foreach ($recent as $r): ?>
            <tr class="<?= (int) $r['IsRead'] ? '' : 'row-unread' ?>"><td><?= Risk::badge($r['RiskLevel']) ?></td><td><?= e($r['Title']) ?></td>
                <td class="nowrap muted">expected <?= e(fmt_dt($r['TargetTime'], 'd M H:i')) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    <?php else: ?>
        <p class="muted">No alerts so far.</p>
    <?php endif; ?>
</section>
<?php layout_end();
