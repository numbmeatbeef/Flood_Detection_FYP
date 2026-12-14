<?php
/** Administrator overview: system state, latest data and model, recent log entries, quick actions. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

$admin = Auth::require('ADMIN');

if (is_post()) {
    Csrf::verify();
    $action = input('action');
    if ($action === 'next_hour') {
        remember_run(Pipeline::advance(['--append-hours', '1'], (int) $admin['UserID']));
    } elseif ($action === 'catch_up') {
        remember_run(Pipeline::advance(['--catch-up'], (int) $admin['UserID']));
    }
    redirect('admin/index.php');
}

$counts = Database::one("
    SELECT (SELECT COUNT_BIG(*) FROM dbo.Readings) AS Readings,
           (SELECT MIN(ReadingTime) FROM dbo.Readings) AS FirstReading,
           (SELECT MAX(ReadingTime) FROM dbo.Readings) AS LastReading,
           (SELECT COUNT(*) FROM dbo.Stations WHERE IsActive = 1) AS Stations,
           (SELECT COUNT(*) FROM dbo.Users WHERE IsActive = 1) AS Users,
           (SELECT COUNT(*) FROM dbo.Users WHERE Role = 'PUBLIC' AND IsActive = 1) AS PublicUsers,
           (SELECT COUNT(*) FROM dbo.Users WHERE Role = 'AUTHORITY' AND IsActive = 1) AS AuthorityUsers,
           (SELECT COUNT_BIG(*) FROM dbo.Predictions) AS Predictions,
           (SELECT COUNT(*) FROM dbo.Alerts) AS Alerts,
           (SELECT COUNT(*) FROM dbo.Notifications WHERE EmailStatus = 'PENDING') AS PendingEmails,
           (SELECT COUNT(*) FROM dbo.Notifications WHERE EmailStatus = 'FAILED') AS FailedEmails");
$active = Database::one('SELECT TOP (1) Algorithm, SessionTag, TrainedAt, Accuracy, F1Macro, HighRiskRecall FROM dbo.ModelRuns WHERE IsActive = 1');
$batch = Database::one('SELECT TOP (1) b.*, u.FullName FROM dbo.DataBatches AS b LEFT JOIN dbo.Users AS u ON u.UserID = b.CreatedBy ORDER BY b.BatchID DESC');
$logs = Database::all("SELECT TOP (8) LoggedAt, LogLevel, Source, Message FROM dbo.SystemLogs ORDER BY LogID DESC");
$statuses = StationRepo::statuses();
$summary = StationRepo::summarise($statuses);

$steps = [
    ['Generate the synthetic dataset', (int) $counts['Readings'] > 0, 'admin/data.php'],
    ['Train and activate a model', $active !== null, 'admin/model.php'],
    ['Run predictions', (int) $counts['Predictions'] > 0, 'admin/model.php'],
];
$setupDone = !in_array(false, array_column($steps, 1), true);

layout_start('Admin overview', 'admin');
?>
<div class="page-head">
    <div><h1>Admin overview</h1><p>Data runs from <?= e(fmt_dt($counts['FirstReading'], 'd M Y')) ?> to <?= e(fmt_dt($counts['LastReading'])) ?>.</p></div>
    <div class="actions">
        <form method="post" data-busy="Simulating the next hour..."><?= Csrf::field() ?><input type="hidden" name="action" value="next_hour">
            <button class="btn" type="submit"<?= $setupDone ? '' : ' disabled' ?>>Simulate next hour</button></form>
        <form method="post" data-busy="Catching up..."><?= Csrf::field() ?><input type="hidden" name="action" value="catch_up">
            <button class="btn btn-secondary" type="submit"<?= $setupDone ? '' : ' disabled' ?>>Catch up to now</button></form>
    </div>
</div>

<?= python_output(take_run()) ?>

<?php if (!$setupDone): ?>
    <section class="panel">
        <h2>Finish setting up</h2>
        <ol>
            <?php foreach ($steps as [$label, $done, $href]): ?>
                <li><?= $done ? '<s>' . e($label) . '</s> <span class="badge badge-normal">Done</span>' : '<a href="' . e(url($href)) . '">' . e($label) . '</a>' ?></li>
            <?php endforeach; ?>
        </ol>
        <p class="muted small">Or run the three Python commands in the README from the command line.</p>
    </section>
<?php endif; ?>

<div class="figures">
    <div class="figure"><strong><?= fmt_num($counts['Readings']) ?></strong><span>synthetic hourly readings</span></div>
    <div class="figure"><strong><?= (int) $counts['Stations'] ?></strong><span>active stations</span></div>
    <div class="figure <?= $summary['predicted_high'] ? 'is-danger' : '' ?>"><strong><?= $summary['predicted_high'] ?></strong><span>stations expected at Warning or Danger</span></div>
    <div class="figure"><strong><?= fmt_num($counts['Alerts']) ?></strong><span>alerts raised</span></div>
    <div class="figure <?= (int) $counts['FailedEmails'] ? 'is-danger' : '' ?>"><strong><?= (int) $counts['PendingEmails'] ?> / <?= (int) $counts['FailedEmails'] ?></strong><span>Telegram alerts pending / failed</span></div>
</div>

<div class="grid-3">
    <section class="panel">
        <h2>Model</h2>
        <?php if ($active): ?>
            <p><strong><?= e($active['Algorithm']) ?></strong> is active, trained <?= e(fmt_dt($active['TrainedAt'])) ?>.</p>
            <dl class="readout">
                <div><dt>Accuracy</dt><dd><?= pct($active['Accuracy'], 1) ?></dd></div>
                <div><dt>Macro F1</dt><dd><?= fmt_num($active['F1Macro'], 3) ?></dd></div>
                <div><dt>Warning+ recall</dt><dd><?= pct($active['HighRiskRecall'], 1) ?></dd></div>
            </dl>
        <?php else: ?><p class="muted">No model trained yet.</p><?php endif; ?>
        <a href="<?= e(url('admin/model.php')) ?>">Models</a>
    </section>
    <section class="panel">
        <h2>Latest data batch</h2>
        <?php if ($batch): ?>
            <dl class="readout">
                <div><dt>Type</dt><dd><?= e(ucfirst(strtolower((string) $batch['BatchType']))) ?></dd></div>
                <div><dt>Created</dt><dd><?= e(fmt_dt($batch['CreatedAt'])) ?><?= $batch['FullName'] ? ' by ' . e($batch['FullName']) : '' ?></dd></div>
                <div><dt>Records</dt><dd><?= fmt_num($batch['RecordCount']) ?></dd></div>
                <div><dt>Covers</dt><dd><?= e(fmt_dt($batch['PeriodStart'], 'd M Y H:i')) ?> to <?= e(fmt_dt($batch['PeriodEnd'], 'd M Y H:i')) ?></dd></div>
            </dl>
        <?php else: ?><p class="muted">No data generated yet.</p><?php endif; ?>
        <a href="<?= e(url('admin/data.php')) ?>">Synthetic data</a>
    </section>
    <section class="panel">
        <h2>Users</h2>
        <dl class="readout">
            <div><dt>Active</dt><dd><?= (int) $counts['Users'] ?></dd></div>
            <div><dt>Public</dt><dd><?= (int) $counts['PublicUsers'] ?></dd></div>
            <div><dt>Authority</dt><dd><?= (int) $counts['AuthorityUsers'] ?></dd></div>
        </dl>
        <a href="<?= e(url('admin/users.php')) ?>">Users</a>
    </section>
</div>

<section class="panel" style="margin-top:20px">
    <div class="panel-head"><h2>Recent activity</h2><a href="<?= e(url('admin/logs.php')) ?>">System log</a></div>
    <table class="data"><tbody>
    <?php foreach ($logs as $l): ?>
        <tr><td class="nowrap small"><?= e(fmt_dt($l['LoggedAt'], 'd M H:i:s')) ?></td>
            <td><span class="badge badge-<?= $l['LogLevel'] === 'ERROR' ? 'danger' : ($l['LogLevel'] === 'WARNING' ? 'warning' : 'none') ?>"><?= e($l['LogLevel']) ?></span></td>
            <td class="small muted"><?= e($l['Source']) ?></td><td><?= e($l['Message']) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
</section>
<?php layout_end();
