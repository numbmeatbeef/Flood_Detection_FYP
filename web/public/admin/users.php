<?php
/**
 * JPS Admin - user management. Approve Authority registrations, deactivate, reset passwords, delete.
 * ADMIN accounts are pre-seeded in SQL Server (database/04_seed.sql); this page cannot create or promote them.
 */
declare(strict_types=1);
require dirname(__DIR__, 2) . '/bootstrap.php';

$admin = Auth::require('ADMIN');
$selfId = (int) $admin['UserID'];

if (is_post()) {
    Csrf::verify();
    $action = input('action');
    $id = input_int('id');
    $target = Database::one('SELECT UserID, Email, Role, IsActive FROM dbo.Users WHERE UserID = ?', [$id]);

    if ($target === null) {
        flash('error', 'That account no longer exists.');
    } elseif (in_array($action, ['toggle', 'delete'], true) && ($id === $selfId || $target['Role'] === 'ADMIN')) {
        flash('error', 'JPS administrator accounts are managed in SQL Server and cannot be deactivated or deleted here.');
    } else {
        switch ($action) {
            case 'approve':
                // only a pending Authority registration can be approved here
                $n = Database::exec("UPDATE dbo.Users SET IsActive = 1, ApprovedAt = SYSDATETIME() WHERE UserID = ? AND Role = 'AUTHORITY' AND IsActive = 0 AND ApprovedAt IS NULL", [$id]);
                if ($n) {
                    Logger::log('AUDIT', 'web', "Approved Authority account {$target['Email']}");
                    flash('success', "Approved {$target['Email']}. They can sign in now and will receive priority Telegram alerts.");
                } else {
                    flash('error', 'That account is not waiting for approval.');
                }
                break;
            case 'reject':
                $n = Database::exec("DELETE FROM dbo.Users WHERE UserID = ? AND Role = 'AUTHORITY' AND IsActive = 0 AND ApprovedAt IS NULL", [$id]);
                if ($n) {
                    Logger::log('AUDIT', 'web', "Rejected Authority registration {$target['Email']}");
                    flash('success', "Rejected and removed the request from {$target['Email']}.");
                }
                break;
            case 'toggle':
                Database::exec('UPDATE dbo.Users SET IsActive = 1 - IsActive, ApprovedAt = COALESCE(ApprovedAt, SYSDATETIME()) WHERE UserID = ?', [$id]);
                Logger::log('AUDIT', 'web', "Toggled active state of user $id");
                flash('success', 'Account updated.');
                break;
            case 'reset':
                $temp = 'Flood-' . bin2hex(random_bytes(3)) . random_int(10, 99);
                Database::exec('UPDATE dbo.Users SET PasswordHash = ? WHERE UserID = ?', [password_hash($temp, PASSWORD_DEFAULT), $id]);
                Logger::log('AUDIT', 'web', "Reset password of user $id");
                flash('info', "Temporary password for {$target['Email']}: $temp (shown once).");
                break;
            case 'delete':
                Database::exec('DELETE FROM dbo.Users WHERE UserID = ?', [$id]);
                Logger::log('AUDIT', 'web', "Deleted user $id");
                flash('success', 'User deleted.');
                break;
        }
    }
    redirect('admin/users.php' . query_with([]));
}

$pending = Database::all("
    SELECT UserID, FullName, Email, Organization, Phone, TelegramChatID, CreatedAt
    FROM dbo.Users WHERE Role = 'AUTHORITY' AND IsActive = 0 AND ApprovedAt IS NULL ORDER BY CreatedAt");

$q = input('q');
$roleFilter = input('role');
$where = ["NOT (Role = 'AUTHORITY' AND IsActive = 0 AND ApprovedAt IS NULL)"];   // pending requests have their own panel above
$params = [];
if ($q !== '') {
    $where[] = '(FullName LIKE ? OR Email LIKE ?)';
    $params[] = '%' . $q . '%';
    $params[] = '%' . $q . '%';
}
if (isset(Auth::ROLES[$roleFilter])) {
    $where[] = 'Role = ?';
    $params[] = $roleFilter;
}
$whereSql = implode(' AND ', $where);
$total = (int) Database::value("SELECT COUNT(*) FROM dbo.Users WHERE $whereSql", $params);
[$page, $offset, $pages] = paginate($total, 25);
$users = Database::all("
    SELECT u.UserID, u.FullName, u.Email, u.Role, u.Organization, u.TelegramChatID, u.IsActive, u.EmailAlerts, u.CreatedAt, u.LastLoginAt,
           (SELECT COUNT(*) FROM dbo.Subscriptions AS s WHERE s.UserID = u.UserID) AS Subs
    FROM dbo.Users AS u WHERE $whereSql
    ORDER BY u.Role, u.FullName
    OFFSET $offset ROWS FETCH NEXT 25 ROWS ONLY", $params);

layout_start('Users', 'users');
?>
<div class="page-head"><div><h1>Users</h1>
    <p><?= fmt_num($total + count($pending)) ?> accounts. Residents register themselves; BOMBA and local council officers register as Authority and wait here for JPS approval.</p></div></div>

<section class="panel" style="border-left:5px solid var(--alert)">
    <div class="panel-head"><h2>Authority accounts awaiting approval</h2>
        <span class="badge <?= $pending ? 'badge-alert' : 'badge-none' ?>"><?= count($pending) ?> pending</span></div>
    <?php if ($pending): ?>
    <div class="table-wrap"><table class="data">
        <thead><tr><th>Applicant</th><th>Organisation</th><th>Telegram</th><th>Requested</th><th>Status</th><th>Decision</th></tr></thead>
        <tbody>
        <?php foreach ($pending as $u): ?>
            <tr style="background:var(--alert-bg)">
                <td><strong><?= e($u['FullName']) ?></strong><br><span class="muted small"><?= e($u['Email']) ?></span></td>
                <td><?= e($u['Organization'] ?: '—') ?></td>
                <td class="small"><?= $u['TelegramChatID'] ? e($u['TelegramChatID']) : '<span class="muted">Not linked</span>' ?></td>
                <td class="nowrap small"><?= e(fmt_dt($u['CreatedAt'], 'd M Y H:i')) ?></td>
                <td><span class="badge badge-alert">Pending JPS Approval</span></td>
                <td><div class="actions">
                    <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="approve"><input type="hidden" name="id" value="<?= (int) $u['UserID'] ?>">
                        <button class="btn btn-small" type="submit">Approve Authority</button></form>
                    <form method="post" data-confirm="Reject and remove the request from <?= e($u['Email']) ?>?"><?= Csrf::field() ?><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= (int) $u['UserID'] ?>">
                        <button class="btn btn-small btn-quiet" type="submit">Reject</button></form>
                </div></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php else: ?><p class="muted">No Authority registrations are waiting for approval.</p><?php endif; ?>
</section>

<form class="filters panel" method="get">
    <div class="field"><label for="q">Search</label><input id="q" name="q" type="text" value="<?= e($q) ?>" placeholder="Name or email"></div>
    <div class="field"><label for="rolef">Role</label><select id="rolef" name="role"><option value="">All roles</option>
        <?php foreach (Auth::ROLES as $k => $label): ?><option value="<?= $k ?>"<?= selected($k, $roleFilter) ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <button class="btn" type="submit">Search</button>
</form>

<section class="panel table-wrap">
    <?php if ($users): ?>
    <table class="data">
        <thead><tr><th>Name</th><th>Role</th><th>Status</th><th class="num">Stations followed</th><th>Last sign-in</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($users as $u): $self = (int) $u['UserID'] === $selfId; $isAdmin = $u['Role'] === 'ADMIN'; ?>
            <tr>
                <td><?= e($u['FullName']) ?><?= $self ? ' <span class="badge badge-none">You</span>' : '' ?><br>
                    <span class="muted small"><?= e($u['Email']) ?><?= $u['Organization'] ? ', ' . e($u['Organization']) : '' ?></span></td>
                <td><?= e(Auth::ROLES[$u['Role']]) ?><?= $isAdmin ? '<br><span class="muted small">Pre-seeded in SQL Server</span>' : '' ?></td>
                <td><?= (int) $u['IsActive'] ? '<span class="badge badge-normal">Active</span>' : '<span class="badge badge-none">Deactivated</span>' ?>
                    <?php if ($u['TelegramChatID']): ?><br><span class="muted small">Telegram <?= (int) $u['EmailAlerts'] ? 'on' : 'off' ?></span>
                    <?php else: ?><br><span class="muted small">No Telegram ID</span><?php endif; ?></td>
                <td class="num"><?= $u['Role'] === 'PUBLIC' ? (int) $u['Subs'] : '<span class="muted small">All (priority)</span>' ?></td>
                <td class="nowrap small"><?= e(fmt_dt($u['LastLoginAt'])) ?></td>
                <td>
                    <?php if (!$self): ?>
                    <div class="actions">
                        <?php if (!$isAdmin): ?>
                        <form method="post"><?= Csrf::field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int) $u['UserID'] ?>">
                            <button class="btn btn-small btn-quiet" type="submit"><?= (int) $u['IsActive'] ? 'Deactivate' : 'Activate' ?></button></form>
                        <?php endif; ?>
                        <form method="post" data-confirm="Reset the password for <?= e($u['Email']) ?>?"><?= Csrf::field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int) $u['UserID'] ?>">
                            <button class="btn btn-small btn-quiet" type="submit">Reset password</button></form>
                        <?php if (!$isAdmin): ?>
                        <form method="post" data-confirm="Delete <?= e($u['Email']) ?> and their notifications? This cannot be undone."><?= Csrf::field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int) $u['UserID'] ?>">
                            <button class="btn btn-small btn-danger" type="submit">Delete</button></form>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?= pager($page, $pages) ?>
    <?php else: ?><p class="muted">No users match.</p><?php endif; ?>
</section>
<p class="note">JPS administrator accounts are created in SQL Server (see <code>database/04_seed.sql</code>), not in the portal.</p>
<?php layout_end();
