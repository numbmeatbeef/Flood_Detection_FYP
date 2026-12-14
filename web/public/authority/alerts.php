<?php
/** Alert history for authority users (read-only). */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

Auth::require('AUTHORITY', 'ADMIN');

$stations = StationRepo::options(false);
$station = input_int('station');
$level = input('level');
$where = ['1 = 1'];
$params = [];
if ($station) { $where[] = 'a.StationID = ?'; $params[] = $station; }
if ($level !== '' && ctype_digit($level)) { $where[] = 'a.RiskLevel >= ?'; $params[] = (int) $level; }
$whereSql = implode(' AND ', $where);

$total = (int) Database::value("SELECT COUNT(*) FROM dbo.vw_bi_Alerts AS a WHERE $whereSql", $params);
[$page, $offset, $pages] = paginate($total, 25);
$rows = Database::all("
    SELECT a.*, s.StationName, s.District, s.State
    FROM dbo.vw_bi_Alerts AS a INNER JOIN dbo.Stations AS s ON s.StationID = a.StationID
    WHERE $whereSql
    ORDER BY a.IssuedAt DESC, a.AlertID DESC
    OFFSET $offset ROWS FETCH NEXT 25 ROWS ONLY", $params);

layout_start('Alert history', 'alerts');
?>
<div class="page-head"><div><h1>Alert history</h1><p><?= fmt_num($total) ?> alerts raised from Warning or Danger predictions.</p></div></div>
<form class="filters panel" method="get">
    <div class="field"><label for="station">Station</label><select id="station" name="station"><option value="">All stations</option>
        <?php foreach ($stations as $s): ?><option value="<?= (int) $s['StationID'] ?>"<?= selected($s['StationID'], $station) ?>><?= e($s['StationName']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="level">Level</label><select id="level" name="level"><option value="">Warning or Danger</option><option value="3"<?= selected(3, $level) ?>>Danger only</option></select></div>
    <button class="btn" type="submit">Apply filters</button>
</form>
<div class="panel table-wrap">
    <?php if ($rows): ?>
    <table class="data">
        <thead><tr><th>Raised</th><th>Station</th><th>Level</th><th>Expected at</th><th class="num">Confidence</th><th class="num">People notified</th><th class="num">Telegram delivered</th><th class="num">Failed</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $a): ?>
            <tr>
                <td class="nowrap"><?= e(fmt_dt($a['IssuedAt'], 'd M Y H:i')) ?></td>
                <td><a href="<?= e(url('station.php?id=' . (int) $a['StationID'])) ?>"><?= e($a['StationName']) ?></a><br><span class="muted small"><?= e($a['District']) ?>, <?= e($a['State']) ?></span></td>
                <td><?= Risk::badge($a['RiskLevel']) ?></td>
                <td class="nowrap"><?= e(fmt_dt($a['TargetTime'], 'd M H:i')) ?></td>
                <td class="num"><?= pct($a['Probability']) ?></td>
                <td class="num"><?= (int) $a['Recipients'] ?></td>
                <td class="num"><?= (int) $a['EmailsDelivered'] ?></td>
                <td class="num"><?= (int) $a['EmailsFailed'] ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= pager($page, $pages) ?>
    <?php else: ?>
        <p class="muted">No alerts match these filters.</p>
    <?php endif; ?>
</div>
<?php layout_end();
