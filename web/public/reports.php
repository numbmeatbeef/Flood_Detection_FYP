<?php
/** Period summary by station and CSV exports (authority and admin). */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

Auth::require('AUTHORITY', 'ADMIN');

$latest = Database::value('SELECT CAST(MAX(ReadingTime) AS DATE) FROM dbo.Readings');
$latestDate = $latest ? date('Y-m-d', strtotime((string) $latest)) : date('Y-m-d');
$from = valid_date(input('from')) ? input('from') : date('Y-m-d', strtotime($latestDate . ' -30 days'));
$to = valid_date(input('to')) ? input('to') : $latestDate;
if ($from > $to) {
    [$from, $to] = [$to, $from];
}
$station = input_int('station');
$stations = StationRepo::options(false);

$export = input('export');
if ($export !== '') {
    Logger::log('AUDIT', 'web', "Exported $export CSV", ['from' => $from, 'to' => $to, 'station' => $station]);
    $stationSql = $station ? ' AND s.StationID = ?' : '';
    $stationParam = $station ? [$station] : [];
    switch ($export) {
        case 'readings':
            csv_download("readings-$from-to-$to.csv",
                ['StationCode', 'StationName', 'ReadingTime', 'RainfallMM', 'WaterLevelM', 'RiskLevel', 'IsSynthetic'],
                (static function () use ($from, $to, $stationSql, $stationParam): Generator {
                    $sql = "SELECT s.StationCode, s.StationName, r.ReadingTime, r.RainfallMM, r.WaterLevelM, r.RiskLevel, r.IsSynthetic
                            FROM dbo.Readings AS r INNER JOIN dbo.Stations AS s ON s.StationID = r.StationID
                            WHERE r.ReadingTime >= ? AND r.ReadingTime < DATEADD(DAY, 1, CAST(? AS DATE)) $stationSql
                            ORDER BY s.StationCode, r.ReadingTime";
                    foreach (Database::cursor($sql, array_merge([$from, $to], $stationParam)) as $r) {
                        $r['RiskLevel'] = Risk::name($r['RiskLevel']);
                        yield $r;
                    }
                })());
        case 'daily':
            csv_download("daily-summary-$from-to-$to.csv",
                ['StationCode', 'Date', 'TotalRainMM', 'MaxHourlyRainMM', 'AvgLevelM', 'MaxLevelM', 'MaxRiskLevel', 'HoursAlert', 'HoursWarning', 'HoursDanger'],
                Database::cursor("SELECT s.StationCode, d.ReadingDate, d.TotalRainMM, d.MaxHourlyRainMM, d.AvgLevelM, d.MaxLevelM, d.MaxRiskLevel,
                                         d.HoursAlert, d.HoursWarning, d.HoursDanger
                                  FROM dbo.vw_bi_DailyStation AS d INNER JOIN dbo.Stations AS s ON s.StationID = d.StationID
                                  WHERE d.ReadingDate BETWEEN ? AND ? $stationSql ORDER BY s.StationCode, d.ReadingDate",
                    array_merge([$from, $to], $stationParam)));
        case 'alerts':
            csv_download("alerts-$from-to-$to.csv",
                ['AlertID', 'StationCode', 'Level', 'IssuedAt', 'TargetTime', 'Probability', 'Recipient', 'Role', 'Priority', 'EmailStatus', 'EmailSentAt', 'EmailError'],
                Database::cursor("SELECT a.AlertID, s.StationCode, rl.LevelName, a.IssuedAt, a.TargetTime, a.Probability,
                                         u.Email, u.Role, n.IsPriority, n.EmailStatus, n.EmailSentAt, n.EmailError
                                  FROM dbo.Alerts AS a
                                  INNER JOIN dbo.Stations AS s ON s.StationID = a.StationID
                                  INNER JOIN dbo.RiskLevels AS rl ON rl.RiskLevelID = a.RiskLevel
                                  LEFT JOIN dbo.Notifications AS n ON n.AlertID = a.AlertID
                                  LEFT JOIN dbo.Users AS u ON u.UserID = n.UserID
                                  WHERE a.IssuedAt >= ? AND a.IssuedAt < DATEADD(DAY, 1, CAST(? AS DATE)) $stationSql
                                  ORDER BY a.IssuedAt, a.AlertID", array_merge([$from, $to], $stationParam)));
        case 'models':
            csv_download('model-metrics.csv',
                ['ModelRunID', 'Session', 'Algorithm', 'Active', 'TrainRows', 'TestRows', 'Accuracy', 'PrecisionMacro', 'RecallMacro', 'F1Macro',
                 'HighRiskRecall', 'HighRiskPrecision', 'Level', 'Precision', 'Recall', 'F1', 'Support'],
                Database::cursor('SELECT m.ModelRunID, m.SessionTag, m.Algorithm, m.IsActive, m.TrainRows, m.TestRows, m.Accuracy, m.PrecisionMacro,
                                         m.RecallMacro, m.F1Macro, m.HighRiskRecall, m.HighRiskPrecision, rl.LevelName,
                                         c.PrecisionScore, c.RecallScore, c.F1Score, c.Support
                                  FROM dbo.ModelRuns AS m
                                  INNER JOIN dbo.ModelClassMetrics AS c ON c.ModelRunID = m.ModelRunID
                                  INNER JOIN dbo.RiskLevels AS rl ON rl.RiskLevelID = c.RiskLevel
                                  ORDER BY m.ModelRunID, c.RiskLevel'));
    }
}

$summary = Database::all('
    SELECT s.StationID, s.StationCode, s.StationName, s.State,
           SUM(d.TotalRainMM) AS Rain, MAX(d.MaxLevelM) AS MaxLevel, MAX(d.MaxRiskLevel) AS MaxRisk,
           SUM(d.HoursAlert) AS A, SUM(d.HoursWarning) AS W, SUM(d.HoursDanger) AS D, SUM(d.HoursRecorded) AS Hrs,
           (SELECT COUNT(*) FROM dbo.Alerts AS a WHERE a.StationID = s.StationID
              AND a.IssuedAt >= ? AND a.IssuedAt < DATEADD(DAY, 1, CAST(? AS DATE))) AS Alerts
    FROM dbo.vw_bi_DailyStation AS d
    INNER JOIN dbo.Stations AS s ON s.StationID = d.StationID
    WHERE d.ReadingDate BETWEEN ? AND ?' . ($station ? ' AND s.StationID = ?' : '') . '
    GROUP BY s.StationID, s.StationCode, s.StationName, s.State
    ORDER BY SUM(d.HoursWarning + d.HoursDanger) DESC, s.StationName',
    array_merge([$from, $to, $from, $to], $station ? [$station] : []));

$exports = [
    'readings' => ['Hourly readings', 'Rainfall, water level and status for every hour in the period.'],
    'daily'    => ['Daily summary', 'One row per station per day: rain totals, peak level, hours at each status.'],
    'alerts'   => ['Alerts and notifications', 'Every alert with who was notified and whether the email was delivered.'],
    'models'   => ['Model evaluation', 'Metrics for every trained model, per risk level (ignores the date range).'],
];

layout_start('Reports', 'reports');
?>
<div class="page-head"><div><h1>Reports</h1><p>Summary for <?= e(fmt_dt($from, 'd M Y')) ?> to <?= e(fmt_dt($to, 'd M Y')) ?>. All data is synthetic.</p></div></div>

<form class="filters panel" method="get">
    <div class="field"><label for="from">From</label><input id="from" type="date" name="from" value="<?= e($from) ?>"></div>
    <div class="field"><label for="to">To</label><input id="to" type="date" name="to" value="<?= e($to) ?>"></div>
    <div class="field"><label for="station">Station</label><select id="station" name="station"><option value="">All stations</option>
        <?php foreach ($stations as $s): ?><option value="<?= (int) $s['StationID'] ?>"<?= selected($s['StationID'], $station) ?>><?= e($s['StationName']) ?></option><?php endforeach; ?></select></div>
    <button class="btn" type="submit">Update summary</button>
</form>

<section class="panel table-wrap">
    <h2>Stations in this period</h2>
    <?php if ($summary): ?>
    <table class="data">
        <thead><tr><th>Station</th><th>State</th><th class="num">Rain (mm)</th><th class="num">Peak level</th><th>Worst status</th>
            <th class="num">Hours Alert</th><th class="num">Hours Warning</th><th class="num">Hours Danger</th><th class="num">Alerts</th></tr></thead>
        <tbody>
        <?php foreach ($summary as $r): ?>
            <tr>
                <td><a href="<?= e(url('station.php?id=' . (int) $r['StationID'])) ?>"><?= e($r['StationName']) ?></a></td>
                <td><?= e($r['State']) ?></td>
                <td class="num"><?= fmt_num($r['Rain']) ?></td>
                <td class="num"><?= e(fmt_level($r['MaxLevel'])) ?></td>
                <td><?= Risk::badge($r['MaxRisk']) ?></td>
                <td class="num"><?= fmt_num($r['A']) ?></td>
                <td class="num"><?= fmt_num($r['W']) ?></td>
                <td class="num"><?= fmt_num($r['D']) ?></td>
                <td class="num"><?= fmt_num($r['Alerts']) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?><p class="muted">No readings in this period.</p><?php endif; ?>
</section>

<section class="panel">
    <h2>Download as CSV</h2>
    <p class="muted small">Uses the dates and station chosen above. Files open in Excel.</p>
    <table class="data"><tbody>
    <?php foreach ($exports as $key => [$title, $desc]): ?>
        <tr><td><strong><?= e($title) ?></strong><br><span class="muted small"><?= e($desc) ?></span></td>
            <td class="num"><a class="btn btn-secondary btn-small" href="<?= e(query_with(['export' => $key])) ?>">Download</a></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</section>
<?php layout_end();
