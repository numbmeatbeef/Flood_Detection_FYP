<?php
/** Flood data: simulated feed (full dataset, add hours, inject storms) and the manual CSV import fallback. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

/**
 * Validates an uploaded CSV (StationCode,ReadingTime,RainfallMM,WaterLevelM) row by row and loads the accepted rows
 * as real (IsSynthetic = 0) readings under a new DataBatches row of type CSV. Rejected rows are counted by reason
 * and the first few are kept in the batch's ValidationSummary so the Ingestion Log can show them.
 *
 * @param array<int, array<string, mixed>> $stations active stations (StationID, StationCode)
 * @return array{error: ?string, batch_id: int, accepted: int, rejected: int}
 */
function import_readings_csv(?array $file, int $userId, array $stations): array
{
    $fail = static fn(string $m): array => ['error' => $m, 'batch_id' => 0, 'accepted' => 0, 'rejected' => 0];
    if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return $fail('Choose a CSV file to upload.');
    }
    if ((int) $file['size'] > 5 * 1024 * 1024) {
        return $fail('The file is larger than 5 MB. Split it into smaller files.');
    }
    $handle = fopen((string) $file['tmp_name'], 'rb');
    if ($handle === false) {
        return $fail('The uploaded file could not be read.');
    }
    $header = fgetcsv($handle);
    $header = $header === false || $header === null ? [] : array_map(static fn($h) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $h))), $header);
    if ($header !== ['stationcode', 'readingtime', 'rainfallmm', 'waterlevelm']) {
        fclose($handle);
        return $fail('The first row must be exactly: StationCode,ReadingTime,RainfallMM,WaterLevelM');
    }

    $byCode = [];
    foreach (Database::all('SELECT StationID, StationCode, AlertLevel, WarningLevel, DangerLevel FROM dbo.Stations WHERE IsActive = 1') as $st) {
        $byCode[strtoupper((string) $st['StationCode'])] = $st;
    }
    $existing = [];   // "stationId|time" already in dbo.Readings, loaded lazily per station
    $seen = [];
    $accepted = [];
    $reasons = [];
    $samples = [];
    $rowNo = 1;
    $read = 0;
    $reject = static function (string $reason, int $rowNo, array $raw) use (&$reasons, &$samples): void {
        $reasons[$reason] = ($reasons[$reason] ?? 0) + 1;
        if (count($samples) < 25) {
            $samples[] = ['row' => $rowNo, 'reason' => $reason, 'data' => implode(',', array_map('strval', $raw))];
        }
    };

    while (($raw = fgetcsv($handle)) !== false) {
        $rowNo++;
        if ($raw === [null] || $raw === []) {
            continue;   // blank line
        }
        if (++$read > 20000) {
            $reject('More than 20,000 rows (extra rows ignored)', $rowNo, $raw);
            break;
        }
        if (count($raw) !== 4) {
            $reject('Wrong number of columns', $rowNo, $raw);
            continue;
        }
        [$code, $time, $rain, $level] = array_map('trim', $raw);
        $st = $byCode[strtoupper($code)] ?? null;
        if ($st === null) {
            $reject('Unknown or inactive StationCode', $rowNo, $raw);
            continue;
        }
        $dt = DateTime::createFromFormat('!Y-m-d H:i:s', $time) ?: DateTime::createFromFormat('!Y-m-d H:i', $time) ?: DateTime::createFromFormat('!Y-m-d\TH:i', $time);
        if ($dt === false) {
            $reject('ReadingTime is not YYYY-MM-DD HH:MM', $rowNo, $raw);
            continue;
        }
        if ($dt->format('i:s') !== '00:00') {
            $reject('ReadingTime must be on the hour', $rowNo, $raw);
            continue;
        }
        if ($dt > new DateTime('+1 hour')) {
            $reject('ReadingTime is in the future', $rowNo, $raw);
            continue;
        }
        if (!is_numeric($rain) || (float) $rain < 0 || (float) $rain > 300) {
            $reject('RainfallMM must be a number from 0 to 300', $rowNo, $raw);
            continue;
        }
        if (!is_numeric($level) || (float) $level < -1 || (float) $level > 120) {
            $reject('WaterLevelM must be a number from -1 to 120', $rowNo, $raw);
            continue;
        }
        $key = (int) $st['StationID'] . '|' . $dt->format('Y-m-d H:i:s');
        if (isset($seen[$key])) {
            $reject('Duplicate station and time inside the file', $rowNo, $raw);
            continue;
        }
        $seen[$key] = true;
        $sid = (int) $st['StationID'];
        if (!isset($existing[$sid])) {
            $existing[$sid] = array_fill_keys(array_map(
                static fn($r) => date('Y-m-d H:i:s', strtotime((string) $r['ReadingTime'])),
                Database::all('SELECT ReadingTime FROM dbo.Readings WHERE StationID = ?', [$sid])), true);
        }
        if (isset($existing[$sid][$dt->format('Y-m-d H:i:s')])) {
            $reject('A reading for this station and time already exists', $rowNo, $raw);
            continue;
        }
        $lv = (float) $level;
        $risk = $lv >= (float) $st['DangerLevel'] ? 3 : ($lv >= (float) $st['WarningLevel'] ? 2 : ($lv >= (float) $st['AlertLevel'] ? 1 : 0));
        $accepted[] = [$sid, $dt->format('Y-m-d H:i:s'), round((float) $rain, 2), round($lv, 2), $risk];
    }
    fclose($handle);

    $rejected = array_sum($reasons);
    if (!$accepted && !$rejected) {
        return $fail('The file has a header but no data rows.');
    }
    $times = array_column($accepted, 1);
    $summary = [
        'source' => 'manual_csv', 'filename' => mb_substr((string) $file['name'], 0, 120),
        'rows_read' => $read, 'accepted' => count($accepted), 'rejected' => $rejected,
        'rejected_by_reason' => $reasons, 'rejected_examples' => $samples,
    ];
    $batchId = (int) Database::transaction(static function () use ($accepted, $times, $summary, $userId): int {
        $now = date('Y-m-d H:i:s');
        $id = (int) Database::value(
            "INSERT INTO dbo.DataBatches (BatchType, CreatedBy, PeriodStart, PeriodEnd, StationCount, RecordCount, RandomSeed, IsSynthetic, GeneratorVersion, ValidationSummary)
             OUTPUT INSERTED.BatchID VALUES ('CSV', ?, ?, ?, ?, ?, NULL, 0, 'csv-import-1.0', ?)",
            [$userId, $times ? min($times) : $now, $times ? max($times) : $now, count(array_unique(array_column($accepted, 0))),
             count($accepted), json_encode($summary, JSON_UNESCAPED_UNICODE)]);
        foreach (array_chunk($accepted, 250) as $chunk) {
            $values = implode(',', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, 0, ?)'));
            $params = [];
            foreach ($chunk as [$sid, $t, $rain, $lv, $risk]) {
                array_push($params, $sid, $t, $rain, $lv, $risk, $id);
            }
            Database::exec("INSERT INTO dbo.Readings (StationID, ReadingTime, RainfallMM, WaterLevelM, RiskLevel, IsSynthetic, BatchID) VALUES $values", $params);
        }
        return $id;
    });
    Logger::log($rejected ? 'WARNING' : 'AUDIT', 'generator', sprintf('CSV import batch #%d: %d accepted, %d rejected', $batchId, count($accepted), $rejected),
        ['file' => $summary['filename']], $userId);
    return ['error' => null, 'batch_id' => $batchId, 'accepted' => count($accepted), 'rejected' => $rejected];
}

$admin = Auth::require('ADMIN');
$uid = (string) $admin['UserID'];
$stations = StationRepo::options();

if (is_post()) {
    Csrf::verify();
    $action = input('action');

    if ($action === 'full') {
        $days = max(30, min(1095, input_int('days', 730)));
        $seed = input_int('seed', 42);
        if (!isset($_POST['confirm'])) {
            flash('error', 'Tick the box to confirm that existing readings, predictions and alerts will be deleted.');
            redirect('admin/data.php');
        }
        $runs = [PythonRunner::run('generate_data.py', ['--days', (string) $days, '--seed', (string) $seed, '--replace', '--user-id', $uid])];
        if ($runs[0]['ok'] && isset($_POST['then_train'])) {
            $runs[] = PythonRunner::run('train_model.py', ['--activate', 'rf', '--user-id', $uid]);
            if (end($runs)['ok']) {
                $runs[] = PythonRunner::run('predict.py', ['--backfill-days', '30', '--user-id', $uid]);
                $runs[] = PythonRunner::run('predict.py', ['--user-id', $uid]);
            }
        }
        Logger::log('AUDIT', 'generator', "Full synthetic regeneration requested ($days days, seed $seed)");
        remember_run(Pipeline::combine($runs));
    } elseif ($action === 'append') {
        $hours = max(1, min(168, input_int('hours', 1)));
        $args = ['--append-hours', (string) $hours];
        $storm = input('storm');
        if ($storm !== '' && in_array($storm, array_column($stations, 'StationCode'), true)) {
            array_push($args, '--storm', $storm, '--storm-hours', (string) max(1, min($hours, input_int('storm_hours', 3))));
        }
        if (isset($_POST['then_predict'])) {
            remember_run(Pipeline::advance($args, (int) $uid));
        } else {
            remember_run(Pipeline::combine([PythonRunner::run('generate_data.py', array_merge($args, ['--user-id', $uid]))]));
        }
    } elseif ($action === 'catch_up') {
        remember_run(Pipeline::advance(['--catch-up'], (int) $uid));
    } elseif ($action === 'csv_import') {
        $result = import_readings_csv($_FILES['csv_file'] ?? null, (int) $uid, $stations);
        if ($result['error'] !== null) {
            flash('error', $result['error']);
        } else {
            flash($result['rejected'] ? 'warning' : 'success', sprintf(
                'CSV import finished (batch #%d): %s row(s) accepted, %s rejected. See the Ingestion Log below.',
                $result['batch_id'], fmt_num($result['accepted']), fmt_num($result['rejected'])));
            if ($result['accepted'] > 0 && isset($_POST['then_predict'])) {
                $runs = [PythonRunner::run('predict.py', ['--user-id', $uid])];
                $summary = [];
                if ($runs[0]['ok']) {
                    $summary = ['alerts' => AlertService::generate(), 'emails' => AlertService::dispatch()];
                }
                remember_run(Pipeline::combine($runs, $summary));
            }
        }
    }
    redirect('admin/data.php');
}

$stats = Database::one('SELECT COUNT_BIG(*) AS N, MIN(ReadingTime) AS First, MAX(ReadingTime) AS Last,
                               COUNT(DISTINCT StationID) AS Stations, SUM(CAST(IsSynthetic AS INT)) AS Synthetic FROM dbo.Readings');
$levels = Database::all('SELECT RiskLevel, COUNT_BIG(*) AS N FROM dbo.Readings GROUP BY RiskLevel ORDER BY RiskLevel');
$batches = Database::all('SELECT TOP (15) b.*, u.FullName FROM dbo.DataBatches AS b LEFT JOIN dbo.Users AS u ON u.UserID = b.CreatedBy ORDER BY b.BatchID DESC');
$total = max(1, (int) $stats['N']);

layout_start('Flood data', 'data');
?>
<div class="page-head"><div><h1>Flood data</h1>
    <p>Hourly rainfall and river levels for the Selangor stations. The simulated feed follows each station's JPS thresholds and the monsoon seasons
        (every simulated record is marked synthetic); if the feed is unavailable, upload readings as a CSV instead.</p></div></div>

<?= python_output(take_run()) ?>

<div class="figures">
    <div class="figure"><strong><?= fmt_num($stats['N']) ?></strong><span>hourly readings</span></div>
    <div class="figure"><strong><?= (int) $stats['Stations'] ?></strong><span>stations with data</span></div>
    <div class="figure"><strong><?= $stats['First'] ? fmt_num((strtotime((string) $stats['Last']) - strtotime((string) $stats['First'])) / 86400) : 0 ?></strong><span>days covered</span></div>
    <?php foreach ($levels as $l): ?>
        <div class="figure"><strong><?= pct((int) $l['N'] / $total, 1) ?></strong><span>of hours at <?= e(Risk::name($l['RiskLevel'])) ?></span></div>
    <?php endforeach; ?>
</div>

<div class="grid-2">
    <form method="post" class="panel" data-busy="Generating, this takes about a minute..." data-confirm="This deletes all readings, predictions, alerts and notifications, then generates a new dataset. Continue?">
        <?= Csrf::field() ?><input type="hidden" name="action" value="full">
        <h2>Generate full dataset</h2>
        <div class="field-row">
            <div class="field"><label for="days">Days</label><input id="days" name="days" type="number" min="30" max="1095" value="730"></div>
            <div class="field"><label for="seed">Random seed</label><input id="seed" name="seed" type="number" value="42"></div>
        </div>
        <p class="hint">730 days &times; <?= count($stations) ?> stations = <?= fmt_num(730 * 24 * count($stations)) ?> readings. The same seed gives the same data.</p>
        <div class="field"><label class="check"><input type="checkbox" name="then_train" value="1" checked>
            <span>Then train the models, activate Random Forest and run predictions</span></label></div>
        <div class="field"><label class="check"><input type="checkbox" name="confirm" value="1">
            <span>I understand that existing readings, predictions and alerts will be deleted</span></label></div>
        <button class="btn btn-danger" type="submit">Generate dataset</button>
    </form>

    <form method="post" class="panel" data-busy="Running...">
        <?= Csrf::field() ?><input type="hidden" name="action" value="append">
        <h2>Add hours</h2>
        <p class="muted small">Continues the series from the last reading, as if new telemetry had arrived.</p>
        <div class="field"><label for="hours">Hours to add</label><input id="hours" name="hours" type="number" min="1" max="168" value="3"></div>
        <div class="field"><label for="storm">Inject a storm at <span class="hint">Optional. Heavy rain at the start of the period, for testing alerts.</span></label>
            <select id="storm" name="storm"><option value="">No storm</option>
                <?php foreach ($stations as $s): ?><option value="<?= e($s['StationCode']) ?>"><?= e($s['StationName']) ?></option><?php endforeach; ?></select></div>
        <div class="field"><label for="storm_hours">Storm length (hours)</label><input id="storm_hours" name="storm_hours" type="number" min="1" max="12" value="3"></div>
        <div class="field"><label class="check"><input type="checkbox" name="then_predict" value="1" checked>
            <span>Then predict, raise alerts and send Telegram Bot alerts</span></label></div>
        <button class="btn" type="submit">Add hours</button>
    </form>

    <form method="post" class="panel" data-busy="Catching up...">
        <?= Csrf::field() ?><input type="hidden" name="action" value="catch_up">
        <h2>Catch up to now</h2>
        <p class="muted small">Adds every missing hour between the last reading and the current time (up to 7 days),
            then predicts and raises alerts. The scheduled task does this every hour.</p>
        <button class="btn btn-secondary" type="submit">Catch up</button>
    </form>

    <form method="post" enctype="multipart/form-data" class="panel" data-busy="Validating and importing...">
        <?= Csrf::field() ?><input type="hidden" name="action" value="csv_import">
        <h2>Manual CSV Import Fallback</h2>
        <p class="muted small">Use this when the simulated feed or a sensor link is down. Upload a CSV with this header row:</p>
        <p><code>StationCode,ReadingTime,RainfallMM,WaterLevelM</code></p>
        <div class="field"><label for="csv_file">CSV file <span class="hint">Hourly readings, e.g. <code>SGR-TSM,2026-11-19 05:00,12.5,4.62</code>. Up to 5 MB / 20,000 rows.</span></label>
            <input id="csv_file" name="csv_file" type="file" accept=".csv,text/csv" required></div>
        <div class="field"><label class="check"><input type="checkbox" name="then_predict" value="1" checked>
            <span>Then predict, raise alerts and send Telegram Bot alerts</span></label></div>
        <p class="hint">Every row is checked: known station, hourly time, rainfall 0-300 mm, level in range, and no duplicate of an existing reading.
            Accepted rows load as real (non-synthetic) data; rejected rows are listed in the Ingestion Log below.</p>
        <button class="btn" type="submit">Validate and import</button>
    </form>
</div>

<section class="panel table-wrap" style="margin-top:20px">
    <h2>Data batches / Ingestion log</h2>
    <?php if ($batches): ?>
    <table class="data">
        <thead><tr><th>Batch</th><th>Type</th><th>Created</th><th>Period</th><th class="num">Accepted</th><th class="num">Rejected</th><th>Validation</th></tr></thead>
        <tbody>
        <?php foreach ($batches as $b): $v = json_decode((string) $b['ValidationSummary'], true) ?: []; ?>
            <tr>
                <td>#<?= (int) $b['BatchID'] ?></td>
                <td><?= $b['BatchType'] === 'CSV' ? '<span class="badge badge-alert">CSV import</span>' : e(ucfirst(strtolower($b['BatchType']))) ?>
                    <?= (int) $b['IsSynthetic'] ? '' : '<br><span class="muted small">real data</span>' ?></td>
                <td class="nowrap"><?= e(fmt_dt($b['CreatedAt'], 'd M Y H:i')) ?><br><span class="muted small"><?= e($b['FullName'] ?? 'Scheduled task') ?></span></td>
                <td class="nowrap small"><?= e(fmt_dt($b['PeriodStart'], 'd M Y H:i')) ?><br><?= e(fmt_dt($b['PeriodEnd'], 'd M Y H:i')) ?></td>
                <td class="num"><?= fmt_num($b['RecordCount']) ?></td>
                <td class="num"><?= $b['BatchType'] === 'CSV' ? ((int) ($v['rejected'] ?? 0) ? '<strong>' . fmt_num($v['rejected']) . '</strong>' : '0') : '<span class="muted">n/a</span>' ?></td>
                <td><?php if ($v): ?><details><summary class="small"><?= $b['BatchType'] === 'CSV' ? e(($v['filename'] ?? 'Details')) : 'Show' ?></summary>
                    <?php if ($b['BatchType'] === 'CSV' && !empty($v['rejected_by_reason'])): ?>
                        <ul class="small"><?php foreach ($v['rejected_by_reason'] as $reason => $cnt): ?><li><?= (int) $cnt ?> &times; <?= e($reason) ?></li><?php endforeach; ?></ul>
                    <?php endif; ?>
                    <pre><?= e(json_encode($v, JSON_PRETTY_PRINT)) ?></pre></details><?php endif; ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php else: ?><p class="muted">No batches yet.</p><?php endif; ?>
</section>

<section class="panel">
    <h2>How the data is made</h2>
    <p>Rainfall comes from an hourly wet/dry chain per climate region (east coast, west coast, south), with the Northeast monsoon
        peak in November to January, afternoon storms on the west coast and multi-day monsoon surges. Rain then passes through a soil
        moisture store and three linear reservoirs, so the river peaks hours after the rain. Each station's level curve is calibrated
        so it spends a realistic share of hours at Alert, Warning and Danger against its own thresholds. Sensor faults (spikes, gaps,
        impossible rainfall) are injected and then repaired by the validation step, and the counts are stored with each batch.</p>
</section>
<?php layout_end();
