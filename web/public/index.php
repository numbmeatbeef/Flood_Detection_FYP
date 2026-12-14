<?php
/** Station board: every monitored Selangor station with its staff gauge, open to everyone. */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

$statuses = StationRepo::statuses();
$summary = StationRepo::summarise($statuses);
$high = array_filter($statuses, static fn($s) => $s['PredictionIsFresh'] && (int) $s['PredictedLevel'] >= 2);

layout_start('Station board', 'board', ['map']);
?>
<div class="page-head">
    <div>
        <?php if ($summary['stations'] === 0): ?>
            <p class="lede">No stations are being monitored yet.</p>
        <?php elseif ($summary['predicted_high'] === 0): ?>
            <p class="lede">No station is expected to reach Warning or Danger in the next 6 hours.</p>
        <?php else: ?>
            <p class="lede"><b><?= $summary['predicted_high'] ?> of <?= $summary['stations'] ?> stations</b> <?= $summary['predicted_high'] === 1 ? 'is' : 'are' ?> expected to reach Warning or Danger in the next 6 hours.</p>
        <?php endif; ?>
        <p>Selangor river stations, latest reading <?= e(fmt_dt($summary['latest'])) ?>. Stations most at risk are listed first.</p>
    </div>
    <?php if (!Auth::user()): ?>
        <div class="actions"><a class="btn" href="<?= e(url('register.php')) ?>">Get Telegram alerts for your area</a></div>
    <?php endif; ?>
</div>

<?php if ($high): ?>
    <div class="flash flash-warning" role="alert">
        Expected to reach Warning or Danger:
        <?php foreach (array_values($high) as $i => $s): ?>
            <?= $i ? ', ' : '' ?><a href="<?= e(url('station.php?id=' . (int) $s['StationID'])) ?>"><?= e($s['StationName']) ?></a> (<?= e(Risk::name($s['PredictedLevel'])) ?>)
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<p class="gauge-legend">
    <span class="lg-water">River water</span>
    <span class="lg-level">Current level</span>
    <span class="lg-pred">Level expected in 6 hours</span>
</p>

<?php if ($statuses): ?>
    <section class="station-board" aria-label="Stations">
        <?php foreach ($statuses as $s): ?>
            <?= station_card($s) ?>
        <?php endforeach; ?>
    </section>
    <section class="panel" style="margin-top:20px">
        <div class="panel-head"><h2>Where the stations are (Selangor)</h2><span class="muted small">Colour shows the level expected in 6 hours</span></div>
        <div class="map" data-map="map-data"></div>
        <?= json_script('map-data', map_points($statuses)) ?>
    </section>
<?php else: ?>
    <div class="empty"><p>Stations appear here once an administrator adds them and loads data.</p></div>
<?php endif; ?>
<?php layout_end();
