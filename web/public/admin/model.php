<?php
/** Model training, comparison, evaluation detail, activation and prediction runs. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

$admin = Auth::require('ADMIN');
$uid = (string) $admin['UserID'];

if (is_post()) {
    Csrf::verify();
    $action = input('action');
    if ($action === 'train') {
        $algos = array_values(array_intersect((array) ($_POST['algos'] ?? []), ['rf', 'lr', 'xgb']));
        if (!$algos) {
            flash('error', 'Choose at least one algorithm.');
            redirect('admin/model.php');
        }
        $activate = in_array(input('activate'), ['rf', 'best', 'none'], true) ? input('activate') : 'rf';
        $runs = [PythonRunner::run('train_model.py', array_merge(['--only'], $algos, ['--activate', $activate, '--user-id', $uid]))];
        if ($runs[0]['ok'] && $activate !== 'none' && isset($_POST['then_predict'])) {
            $runs[] = PythonRunner::run('predict.py', ['--backfill-days', '30', '--user-id', $uid]);
            $runs[] = PythonRunner::run('predict.py', ['--user-id', $uid]);
        }
        remember_run(Pipeline::combine($runs));
    } elseif ($action === 'activate') {
        $id = input_int('run');
        Database::exec('EXEC dbo.sp_ActivateModel @ModelRunID = ?', [$id]);
        Logger::log('AUDIT', 'trainer', "Model run $id activated");
        $runs = [PythonRunner::run('predict.py', ['--user-id', $uid])];
        remember_run(Pipeline::combine($runs));
    } elseif ($action === 'predict') {
        $days = max(0, min(90, input_int('days', 0)));
        $args = $days > 0 ? ['--backfill-days', (string) $days, '--user-id', $uid] : ['--user-id', $uid];
        $run = PythonRunner::run('predict.py', $args);
        $summary = [];
        if ($run['ok'] && $days === 0) {
            $summary = ['alerts' => AlertService::generate(), 'emails' => AlertService::dispatch()];
        }
        remember_run(Pipeline::combine([$run], $summary));
    }
    redirect('admin/model.php' . (input('session') !== '' ? '?session=' . rawurlencode(input('session')) : ''));
}

$sessions = Database::all('SELECT SessionTag, MAX(TrainedAt) AS TrainedAt, COUNT(*) AS Models, MAX(CAST(IsActive AS INT)) AS HasActive
                           FROM dbo.ModelRuns GROUP BY SessionTag ORDER BY MAX(TrainedAt) DESC');
$activeRun = Database::one('SELECT * FROM dbo.ModelRuns WHERE IsActive = 1');
$session = input('session') ?: ($activeRun['SessionTag'] ?? ($sessions[0]['SessionTag'] ?? ''));
$runs = $session ? Database::all('SELECT * FROM dbo.ModelRuns WHERE SessionTag = ? ORDER BY F1Macro DESC', [$session]) : [];
$runIds = array_map('intval', array_column($runs, 'ModelRunID'));
$defaultRun = $runs ? (int) $runs[0]['ModelRunID'] : 0;
if ($activeRun && in_array((int) $activeRun['ModelRunID'], $runIds, true)) {
    $defaultRun = (int) $activeRun['ModelRunID'];
}
$runId = in_array(input_int('run'), $runIds, true) ? input_int('run') : $defaultRun;
$run = null;
foreach ($runs as $r) {
    if ((int) $r['ModelRunID'] === $runId) {
        $run = $r;
    }
}
$classMetrics = $runId ? Database::all('SELECT * FROM dbo.ModelClassMetrics WHERE ModelRunID = ? ORDER BY RiskLevel', [$runId]) : [];
$confusionRows = $runId ? Database::all('SELECT ActualLevel, PredictedLevel, Cnt FROM dbo.ModelConfusion WHERE ModelRunID = ?', [$runId]) : [];
$features = $runId ? Database::all('SELECT FeatureName, Importance FROM dbo.ModelFeatureImportance WHERE ModelRunID = ? ORDER BY Importance DESC', [$runId]) : [];
$confusion = array_fill(0, 4, array_fill(0, 4, 0));
foreach ($confusionRows as $c) {
    $confusion[(int) $c['ActualLevel']][(int) $c['PredictedLevel']] = (int) $c['Cnt'];
}
$maxImportance = $features ? max(array_map(static fn($f) => (float) $f['Importance'], $features)) : 1;

$featureLabels = [
    'wl_norm' => 'Water level (relative to station range)', 'gap_warning' => 'Distance below Warning', 'gap_danger' => 'Distance below Danger',
    'current_level' => 'Current status', 'wl_norm_lag1' => 'Level 1 h ago', 'wl_norm_lag3' => 'Level 3 h ago', 'wl_norm_lag6' => 'Level 6 h ago',
    'rise_1h' => 'Rise over 1 h', 'rise_3h' => 'Rise over 3 h', 'rise_6h' => 'Rise over 6 h',
    'rain_1h' => 'Rain, last hour', 'rain_3h' => 'Rain, 3 h', 'rain_6h' => 'Rain, 6 h', 'rain_12h' => 'Rain, 12 h', 'rain_24h' => 'Rain, 24 h', 'rain_72h' => 'Rain, 72 h',
    'month_sin' => 'Month (cycle, sine)', 'month_cos' => 'Month (cycle, cosine)', 'is_monsoon' => 'Northeast monsoon season',
];

$compare = [
    'type' => 'bar',
    'data' => [
        'labels' => ['Accuracy', 'Macro precision', 'Macro recall', 'Macro F1', 'Warning/Danger recall', 'Warning/Danger precision'],
        'datasets' => array_map(static fn($r, $i) => [
            'label' => $r['Algorithm'],
            'data' => array_map('floatval', [$r['Accuracy'], $r['PrecisionMacro'], $r['RecallMacro'], $r['F1Macro'], $r['HighRiskRecall'], $r['HighRiskPrecision']]),
            'backgroundColor' => ['#1F6FD1', '#0B2545', '#8EC5FF'][$i % 3],
        ], $runs, array_keys($runs)),
    ],
    'options' => ['scales' => ['y' => ['min' => 0, 'max' => 1]]],
];

layout_start('Models', 'models', ['chart']);
?>
<div class="page-head"><div><h1>Models</h1>
    <p>Each model predicts a station's JPS status 6 hours ahead. Random Forest is the main model; Logistic Regression and XGBoost are baselines.
        All are tested on the same, most recent part of the data, which the models never saw during training.</p></div></div>

<?= python_output(take_run()) ?>

<div class="grid-2">
    <form method="post" class="panel" data-busy="Training, this can take a minute or two...">
        <?= Csrf::field() ?><input type="hidden" name="action" value="train">
        <h2>Train models</h2>
        <fieldset><legend>Algorithms</legend>
            <label class="check"><input type="checkbox" name="algos[]" value="rf" checked> Random Forest</label>
            <label class="check"><input type="checkbox" name="algos[]" value="lr" checked> Logistic Regression</label>
            <label class="check"><input type="checkbox" name="algos[]" value="xgb" checked> XGBoost</label>
        </fieldset>
        <div class="field"><label for="activate">Afterwards, use for live predictions</label>
            <select id="activate" name="activate"><option value="rf">The new Random Forest</option><option value="best">Whichever has the best macro F1</option><option value="none">Keep the current model</option></select></div>
        <div class="field"><label class="check"><input type="checkbox" name="then_predict" value="1" checked>
            <span>Then predict the last 30 days and the current hour with the new model</span></label></div>
        <button class="btn" type="submit">Train</button>
    </form>
    <section class="panel">
        <h2>Run predictions</h2>
        <?php if ($activeRun): ?>
            <p>Active: <strong><?= e($activeRun['Algorithm']) ?></strong> from session <?= e($activeRun['SessionTag']) ?>.</p>
            <form method="post" data-busy="Predicting..." style="margin-bottom:12px"><?= Csrf::field() ?><input type="hidden" name="action" value="predict"><input type="hidden" name="days" value="0">
                <button class="btn" type="submit">Predict the latest hour and raise alerts</button></form>
            <form method="post" data-busy="Predicting..." class="filters"><?= Csrf::field() ?><input type="hidden" name="action" value="predict">
                <div class="field"><label for="days">Backfill days</label><input id="days" name="days" type="number" min="1" max="90" value="30"></div>
                <button class="btn btn-secondary" type="submit">Predict past hours</button></form>
            <p class="hint">Backfilled predictions let the dashboard compare predicted and actual levels. They never raise alerts.</p>
        <?php else: ?>
            <p class="muted">Train a model first.</p>
        <?php endif; ?>
    </section>
</div>

<?php if ($runs): ?>
<section class="panel" style="margin-top:20px">
    <div class="panel-head">
        <h2>Comparison</h2>
        <form method="get" class="actions"><label for="session" class="small">Training session</label>
            <select id="session" name="session" onchange="this.form.submit()">
                <?php foreach ($sessions as $s): ?><option value="<?= e($s['SessionTag']) ?>"<?= selected($s['SessionTag'], $session) ?>><?= e($s['SessionTag']) ?> (<?= (int) $s['Models'] ?> models<?= (int) $s['HasActive'] ? ', active' : '' ?>)</option><?php endforeach; ?>
            </select><noscript><button class="btn btn-small" type="submit">Show</button></noscript></form>
    </div>
    <p class="muted small">Trained on <?= e(fmt_dt($runs[0]['TrainStart'], 'd M Y')) ?> to <?= e(fmt_dt($runs[0]['TrainEnd'], 'd M Y')) ?> (<?= fmt_num($runs[0]['TrainRows']) ?> rows);
        tested on <?= e(fmt_dt($runs[0]['TestStart'], 'd M Y')) ?> to <?= e(fmt_dt($runs[0]['TestEnd'], 'd M Y')) ?> (<?= fmt_num($runs[0]['TestRows']) ?> rows).</p>
    <div class="table-wrap"><table class="data">
        <thead><tr><th>Model</th><th class="num">Accuracy</th><th class="num">Precision</th><th class="num">Recall</th><th class="num">Macro F1</th><th class="num">Weighted F1</th>
            <th class="num">Warning+ recall</th><th class="num">Warning+ precision</th><th class="num">Train time</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($runs as $r): ?>
            <tr>
                <td><a href="<?= e(query_with(['run' => $r['ModelRunID']])) ?>"><?= e($r['Algorithm']) ?></a>
                    <?= (int) $r['IsActive'] ? '<span class="badge badge-normal">Active</span>' : '' ?></td>
                <td class="num"><?= fmt_num($r['Accuracy'], 3) ?></td>
                <td class="num"><?= fmt_num($r['PrecisionMacro'], 3) ?></td>
                <td class="num"><?= fmt_num($r['RecallMacro'], 3) ?></td>
                <td class="num"><strong><?= fmt_num($r['F1Macro'], 3) ?></strong></td>
                <td class="num"><?= fmt_num($r['F1Weighted'], 3) ?></td>
                <td class="num"><?= fmt_num($r['HighRiskRecall'], 3) ?></td>
                <td class="num"><?= fmt_num($r['HighRiskPrecision'], 3) ?></td>
                <td class="num"><?= fmt_num($r['TrainSeconds'], 1) ?> s</td>
                <td><?php if (!(int) $r['IsActive']): ?>
                    <form method="post" data-busy="Activating..." data-confirm="Use <?= e($r['Algorithm']) ?> for live predictions?"><?= Csrf::field() ?>
                        <input type="hidden" name="action" value="activate"><input type="hidden" name="run" value="<?= (int) $r['ModelRunID'] ?>"><input type="hidden" name="session" value="<?= e($session) ?>">
                        <button class="btn btn-small btn-secondary" type="submit">Activate</button></form>
                <?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <div class="chart-box" style="margin-top:16px"><canvas data-chart="chart-compare" aria-label="Model comparison chart"></canvas></div>
    <?= json_script('chart-compare', $compare) ?>
    <p class="note">Macro scores weight the four levels equally, so the rare Warning and Danger levels count as much as Normal.
        Warning+ recall is the share of hours that were really at Warning or Danger that the model flagged as Warning or Danger.</p>
</section>

<?php if ($run): ?>
<h2 style="margin-top:28px">Detail: <?= e($run['Algorithm']) ?></h2>
<div class="grid-2">
    <section class="panel">
        <h2>By level</h2>
        <table class="data">
            <thead><tr><th>Level</th><th class="num">Precision</th><th class="num">Recall</th><th class="num">F1</th><th class="num">Test hours</th></tr></thead>
            <tbody>
            <?php foreach ($classMetrics as $c): ?>
                <tr><td><?= Risk::badge($c['RiskLevel']) ?></td><td class="num"><?= fmt_num($c['PrecisionScore'], 3) ?></td>
                    <td class="num"><?= fmt_num($c['RecallScore'], 3) ?></td><td class="num"><?= fmt_num($c['F1Score'], 3) ?></td>
                    <td class="num"><?= fmt_num($c['Support']) ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <h3 style="margin-top:20px">Confusion matrix</h3>
        <p class="muted small">Rows are the actual level 6 hours later, columns are what the model predicted.</p>
        <div class="table-wrap"><table class="data confusion">
            <thead><tr><th>Actual \ Predicted</th><?php foreach (Risk::NAMES as $name): ?><th><?= e($name) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($confusion as $actual => $row): $rowTotal = max(1, array_sum($row)); ?>
                <tr><th><?= e(Risk::NAMES[$actual]) ?></th>
                    <?php foreach ($row as $pred => $cnt): $share = $cnt / $rowTotal; ?>
                        <td class="<?= $actual === $pred ? 'diag' : '' ?>" style="background:rgba(13,110,122,<?= round($share * 0.55, 3) ?>)" title="<?= pct($share, 1) ?> of actual <?= e(Risk::NAMES[$actual]) ?>"><?= fmt_num($cnt) ?></td>
                    <?php endforeach; ?></tr>
            <?php endforeach; ?>
            </tbody>
        </table></div>
    </section>
    <section class="panel">
        <h2>What the model relies on</h2>
        <p class="muted small"><?= $run['Algorithm'] === 'LogisticRegression' ? 'Average absolute coefficient on standardised features, scaled to sum to 1.' : 'Feature importance, scaled to sum to 1.' ?></p>
        <table class="data"><tbody>
        <?php foreach ($features as $f): ?>
            <tr><td class="small"><?= e($featureLabels[$f['FeatureName']] ?? $f['FeatureName']) ?></td>
                <td style="width:45%"><div class="bar-cell"><span class="prob-track"><span class="prob-fill fill-normal" style="background:var(--river);width:<?= round((float) $f['Importance'] / $maxImportance * 100, 1) ?>%"></span></span>
                    <span class="num small"><?= pct($f['Importance'], 1) ?></span></div></td></tr>
        <?php endforeach; ?>
        </tbody></table>
    </section>
</div>
<details class="panel" style="margin-top:20px"><summary>Hyperparameters and model file</summary>
    <pre><?= e(json_encode(json_decode((string) $run['Hyperparameters'], true), JSON_PRETTY_PRINT)) ?></pre>
    <p class="small">File: <code>python/<?= e($run['ModelPath']) ?></code></p></details>
<?php endif; ?>
<?php else: ?>
    <div class="empty" style="margin-top:20px"><p>No models trained yet. Generate the synthetic dataset first, then train.</p></div>
<?php endif; ?>
<?php layout_end();
