<?php
/** Prediction history with filters, predicted vs actual, and CSV export. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

Auth::require('AUTHORITY', 'ADMIN');

$stations = StationRepo::options(false);
$runs = Database::all('SELECT ModelRunID, Algorithm, SessionTag, IsActive FROM dbo.ModelRuns ORDER BY ModelRunID DESC');
$activeId = 0;
foreach ($runs as $r) {
    if ((int) $r['IsActive']) {
        $activeId = (int) $r['ModelRunID'];
    }
}

$f = [
    'station' => input_int('station'),
    'model'   => input_int('model', $activeId),
    'level'   => input('level'),
    'outcome' => input('outcome'),
    'from'    => valid_date(input('from')) ? input('from') : '',
    'to'      => valid_date(input('to')) ? input('to') : '',
];

$where = ['1 = 1'];
$params = [];
if ($f['model']) { $where[] = 'p.ModelRunID = ?'; $params[] = $f['model']; }
if ($f['station']) { $where[] = 'p.StationID = ?'; $params[] = $f['station']; }
if ($f['level'] !== '' && ctype_digit($f['level'])) { $where[] = 'p.PredictedLevel >= ?'; $params[] = (int) $f['level']; }
if ($f['outcome'] === 'correct') { $where[] = 'p.ActualLevel = p.PredictedLevel'; }
if ($f['outcome'] === 'wrong') { $where[] = 'p.ActualLevel <> p.PredictedLevel'; }
if ($f['outcome'] === 'missed') { $where[] = 'p.ActualLevel >= 2 AND p.PredictedLevel < 2'; }
if ($f['outcome'] === 'pending') { $where[] = 'p.ActualLevel IS NULL'; }
if ($f['from']) { $where[] = 'p.IssuedAt >= ?'; $params[] = $f['from']; }
if ($f['to']) { $where[] = 'p.IssuedAt < DATEADD(DAY, 1, CAST(? AS DATE))'; $params[] = $f['to']; }
$whereSql = implode(' AND ', $where);

$select = "SELECT p.PredictionID, s.StationCode, s.StationName, m.Algorithm, p.IssuedAt, p.TargetTime,
                  p.CurrentLevel, p.PredictedLevel, p.ActualLevel, p.ProbNormal, p.ProbAlert, p.ProbWarning, p.ProbDanger, p.IsBackfill
           FROM dbo.Predictions AS p
           INNER JOIN dbo.Stations AS s ON s.StationID = p.StationID
           INNER JOIN dbo.ModelRuns AS m ON m.ModelRunID = p.ModelRunID
           WHERE $whereSql";

if (input('export') === 'csv') {
    Logger::log('AUDIT', 'web', 'Exported predictions CSV', $f);
    $rows = (static function () use ($select, $params): Generator {
        foreach (Database::cursor($select . ' ORDER BY p.IssuedAt DESC, s.StationCode', $params) as $r) {
            $r['CurrentLevel'] = Risk::name($r['CurrentLevel']);
            $r['PredictedLevel'] = Risk::name($r['PredictedLevel']);
            $r['ActualLevel'] = $r['ActualLevel'] === null ? '' : Risk::name($r['ActualLevel']);
            yield $r;
        }
    })();
    csv_download('predictions-' . date('Ymd-His') . '.csv',
        ['PredictionID', 'StationCode', 'StationName', 'Model', 'IssuedAt', 'TargetTime', 'LevelAtIssue', 'Predicted', 'Actual',
         'ProbNormal', 'ProbAlert', 'ProbWarning', 'ProbDanger', 'IsBackfill'], $rows);
}

$stats = Database::one("SELECT COUNT(*) AS N,
        SUM(CASE WHEN p.ActualLevel IS NOT NULL THEN 1 ELSE 0 END) AS Checked,
        SUM(CASE WHEN p.ActualLevel = p.PredictedLevel THEN 1 ELSE 0 END) AS Correct
    FROM dbo.Predictions AS p WHERE $whereSql", $params);
[$page, $offset, $pages] = paginate((int) $stats['N'], 30);
$rows = Database::all($select . " ORDER BY p.IssuedAt DESC, s.StationCode OFFSET $offset ROWS FETCH NEXT 30 ROWS ONLY", $params);

layout_start('Predictions', 'predictions');
?>
<div class="page-head">
    <div><h1>Predictions</h1>
        <p><?= fmt_num($stats['N']) ?> predictions match.
            <?php if ((int) $stats['Checked'] > 0): ?><?= pct((int) $stats['Correct'] / (int) $stats['Checked'], 1) ?> of the <?= fmt_num($stats['Checked']) ?> already checked against the actual level were right.<?php endif; ?></p></div>
    <div class="actions"><a class="btn btn-secondary" href="<?= e(query_with(['export' => 'csv', 'page' => null])) ?>">Download CSV</a></div>
</div>

<form class="filters panel" method="get">
    <div class="field"><label for="station">Station</label><select id="station" name="station"><option value="">All stations</option>
        <?php foreach ($stations as $s): ?><option value="<?= (int) $s['StationID'] ?>"<?= selected($s['StationID'], $f['station']) ?>><?= e($s['StationName']) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="model">Model</label><select id="model" name="model"><option value="0">All models</option>
        <?php foreach ($runs as $r): ?><option value="<?= (int) $r['ModelRunID'] ?>"<?= selected($r['ModelRunID'], $f['model']) ?>><?= e($r['Algorithm']) ?> <?= e($r['SessionTag']) ?><?= (int) $r['IsActive'] ? ' (active)' : '' ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="level">Predicted level</label><select id="level" name="level"><option value="">Any</option>
        <?php foreach ([1 => 'Alert or above', 2 => 'Warning or above', 3 => 'Danger'] as $v => $l): ?><option value="<?= $v ?>"<?= selected($v, $f['level']) ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="outcome">Outcome</label><select id="outcome" name="outcome"><option value="">Any</option>
        <?php foreach (['correct' => 'Correct', 'wrong' => 'Wrong', 'missed' => 'Missed Warning/Danger', 'pending' => 'Not yet known'] as $v => $l): ?><option value="<?= $v ?>"<?= selected($v, $f['outcome']) ?>><?= $l ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="from">Made from</label><input id="from" type="date" name="from" value="<?= e($f['from']) ?>"></div>
    <div class="field"><label for="to">Made to</label><input id="to" type="date" name="to" value="<?= e($f['to']) ?>"></div>
    <button class="btn" type="submit">Apply filters</button>
</form>

<div class="panel table-wrap">
    <?php if ($rows): ?>
    <table class="data">
        <thead><tr><th>Station</th><th>Made at</th><th>For</th><th>Level then</th><th>Predicted</th><th>Actual</th><th class="num">P(Warning+)</th><th>Model</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <tr>
                <td><?= e($r['StationName']) ?></td>
                <td class="nowrap"><?= e(fmt_dt($r['IssuedAt'], 'd M Y H:i')) ?></td>
                <td class="nowrap"><?= e(fmt_dt($r['TargetTime'], 'd M H:i')) ?></td>
                <td><?= Risk::badge($r['CurrentLevel']) ?></td>
                <td><?= Risk::badge($r['PredictedLevel']) ?></td>
                <td><?= $r['ActualLevel'] === null ? '<span class="muted small">Not yet</span>' : Risk::badge($r['ActualLevel']) ?></td>
                <td class="num"><?= pct((float) $r['ProbWarning'] + (float) $r['ProbDanger']) ?></td>
                <td class="small"><?= e($r['Algorithm']) ?><?= (int) $r['IsBackfill'] ? ' <span class="muted">(backfill)</span>' : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= pager($page, $pages) ?>
    <?php else: ?>
        <p class="muted">No predictions match these filters.</p>
    <?php endif; ?>
</div>
<?php layout_end();
