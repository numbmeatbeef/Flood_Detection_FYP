<?php
/** Authority and admin risk dashboard: Power BI report (if configured) plus live portal analytics. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

Auth::require('AUTHORITY', 'ADMIN');

$statuses = StationRepo::statuses();
$summary = StationRepo::summarise($statuses);
$alerts24 = (int) Database::value('
    SELECT COUNT(*) FROM dbo.Alerts
    WHERE IssuedAt > DATEADD(HOUR, -24, (SELECT MAX(ReadingTime) FROM dbo.Readings))');
$active = Database::one('SELECT TOP (1) ModelRunID, Algorithm, SessionTag, TrainedAt, F1Macro, HighRiskRecall, Accuracy FROM dbo.ModelRuns WHERE IsActive = 1');
$powerBi = Config::get('powerbi', 'embed_url');
$session = $active ? Database::all('
    SELECT Algorithm, Accuracy, F1Macro, HighRiskRecall, IsActive FROM dbo.ModelRuns
    WHERE SessionTag = ? ORDER BY F1Macro DESC', [$active['SessionTag']]) : [];

// seasonal pattern across all stations
$monthly = Database::all('
    SELECT MONTH(ReadingDate) AS M,
           AVG(CAST(TotalRainMM AS FLOAT)) * 30.4 AS RainPerMonth,
           SUM(HoursWarning + HoursDanger) AS HighHours
    FROM dbo.vw_bi_DailyStation
    GROUP BY MONTH(ReadingDate)
    ORDER BY M');
$monthNames = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
$seasonChart = [
    'type' => 'bar',
    'data' => [
        'labels' => array_map(static fn($r) => $monthNames[(int) $r['M'] - 1], $monthly),
        'datasets' => [
            ['type' => 'bar', 'label' => 'Average rainfall per station (mm)', 'data' => array_map(static fn($r) => round((float) $r['RainPerMonth']), $monthly),
             'backgroundColor' => '#1F6FD1', 'yAxisID' => 'y'],
            ['type' => 'line', 'label' => 'Hours at Warning or Danger', 'data' => array_map(static fn($r) => (int) $r['HighHours'], $monthly),
             'borderColor' => '#C62828', 'backgroundColor' => '#C62828', 'yAxisID' => 'y1', 'tension' => 0.3],
        ],
    ],
    'options' => ['scales' => [
        'y' => ['title' => ['display' => true, 'text' => 'mm per month']],
        'y1' => ['position' => 'right', 'grid' => ['drawOnChartArea' => false], 'title' => ['display' => true, 'text' => 'hours']],
    ]],
];

// hours at each level per station, last 365 days of data
$byStation = Database::all('
    SELECT s.StationCode, s.StationName,
           SUM(d.HoursAlert) AS A, SUM(d.HoursWarning) AS W, SUM(d.HoursDanger) AS D
    FROM dbo.vw_bi_DailyStation AS d
    INNER JOIN dbo.Stations AS s ON s.StationID = d.StationID AND s.IsActive = 1
    WHERE d.ReadingDate > DATEADD(DAY, -365, (SELECT CAST(MAX(ReadingTime) AS DATE) FROM dbo.Readings))
    GROUP BY s.StationCode, s.StationName
    ORDER BY SUM(d.HoursWarning + d.HoursDanger) DESC');
$stack = static fn(string $label, string $key, int $lvl): array => [
    'label' => $label, 'data' => array_map(static fn($r) => (int) $r[$key], $byStation),
    'backgroundColor' => Risk::COLOR[$lvl], 'stack' => 'h'];
$stationChart = [
    'type' => 'bar',
    'data' => ['labels' => array_column($byStation, 'StationCode'),
               'datasets' => [$stack('Alert', 'A', 1), $stack('Warning', 'W', 2), $stack('Danger', 'D', 3)]],
    'options' => ['indexAxis' => 'y', 'scales' => ['x' => ['stacked' => true, 'title' => ['display' => true, 'text' => 'hours in the last 365 days']],
                                                   'y' => ['stacked' => true]]],
];

// how the active model has done on predictions whose target hour has now been observed (last 30 days)
$track = $active ? Database::one('
    SELECT COUNT(*) AS N,
           SUM(CASE WHEN ActualLevel = PredictedLevel THEN 1 ELSE 0 END) AS Correct,
           SUM(CASE WHEN ActualLevel >= 2 THEN 1 ELSE 0 END) AS HighActual,
           SUM(CASE WHEN ActualLevel >= 2 AND PredictedLevel >= 2 THEN 1 ELSE 0 END) AS HighCaught
    FROM dbo.Predictions
    WHERE ModelRunID = ? AND ActualLevel IS NOT NULL
      AND TargetTime > DATEADD(DAY, -30, (SELECT MAX(ReadingTime) FROM dbo.Readings))', [(int) $active['ModelRunID']]) : null;

layout_start('Risk dashboard', 'dashboard', ['chart', 'map']);
?>
<div class="page-head">
    <div><h1>Risk dashboard</h1><p>Selangor stations, latest reading <?= e(fmt_dt($summary['latest'])) ?>. Predictions look 6 hours ahead.</p></div>
    <div class="actions"><a class="btn btn-secondary" href="<?= e(url('authority/predictions.php')) ?>">All predictions</a>
        <a class="btn btn-secondary" href="<?= e(url('reports.php')) ?>">Export data</a></div>
</div>

<div class="figures">
    <div class="figure <?= $summary['predicted_high'] ? 'is-danger' : '' ?>"><strong><?= $summary['predicted_high'] ?></strong><span>stations expected at Warning or Danger in 6 h</span></div>
    <div class="figure <?= $summary['current_alert'] ? 'is-warning' : '' ?>"><strong><?= $summary['current_alert'] ?></strong><span>stations at Alert or above now</span></div>
    <div class="figure"><strong><?= $alerts24 ?></strong><span>alerts in the last 24 h</span></div>
    <div class="figure"><strong><?= $summary['stations'] ?></strong><span>stations monitored</span></div>
    <div class="figure"><strong><?= $active ? pct($active['HighRiskRecall']) : '—' ?></strong>
        <span><?= $active ? 'of Warning/Danger hours caught by ' . e($active['Algorithm']) . ' in testing' : 'no active model' ?></span></div>
</div>

<section class="panel">
    <div class="panel-head"><h2>Power BI report</h2><?php if ($powerBi !== ''): ?><a href="<?= e($powerBi) ?>" target="_blank" rel="noopener">Open in Power BI</a><?php endif; ?></div>
    <?php if ($powerBi !== ''): ?>
        <iframe class="powerbi-frame" title="Power BI flood risk report" src="<?= e($powerBi) ?>" allowfullscreen></iframe>
    <?php else: ?>
        <div class="empty"><p>The Power BI report is not embedded yet.</p>
            <p class="small"><?= Auth::is('ADMIN') ? 'Publish the report and set <code>[powerbi] embed_url</code> in config/app.ini (see powerbi/POWERBI_GUIDE.md).' : 'JPS Selangor will publish the report here.' ?></p></div>
    <?php endif; ?>
</section>

<section class="panel">
    <h2>Priority ranking</h2>
    <p class="muted small">Selangor stations ranked by the level expected in 6 hours, then by the level now. Confidence is the model's probability for its predicted level.</p>
    <div class="table-wrap"><table class="data">
        <thead><tr><th class="num">#</th><th>Station</th><th>District</th><th class="num">Level now</th><th>Now</th><th>In 6 hours</th><th class="num">6 h confidence</th><th class="num">Rain 24 h</th><th>Reading</th></tr></thead>
        <tbody>
        <?php foreach ($statuses as $rank => $s): $fresh = (bool) $s['PredictionIsFresh']; ?>
            <tr>
                <td class="num"><?= $rank + 1 ?></td>
                <td><a href="<?= e(url('station.php?id=' . (int) $s['StationID'])) ?>"><?= e($s['StationName']) ?></a></td>
                <td><?= e($s['District']) ?></td>
                <td class="num"><?= e(fmt_level($s['WaterLevelM'])) ?></td>
                <td><?= Risk::badge($s['CurrentLevel']) ?></td>
                <td><?= $fresh ? Risk::badge($s['PredictedLevel']) : '<span class="muted small">Not predicted</span>' ?></td>
                <td class="num"><?= $fresh ? pct(max((float) $s['ProbNormal'], (float) $s['ProbAlert'], (float) $s['ProbWarning'], (float) $s['ProbDanger'])) : '—' ?></td>
                <td class="num"><?= e(fmt_num($s['Rain24h'], 1)) ?> mm</td>
                <td class="nowrap"><?= e(fmt_dt($s['ReadingTime'], 'd M H:i')) ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</section>

<div class="grid-2">
    <section class="panel">
        <h2>Risk by location (Selangor)</h2>
        <div class="map" data-map="map-data" style="height:360px"></div>
        <?= json_script('map-data', map_points($statuses)) ?>
    </section>
    <section class="panel">
        <h2>Hours at each level, by station</h2>
        <?php if ($byStation): ?>
            <div class="chart-box" style="height:360px"><canvas data-chart="chart-stations" aria-label="Hours at each level by station"></canvas></div>
            <?= json_script('chart-stations', $stationChart) ?>
        <?php else: ?><p class="muted">No readings yet.</p><?php endif; ?>
    </section>
</div>

<div class="grid-2" style="margin-top:20px">
    <section class="panel">
        <h2>Monsoon season pattern</h2>
        <p class="muted small">Average monthly rainfall and total hours at Warning or Danger, all stations and years.</p>
        <?php if ($monthly): ?>
            <div class="chart-box"><canvas data-chart="chart-season" aria-label="Seasonal rainfall and high-risk hours"></canvas></div>
            <?= json_script('chart-season', $seasonChart) ?>
        <?php else: ?><p class="muted">No readings yet.</p><?php endif; ?>
    </section>
    <section class="panel">
        <h2>Model reliability</h2>
        <?php if ($active): ?>
            <p>Active model: <strong><?= e($active['Algorithm']) ?></strong>, trained <?= e(fmt_dt($active['TrainedAt'])) ?>.
                Hold-out test accuracy <?= pct($active['Accuracy'], 1) ?>, macro F1 <?= fmt_num($active['F1Macro'], 3) ?>.</p>
            <?php if ($track && (int) $track['N'] > 0): ?>
                <dl class="readout">
                    <div><dt>Last 30 days</dt><dd><?= pct((int) $track['Correct'] / (int) $track['N'], 1) ?> of <?= fmt_num($track['N']) ?> checked predictions were exactly right</dd></div>
                    <div><dt>High risk</dt><dd><?= (int) $track['HighActual'] > 0
                        ? pct((int) $track['HighCaught'] / (int) $track['HighActual'], 0) . ' of ' . (int) $track['HighActual'] . ' Warning/Danger hours were predicted 6 h ahead'
                        : 'No Warning or Danger hours in this period' ?></dd></div>
                </dl>
            <?php else: ?>
                <p class="muted">No predictions have been checked against actual readings yet.</p>
            <?php endif; ?>
            <?php if (count($session) > 1): ?>
                <table class="data" style="margin-top:12px">
                    <thead><tr><th>Model (same test period)</th><th class="num">Accuracy</th><th class="num">Macro F1</th><th class="num">Warning/Danger recall</th></tr></thead>
                    <tbody><?php foreach ($session as $m): ?>
                        <tr><td><?= e($m['Algorithm']) ?><?= (int) $m['IsActive'] ? ' <span class="badge badge-normal">Active</span>' : '' ?></td>
                            <td class="num"><?= pct($m['Accuracy'], 1) ?></td><td class="num"><?= fmt_num($m['F1Macro'], 3) ?></td>
                            <td class="num"><?= pct($m['HighRiskRecall'], 1) ?></td></tr>
                    <?php endforeach; ?></tbody>
                </table>
            <?php endif; ?>
            <?php if (Auth::is('ADMIN')): ?><p style="margin-top:10px"><a href="<?= e(url('admin/model.php')) ?>">Model details and retraining</a></p><?php endif; ?>
        <?php else: ?>
            <p class="muted">No model is active. An administrator needs to train one.</p>
        <?php endif; ?>
    </section>
</div>
<?php layout_end();
