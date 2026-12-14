<?php
/** Station list for administrators. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

Auth::require('ADMIN');

if (is_post()) {
    Csrf::verify();
    $id = input_int('id');
    if (input('action') === 'toggle') {
        Database::exec('UPDATE dbo.Stations SET IsActive = 1 - IsActive, UpdatedAt = SYSDATETIME() WHERE StationID = ?', [$id]);
        Logger::log('AUDIT', 'web', "Toggled active state of station $id");
        flash('success', 'Station updated. Inactive stations are hidden from users and get no new data or alerts.');
    }
    redirect('admin/stations.php');
}

$stations = Database::all('
    SELECT s.*, x.Readings, x.LastReading,
           (SELECT COUNT(*) FROM dbo.Subscriptions AS sub WHERE sub.StationID = s.StationID) AS Subscribers
    FROM dbo.Stations AS s
    OUTER APPLY (SELECT COUNT_BIG(*) AS Readings, MAX(ReadingTime) AS LastReading FROM dbo.Readings AS r WHERE r.StationID = s.StationID) AS x
    ORDER BY s.State, s.StationName');
$unverified = count(array_filter($stations, static fn($s) => stripos((string) $s['ThresholdSource'], 'verify') !== false));

layout_start('Stations', 'stations');
?>
<div class="page-head">
    <div><h1>Stations</h1><p>Water-level thresholds decide every status, label and alert in the system.</p></div>
    <div class="actions"><a class="btn" href="<?= e(url('admin/station_edit.php')) ?>">Add station</a></div>
</div>

<?php if ($unverified): ?>
    <div class="flash flash-warning"><?= $unverified ?> station(s) still use estimated thresholds. Replace them with the official values from the JPS dataset
        "Aras-aras amaran di stesen aras air seluruh Malaysia" (archive.data.gov.my), then retrain the models.</div>
<?php endif; ?>

<section class="panel table-wrap">
    <table class="data">
        <thead><tr><th>Station</th><th>Region</th><th class="num">Normal</th><th class="num">Alert</th><th class="num">Warning</th><th class="num">Danger</th>
            <th class="num">Readings</th><th class="num">Subscribers</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($stations as $s): ?>
            <tr>
                <td><a href="<?= e(url('station.php?id=' . (int) $s['StationID'])) ?>"><?= e($s['StationName']) ?></a><br>
                    <span class="muted small"><?= e($s['StationCode']) ?>, <?= e($s['District']) ?>, <?= e($s['State']) ?></span>
                    <?php if ($s['ThresholdSource']): ?><br><span class="small <?= stripos((string) $s['ThresholdSource'], 'verify') !== false ? 'muted' : '' ?>"><?= e($s['ThresholdSource']) ?></span><?php endif; ?></td>
                <td><?= e(['EAST' => 'East coast', 'WEST' => 'West coast', 'SOUTH' => 'South'][$s['Region']] ?? $s['Region']) ?></td>
                <td class="num"><?= fmt_num($s['NormalLevel'], 2) ?></td>
                <td class="num"><?= fmt_num($s['AlertLevel'], 2) ?></td>
                <td class="num"><?= fmt_num($s['WarningLevel'], 2) ?></td>
                <td class="num"><?= fmt_num($s['DangerLevel'], 2) ?></td>
                <td class="num"><?= fmt_num($s['Readings']) ?></td>
                <td class="num"><?= (int) $s['Subscribers'] ?></td>
                <td><?= (int) $s['IsActive'] ? '<span class="badge badge-normal">Active</span>' : '<span class="badge badge-none">Inactive</span>' ?></td>
                <td><div class="actions">
                    <a class="btn btn-small btn-quiet" href="<?= e(url('admin/station_edit.php?id=' . (int) $s['StationID'])) ?>">Edit</a>
                    <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $s['StationID'] ?>">
                        <button class="btn btn-small btn-quiet" type="submit"><?= (int) $s['IsActive'] ? 'Deactivate' : 'Activate' ?></button></form>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
</section>
<p class="note">Bulk update: edit <code>python/data/stations.csv</code> and run <code>python import_stations.py</code>.
    A new station gets readings after the next full regeneration on the Synthetic data page.</p>
<?php layout_end();
