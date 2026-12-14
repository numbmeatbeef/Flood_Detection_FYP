<?php
/** Station board: every monitored Selangor station with its staff gauge, open to everyone. */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

$statuses = StationRepo::statuses();
$summary = StationRepo::summarise($statuses);
$high = array_filter($statuses, static fn($s) => $s['PredictionIsFresh'] && (int) $s['PredictedLevel'] >= 2);

// stations per level expected in 6 hours (the current level when no fresh prediction exists)
$byLevel = [0, 0, 0, 0];
$target = null;
foreach ($statuses as $s) {
    $fresh = !empty($s['PredictionIsFresh']);
    $lvl = $fresh ? $s['PredictedLevel'] : $s['CurrentLevel'];
    if ($lvl !== null) {
        $byLevel[(int) $lvl]++;
    }
    if ($fresh && $s['TargetTime'] !== null && ($target === null || $s['TargetTime'] > $target)) {
        $target = $s['TargetTime'];
    }
}

layout_start('Station board', 'board', ['map']);
?>
<section class="hero">
    <div class="hero-text">
        <p><span class="eyebrow eyebrow-dark">Selangor &middot; 6-hour flood outlook</span></p>
        <h1>Know before <span>the river rises.</span></h1>
        <?php if ($summary['stations'] === 0): ?>
            <p class="hero-status">No stations are being monitored yet.</p>
        <?php elseif ($summary['predicted_high'] === 0): ?>
            <p class="hero-status"><span class="dot dot-normal"></span>No station is expected to reach Warning or Danger in the next 6 hours.</p>
        <?php else: ?>
            <p class="hero-status"><span class="dot dot-danger"></span><b><?= $summary['predicted_high'] ?> of <?= $summary['stations'] ?> stations</b> <?= $summary['predicted_high'] === 1 ? 'is' : 'are' ?> expected to reach Warning or Danger in the next 6 hours.</p>
        <?php endif; ?>
        <p class="hero-sub">FloodSense predicts each JPS river station's water-level status six hours ahead and warns residents and authorities by Telegram before the water rises.</p>
        <div class="actions">
            <?php if (!Auth::user()): ?>
                <a class="btn btn-light" href="<?= e(url('register.php')) ?>">Get Telegram alerts for your area &rarr;</a>
                <a class="btn btn-ghost" href="<?= e(url('login.php')) ?>">Sign in</a>
            <?php else: ?>
                <a class="btn btn-light" href="<?= e(url(Auth::homePath())) ?>">Go to my dashboard &rarr;</a>
            <?php endif; ?>
        </div>
    </div>
    <svg class="hero-waves" viewBox="0 0 600 140" preserveAspectRatio="none" aria-hidden="true">
        <path d="M0 70 C100 40 200 100 300 70 S500 40 600 70 V140 H0Z" fill="#1F6FD1" opacity=".35"/>
        <path d="M0 95 C120 70 220 120 330 95 S520 70 600 95 V140 H0Z" fill="#5AA6F0" opacity=".3"/>
    </svg>
</section>

<?php if ($summary['stations'] > 0): ?>
<div class="figures level-figures" aria-label="Stations by level expected in 6 hours">
    <?php foreach (Risk::NAMES as $lvl => $name): ?>
        <div class="figure level-<?= e(Risk::css($lvl)) ?><?= $byLevel[$lvl] && $lvl >= 1 ? ' is-lit' : '' ?>">
            <strong><?= $byLevel[$lvl] ?></strong>
            <span><?= $byLevel[$lvl] === 1 ? 'station' : 'stations' ?> at <b><?= e($name) ?></b> in 6 hours</span>
        </div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php if ($high): ?>
    <div class="flash flash-warning" role="alert">
        Expected to reach Warning or Danger:
        <?php foreach (array_values($high) as $i => $s): ?>
            <?= $i ? ', ' : '' ?><a href="<?= e(url('station.php?id=' . (int) $s['StationID'])) ?>"><?= e($s['StationName']) ?></a> (<?= e(Risk::name($s['PredictedLevel'])) ?>)
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<div class="board-head">
    <div>
        <h2>All stations</h2>
        <p class="muted small">Latest reading <?= e(fmt_dt($summary['latest'])) ?><?= $target ? ', predictions for ' . e(fmt_dt($target, 'H:i')) : '' ?>. Most at risk first.</p>
    </div>
    <p class="gauge-legend">
        <span class="lg-water">River water</span>
        <span class="lg-level">Current level</span>
        <span class="lg-pred">Level expected in 6 hours</span>
    </p>
</div>

<?php if ($statuses): ?>
    <section class="station-board" aria-label="Stations">
        <?php foreach ($statuses as $s): ?>
            <?= station_card($s, $summary['latest'], $target) ?>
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
