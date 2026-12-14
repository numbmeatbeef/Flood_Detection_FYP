<?php
/** Add or edit a station and its JPS thresholds. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

Auth::require('ADMIN');

$id = input_int('id');
$station = $id ? Database::one('SELECT * FROM dbo.Stations WHERE StationID = ?', [$id]) : null;
if ($id && !$station) {
    http_response_code(404);
    render_error_page('Station not found', 'This station does not exist.');
    exit;
}
$readingCount = $id ? (int) Database::value('SELECT COUNT_BIG(*) FROM dbo.Readings WHERE StationID = ?', [$id]) : 0;

$fields = ['StationCode', 'StationName', 'RiverName', 'District', 'State', 'Region', 'Latitude', 'Longitude',
           'NormalLevel', 'AlertLevel', 'WarningLevel', 'DangerLevel', 'ThresholdSource'];
$form = [];
foreach ($fields as $f) {
    $form[$f] = is_post() ? input($f) : (string) ($station[$f] ?? '');
}
$errors = [];

if (is_post()) {
    Csrf::verify();

    if (input('action') === 'delete' && $station) {
        if ($readingCount > 0) {
            flash('error', 'This station has readings, so it can only be deactivated.');
        } else {
            Database::exec('DELETE FROM dbo.Stations WHERE StationID = ?', [$id]);
            Logger::log('AUDIT', 'web', "Deleted station {$station['StationCode']}");
            flash('success', 'Station deleted.');
        }
        redirect('admin/stations.php');
    }

    $form['StationCode'] = strtoupper($form['StationCode']);
    if (!preg_match('/^[A-Z0-9\-]{3,20}$/', $form['StationCode'])) {
        $errors[] = 'Station code: 3 to 20 capital letters, digits or hyphens.';
    } elseif (Database::value('SELECT 1 FROM dbo.Stations WHERE StationCode = ? AND StationID <> ?', [$form['StationCode'], $id])) {
        $errors[] = 'Another station already uses this code.';
    }
    foreach (['StationName' => 'Station name', 'RiverName' => 'River', 'District' => 'District', 'State' => 'State'] as $f => $label) {
        if ($form[$f] === '') {
            $errors[] = "$label is required.";
        }
    }
    if (!in_array($form['Region'], ['EAST', 'WEST', 'SOUTH'], true)) {
        $errors[] = 'Choose a climate region.';
    }
    $levels = [];
    foreach (['NormalLevel', 'AlertLevel', 'WarningLevel', 'DangerLevel'] as $f) {
        $levels[$f] = is_numeric($form[$f]) ? (float) $form[$f] : null;
    }
    if (in_array(null, $levels, true)) {
        $errors[] = 'Enter all four threshold levels in metres.';
    } elseif (!($levels['NormalLevel'] < $levels['AlertLevel'] && $levels['AlertLevel'] < $levels['WarningLevel'] && $levels['WarningLevel'] < $levels['DangerLevel'])) {
        $errors[] = 'Thresholds must rise: Normal < Alert < Warning < Danger.';
    }
    foreach (['Latitude' => [-90, 90], 'Longitude' => [-180, 180]] as $f => [$min, $max]) {
        if ($form[$f] !== '' && (!is_numeric($form[$f]) || (float) $form[$f] < $min || (float) $form[$f] > $max)) {
            $errors[] = "$f must be a number between $min and $max.";
        }
    }

    if (!$errors) {
        $values = [
            $form['StationCode'], $form['StationName'], $form['RiverName'], $form['District'], $form['State'], $form['Region'],
            $form['Latitude'] === '' ? null : $form['Latitude'], $form['Longitude'] === '' ? null : $form['Longitude'],
            (string) $levels['NormalLevel'], (string) $levels['AlertLevel'], (string) $levels['WarningLevel'], (string) $levels['DangerLevel'],
            $form['ThresholdSource'] ?: null,
        ];
        if ($station) {
            $thresholdsChanged = false;
            foreach ($levels as $f => $v) {
                $thresholdsChanged = $thresholdsChanged || abs((float) $station[$f] - $v) > 0.0001;
            }
            Database::exec('UPDATE dbo.Stations SET StationCode = ?, StationName = ?, RiverName = ?, District = ?, State = ?, Region = ?,
                            Latitude = ?, Longitude = ?, NormalLevel = ?, AlertLevel = ?, WarningLevel = ?, DangerLevel = ?,
                            ThresholdSource = ?, UpdatedAt = SYSDATETIME() WHERE StationID = ?', array_merge($values, [$id]));
            if ($thresholdsChanged) {
                $updated = (int) Database::value('EXEC dbo.sp_RecomputeRiskLevels @StationID = ?', [$id]);
                Logger::log('AUDIT', 'web', "Thresholds changed for {$form['StationCode']}", ['levels' => $levels, 'readings_relabelled' => $updated]);
                flash('success', "Saved. $updated reading(s) were re-labelled with the new thresholds. Retrain the models so predictions use them.");
            } else {
                Logger::log('AUDIT', 'web', "Station {$form['StationCode']} updated");
                flash('success', 'Station saved.');
            }
        } else {
            Database::exec('INSERT INTO dbo.Stations (StationCode, StationName, RiverName, District, State, Region, Latitude, Longitude,
                            NormalLevel, AlertLevel, WarningLevel, DangerLevel, ThresholdSource) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', $values);
            Logger::log('AUDIT', 'web', "Station {$form['StationCode']} added");
            flash('success', 'Station added. It will get readings after the next full regeneration on the Synthetic data page.');
        }
        redirect('admin/stations.php');
    }
}

layout_start($station ? 'Edit ' . $station['StationName'] : 'Add station', 'stations');
?>
<div class="page-head"><div><h1><?= $station ? 'Edit ' . e($station['StationName']) : 'Add station' ?></h1>
    <p>Use the official JPS thresholds for the station wherever you can, and say where they came from.</p></div></div>
<?php foreach ($errors as $err): ?><div class="flash flash-error" role="alert"><?= e($err) ?></div><?php endforeach; ?>

<form method="post" class="panel" style="max-width:860px">
    <?= Csrf::field() ?>
    <div class="field-row">
        <div class="field"><label for="StationCode">Code <span class="hint">e.g. SGR-TSM</span></label><input id="StationCode" name="StationCode" type="text" maxlength="20" value="<?= e($form['StationCode']) ?>" required></div>
        <div class="field" style="grid-column:span 2"><label for="StationName">Station name</label><input id="StationName" name="StationName" type="text" maxlength="150" value="<?= e($form['StationName']) ?>" required></div>
    </div>
    <div class="field-row">
        <div class="field"><label for="RiverName">River</label><input id="RiverName" name="RiverName" type="text" maxlength="100" value="<?= e($form['RiverName']) ?>" required></div>
        <div class="field"><label for="District">District</label><input id="District" name="District" type="text" maxlength="100" value="<?= e($form['District']) ?>" required></div>
        <div class="field"><label for="State">State</label><input id="State" name="State" type="text" maxlength="50" value="<?= e($form['State']) ?>" required></div>
    </div>
    <div class="field-row">
        <div class="field"><label for="Region">Climate region <span class="hint">Sets the rainfall pattern of the synthetic data</span></label>
            <select id="Region" name="Region"><?php foreach (['EAST' => 'East coast (Northeast monsoon)', 'WEST' => 'West coast (inter-monsoon peaks)', 'SOUTH' => 'South'] as $k => $l): ?>
                <option value="<?= $k ?>"<?= selected($k, $form['Region']) ?>><?= $l ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="Latitude">Latitude</label><input id="Latitude" name="Latitude" type="number" step="0.000001" value="<?= e($form['Latitude']) ?>"></div>
        <div class="field"><label for="Longitude">Longitude</label><input id="Longitude" name="Longitude" type="number" step="0.000001" value="<?= e($form['Longitude']) ?>"></div>
    </div>
    <fieldset><legend>Water-level thresholds (metres)</legend>
        <div class="field-row">
            <div class="field"><label for="NormalLevel">Normal</label><input id="NormalLevel" name="NormalLevel" type="number" step="0.01" value="<?= e($form['NormalLevel']) ?>" required></div>
            <div class="field"><label for="AlertLevel">Alert (Waspada)</label><input id="AlertLevel" name="AlertLevel" type="number" step="0.01" value="<?= e($form['AlertLevel']) ?>" required></div>
            <div class="field"><label for="WarningLevel">Warning (Amaran)</label><input id="WarningLevel" name="WarningLevel" type="number" step="0.01" value="<?= e($form['WarningLevel']) ?>" required></div>
            <div class="field"><label for="DangerLevel">Danger (Bahaya)</label><input id="DangerLevel" name="DangerLevel" type="number" step="0.01" value="<?= e($form['DangerLevel']) ?>" required></div>
        </div>
        <div class="field"><label for="ThresholdSource">Source of these values</label><input id="ThresholdSource" name="ThresholdSource" type="text" maxlength="300" value="<?= e($form['ThresholdSource']) ?>" placeholder="e.g. JPS dataset, data.gov.my, downloaded 12 Nov 2026"></div>
        <?php if ($station): ?><p class="hint">Changing a threshold re-labels this station's <?= fmt_num($readingCount) ?> existing readings.</p><?php endif; ?>
    </fieldset>
    <div class="actions">
        <button class="btn" type="submit">Save station</button>
        <a class="btn btn-quiet" href="<?= e(url('admin/stations.php')) ?>">Cancel</a>
    </div>
</form>
<?php if ($station && $readingCount === 0): ?>
    <form method="post" data-confirm="Delete this station?"><?= Csrf::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $id ?>">
        <button class="btn btn-danger btn-small" type="submit">Delete station</button></form>
<?php endif; ?>
<?php layout_end();
