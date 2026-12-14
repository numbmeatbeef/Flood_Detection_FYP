<?php
/** Public user chooses which stations to follow. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

$user = Auth::require('PUBLIC');
$uid = (int) $user['UserID'];
$stations = StationRepo::options();

if (is_post()) {
    Csrf::verify();
    $picked = array_intersect(array_map('intval', (array) ($_POST['stations'] ?? [])), array_column($stations, 'StationID'));
    Database::transaction(static function () use ($uid, $picked): void {
        Database::exec('DELETE FROM dbo.Subscriptions WHERE UserID = ?', [$uid]);
        foreach ($picked as $sid) {
            Database::exec('INSERT INTO dbo.Subscriptions (UserID, StationID) VALUES (?, ?)', [$uid, (int) $sid]);
        }
    });
    flash('success', count($picked) ? 'You now follow ' . count($picked) . ' station(s).' : 'You are not following any stations.');
    redirect('user/home.php');
}

$current = array_map('intval', array_column(
    Database::all('SELECT StationID FROM dbo.Subscriptions WHERE UserID = ?', [$uid]), 'StationID'));
$byState = [];
foreach ($stations as $s) {
    $byState[$s['State']][] = $s;
}

layout_start('Choose stations', 'subscriptions');
?>
<div class="page-head"><div><h1>Choose stations</h1>
    <p>You get a Telegram Bot alert (if you linked your Chat ID in Account) and a notification when a station you follow is expected to reach Warning or Danger within 6 hours.</p></div></div>
<form method="post" class="panel">
    <?= Csrf::field() ?>
    <?php foreach ($byState as $state => $list): ?>
        <fieldset>
            <legend><?= e($state) ?></legend>
            <div class="station-picks">
                <?php foreach ($list as $s): ?>
                    <label class="check"><input type="checkbox" name="stations[]" value="<?= (int) $s['StationID'] ?>"<?= checked(in_array((int) $s['StationID'], $current, true)) ?>>
                        <span><?= e($s['StationName']) ?><span class="hint"><?= e($s['RiverName']) ?>, <?= e($s['District']) ?></span></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
    <?php endforeach; ?>
    <?php if (!$stations): ?><p class="muted">No stations are available yet.</p><?php endif; ?>
    <button class="btn" type="submit">Save my stations</button>
</form>
<?php layout_end();
