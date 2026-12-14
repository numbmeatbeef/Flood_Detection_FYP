<?php
/** System and audit log. */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

Auth::require('ADMIN');

$level = input('level');
$source = input('source');
$q = input('q');
$where = ['1 = 1'];
$params = [];
if (in_array($level, ['INFO', 'WARNING', 'ERROR', 'AUDIT'], true)) { $where[] = 'l.LogLevel = ?'; $params[] = $level; }
if ($source !== '') { $where[] = 'l.Source = ?'; $params[] = $source; }
if ($q !== '') { $where[] = 'l.Message LIKE ?'; $params[] = '%' . $q . '%'; }
$whereSql = implode(' AND ', $where);

$sources = array_column(Database::all('SELECT DISTINCT Source FROM dbo.SystemLogs ORDER BY Source'), 'Source');
$total = (int) Database::value("SELECT COUNT(*) FROM dbo.SystemLogs AS l WHERE $whereSql", $params);
[$page, $offset, $pages] = paginate($total, 50);
$rows = Database::all("
    SELECT l.LogID, l.LoggedAt, l.LogLevel, l.Source, l.Message, l.Details, l.IpAddress, u.Email
    FROM dbo.SystemLogs AS l LEFT JOIN dbo.Users AS u ON u.UserID = l.UserID
    WHERE $whereSql ORDER BY l.LogID DESC
    OFFSET $offset ROWS FETCH NEXT 50 ROWS ONLY", $params);
$badge = ['INFO' => 'none', 'AUDIT' => 'normal', 'WARNING' => 'warning', 'ERROR' => 'danger'];

layout_start('System log', 'logs');
?>
<div class="page-head"><div><h1>System log</h1><p>Sign-ins, admin changes, data generation, training, predictions, alerts and errors.</p></div></div>
<form class="filters panel" method="get">
    <div class="field"><label for="level">Level</label><select id="level" name="level"><option value="">All</option>
        <?php foreach (array_keys($badge) as $lv): ?><option value="<?= $lv ?>"<?= selected($lv, $level) ?>><?= ucfirst(strtolower($lv)) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="source">Source</label><select id="source" name="source"><option value="">All</option>
        <?php foreach ($sources as $s): ?><option value="<?= e($s) ?>"<?= selected($s, $source) ?>><?= e($s) ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="q">Message contains</label><input id="q" name="q" type="text" value="<?= e($q) ?>"></div>
    <button class="btn" type="submit">Filter</button>
</form>
<section class="panel table-wrap">
    <?php if ($rows): ?>
    <table class="data">
        <thead><tr><th>Time</th><th>Level</th><th>Source</th><th>Message</th><th>User</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $l): ?>
            <tr>
                <td class="nowrap small"><?= e(fmt_dt($l['LoggedAt'], 'd M Y H:i:s')) ?></td>
                <td><span class="badge badge-<?= $badge[$l['LogLevel']] ?? 'none' ?>"><?= e(ucfirst(strtolower($l['LogLevel']))) ?></span></td>
                <td class="small"><?= e($l['Source']) ?></td>
                <td><?= e($l['Message']) ?>
                    <?php if ($l['Details']): ?><details><summary class="small">Details</summary><pre><?= e(($d = json_decode((string) $l['Details'], true)) !== null ? json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : $l['Details']) ?></pre></details><?php endif; ?></td>
                <td class="small"><?= e($l['Email'] ?? 'System') ?><?= $l['IpAddress'] ? '<br><span class="muted">' . e($l['IpAddress']) . '</span>' : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= pager($page, $pages) ?>
    <?php else: ?><p class="muted">No log entries match.</p><?php endif; ?>
</section>
<?php layout_end();
