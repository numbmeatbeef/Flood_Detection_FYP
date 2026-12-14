<?php
/** One station: gauge, thresholds, prediction, level and rainfall chart, recent predictions and alerts. */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

$id = input_int('id');
$s = $id ? StationRepo::status($id) : null;
if ($s === null || (!(int) $s['IsActive'] && !Auth::is('ADMIN'))) {
    http_response_code(404);
    render_error_page('Station not found', 'This station does not exist or is no longer monitored.');
    exit;
}

$user = Auth::user();
$isPublic = Auth::is('PUBLIC');
$subscribed = $isPublic && Database::value('SELECT 1 FROM dbo.Subscriptions WHERE UserID = ? AND StationID = ?', [Auth::id(), $id]);

if (is_post() && $isPublic) {
    Csrf::verify();
    if ($subscribed) {
        Database::exec('DELETE FROM dbo.Subscriptions WHERE UserID = ? AND StationID = ?', [Auth::id(), $id]);
        flash('success', 'You will no longer get alerts for this station.');
    } else {
        Database::exec('INSERT INTO dbo.Subscriptions (UserID, StationID) VALUES (?, ?)', [Auth::id(), $id]);
        flash('success', Auth::user()['TelegramChatID'] ? 'You will get Telegram Bot alerts for this station.' : 'You will get alerts for this station. Add your Telegram Chat ID in Account to receive them on Telegram.');
    }
    redirect('station.php?id=' . $id);
}

$ranges = [72 => '3 days', 168 => '7 days', 720 => '30 days'];
$hours = array_key_exists(input_int('h', 72), $ranges) ? input_int('h', 72) : 72;
$series = StationRepo::series($id, $hours);
$predictions = StationRepo::recentPredictions($id, 12);
$alerts = Database::all('SELECT TOP (5) AlertID, RiskLevel, IssuedAt, TargetTime, Probability FROM dbo.Alerts WHERE StationID = ? ORDER BY IssuedAt DESC', [$id]);

$labels = array_map(static fn($r) => fmt_dt($r['ReadingTime'], $hours > 168 ? 'd M' : 'd M H:i'), $series);
$levels = array_map(static fn($r) => (float) $r['WaterLevelM'], $series);
$rain = array_map(static fn($r) => (float) $r['RainfallMM'], $series);
$line = static fn(string $label, float $value, string $colour): array => [
    'type' => 'line', 'label' => $label, 'data' => array_fill(0, count($series), $value),
    'borderColor' => $colour, 'borderDash' => [6, 4], 'borderWidth' => 1.5, 'pointRadius' => 0, 'yAxisID' => 'y',
];
$chart = [
    'type' => 'bar',
    'data' => [
        'labels' => $labels,
        'datasets' => [
            ['type' => 'line', 'label' => 'Water level (m)', 'data' => $levels, 'borderColor' => '#0B2545',
             'backgroundColor' => 'rgba(90,169,201,0.22)', 'fill' => 'start', 'borderWidth' => 2, 'pointRadius' => 0,
             'tension' => 0.25, 'yAxisID' => 'y', 'order' => 1],
            $line('Alert', (float) $s['AlertLevel'], Risk::COLOR[1]),
            $line('Warning', (float) $s['WarningLevel'], Risk::COLOR[2]),
            $line('Danger', (float) $s['DangerLevel'], Risk::COLOR[3]),
            ['type' => 'bar', 'label' => 'Rainfall (mm/h)', 'data' => $rain, 'backgroundColor' => '#1F6FD1',
             'yAxisID' => 'y1', 'order' => 2, 'barPercentage' => 1.0, 'categoryPercentage' => 1.0],
        ],
    ],
    'options' => [
        'interaction' => ['mode' => 'index', 'intersect' => false],
        'scales' => [
            'x' => ['ticks' => ['maxTicksLimit' => 10, 'maxRotation' => 0]],
            'y' => ['title' => ['display' => true, 'text' => 'Water level (m)'], 'beginAtZero' => false,
                    'suggestedMin' => (float) $s['NormalLevel'] - 0.6 * ((float) $s['AlertLevel'] - (float) $s['NormalLevel']),
                    'suggestedMax' => (float) $s['DangerLevel'] + 0.1 * ((float) $s['DangerLevel'] - (float) $s['NormalLevel'])],
            // rain hangs from the top, the way hydrologists draw a hyetograph
            'y1' => ['position' => 'right', 'reverse' => true, 'beginAtZero' => true,
                     'max' => max(10, (int) ceil(($rain ? max($rain) : 0) * 3 / 10) * 10), 'grid' => ['drawOnChartArea' => false],
                     'title' => ['display' => true, 'text' => 'Rainfall (mm/h)']],
        ],
    ],
];

layout_start($s['StationName'], 'board', ['chart']);
?>
<div class="page-head">
    <div>
        <h1><?= e($s['StationName']) ?></h1>
        <p><?= e($s['RiverName']) ?>, <?= e($s['District']) ?>, <?= e($s['State']) ?>. Station code <?= e($s['StationCode']) ?>.
            <?php if (!(int) $s['IsActive']): ?><span class="badge badge-none">Inactive</span><?php endif; ?></p>
    </div>
    <div class="actions">
        <?php if ($isPublic): ?>
            <form method="post"><?= Csrf::field() ?>
                <button class="btn <?= $subscribed ? 'btn-secondary' : '' ?>" type="submit"><?= $subscribed ? 'Stop alerts for this station' : 'Get Telegram alerts for this station' ?></button>
            </form>
        <?php elseif (!$user): ?>
            <a class="btn" href="<?= e(url('register.php')) ?>">Get Telegram alerts for this station</a>
        <?php endif; ?>
    </div>
</div>

<section class="panel station-hero">
    <div><?= staff_gauge($s, 200) ?></div>
    <div>
        <h2>Now: <?= e(fmt_level($s['WaterLevelM'])) ?> <?= Risk::badge($s['CurrentLevel'], true) ?></h2>
        <p class="muted">Reading at <?= e(fmt_dt($s['ReadingTime'])) ?>. Rain in the last 24 hours: <?= e(fmt_num($s['Rain24h'], 1)) ?> mm.</p>
        <dl class="thresholds">
            <div class="t-normal"><dt>Normal</dt><dd><?= e(fmt_level($s['NormalLevel'])) ?></dd></div>
            <div class="t-alert"><dt>Alert (Waspada)</dt><dd><?= e(fmt_level($s['AlertLevel'])) ?></dd></div>
            <div class="t-warning"><dt>Warning (Amaran)</dt><dd><?= e(fmt_level($s['WarningLevel'])) ?></dd></div>
            <div class="t-danger"><dt>Danger (Bahaya)</dt><dd><?= e(fmt_level($s['DangerLevel'])) ?></dd></div>
        </dl>
    </div>
    <div>
        <?php if ($s['PredictionIsFresh']): ?>
            <h2>In 6 hours: <?= Risk::badge($s['PredictedLevel'], true) ?></h2>
            <p class="muted small">Expected around <?= e(fmt_dt($s['TargetTime'])) ?>. How likely each level is:</p>
            <?= prob_bars($s) ?>
        <?php else: ?>
            <h2>In 6 hours</h2>
            <p class="muted">No prediction for the latest reading yet. Predictions run after each new hourly reading.</p>
        <?php endif; ?>
    </div>
</section>

<section class="panel">
    <div class="panel-head">
        <h2>Hydrograph and hyetograph</h2>
        <nav class="actions" aria-label="Time range">
            <?php foreach ($ranges as $h => $label): ?>
                <a class="btn btn-small <?= $h === $hours ? '' : 'btn-quiet' ?>" href="<?= e(query_with(['h' => $h])) ?>"><?= e($label) ?></a>
            <?php endforeach; ?>
        </nav>
    </div>
    <?php if ($series): ?>
        <div class="chart-box tall"><canvas data-chart="chart-station" aria-label="Water level and rainfall chart"></canvas></div>
        <?= json_script('chart-station', $chart) ?>
    <?php else: ?>
        <div class="empty"><p>No readings for this station yet.</p></div>
    <?php endif; ?>
</section>

<div class="grid-2">
    <section class="panel">
        <h2>Recent predictions</h2>
        <?php if ($predictions): ?>
            <div class="table-wrap"><table class="data">
                <thead><tr><th>Made at</th><th>For</th><th>Predicted</th><th>Actual</th></tr></thead>
                <tbody>
                <?php foreach ($predictions as $p): ?>
                    <tr>
                        <td class="nowrap"><?= e(fmt_dt($p['IssuedAt'], 'd M H:i')) ?></td>
                        <td class="nowrap"><?= e(fmt_dt($p['TargetTime'], 'd M H:i')) ?></td>
                        <td><?= Risk::badge($p['PredictedLevel']) ?></td>
                        <td><?= $p['ActualLevel'] === null ? '<span class="muted small">Not yet</span>' : Risk::badge($p['ActualLevel']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php else: ?>
            <p class="muted">No predictions yet.</p>
        <?php endif; ?>
    </section>
    <section class="panel">
        <h2>Recent alerts</h2>
        <?php if ($alerts): ?>
            <div class="table-wrap"><table class="data">
                <thead><tr><th>Raised</th><th>Level</th><th>Expected at</th><th class="num">Confidence</th></tr></thead>
                <tbody>
                <?php foreach ($alerts as $a): ?>
                    <tr>
                        <td class="nowrap"><?= e(fmt_dt($a['IssuedAt'], 'd M H:i')) ?></td>
                        <td><?= Risk::badge($a['RiskLevel']) ?></td>
                        <td class="nowrap"><?= e(fmt_dt($a['TargetTime'], 'd M H:i')) ?></td>
                        <td class="num"><?= pct($a['Probability']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table></div>
        <?php else: ?>
            <p class="muted">No alerts have been raised for this station.</p>
        <?php endif; ?>
    </section>
</div>
<?php layout_end();
