<?php
/** Every signed-in user: profile, alert preference, password. */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

$user = Auth::require();
$uid = (int) $user['UserID'];

if (is_post()) {
    Csrf::verify();
    if (input('action') === 'profile') {
        $name = input('name');
        $phone = input('phone');
        $telegram = input('telegram');
        if ($name === '' || mb_strlen($name) > 100) {
            flash('error', 'Enter your name (up to 100 characters).');
        } elseif ($telegram !== '' && !TelegramService::validChatId($telegram)) {
            flash('error', 'The Telegram Chat ID should be a number (for example 100200302).');
        } elseif (isset($_POST['email_alerts']) && $telegram === '') {
            flash('error', 'Enter your Telegram Chat ID to receive Telegram Bot alerts, or untick the alert option.');
        } elseif ($phone !== '' && !preg_match('/^[0-9+\-\s]{7,20}$/', $phone)) {
            flash('error', 'Enter the phone number using digits, spaces, + or - only.');
        } else {
            Database::exec('UPDATE dbo.Users SET FullName = ?, Phone = ?, TelegramChatID = ?, EmailAlerts = ? WHERE UserID = ?',
                [$name, $phone ?: null, $telegram ?: null, isset($_POST['email_alerts']) ? 1 : 0, $uid]);
            flash('success', 'Profile saved.');
        }
    } elseif (input('action') === 'password') {
        $hash = (string) Database::value('SELECT PasswordHash FROM dbo.Users WHERE UserID = ?', [$uid]);
        $new = (string) ($_POST['new_password'] ?? '');
        if (!password_verify((string) ($_POST['current_password'] ?? ''), $hash)) {
            flash('error', 'Your current password is incorrect.');
        } elseif ($problem = Auth::passwordProblem($new)) {
            flash('error', 'New password: ' . $problem);
        } elseif ($new !== ($_POST['new_password_confirm'] ?? '')) {
            flash('error', 'The two new passwords do not match.');
        } else {
            Database::exec('UPDATE dbo.Users SET PasswordHash = ? WHERE UserID = ?', [password_hash($new, PASSWORD_DEFAULT), $uid]);
            Logger::log('AUDIT', 'auth', 'Password changed');
            flash('success', 'Password changed.');
        }
    }
    redirect('account.php');
}

layout_start('Account', 'account');
?>
<div class="page-head"><div><h1>Account</h1><p><?= e($user['Email']) ?>, <?= e(Auth::ROLES[$user['Role']]) ?></p></div></div>
<div class="grid-2">
    <form method="post" class="panel">
        <?= Csrf::field() ?><input type="hidden" name="action" value="profile">
        <h2>Profile and alerts</h2>
        <div class="field"><label for="name">Full name</label><input id="name" name="name" type="text" maxlength="100" value="<?= e($user['FullName']) ?>" required></div>
        <div class="field"><label for="phone">Phone</label><input id="phone" name="phone" type="tel" value="<?= e($user['Phone']) ?>"></div>
        <?php if ($user['Organization']): ?><p class="muted small">Organisation: <?= e($user['Organization']) ?></p><?php endif; ?>
        <div class="field"><label for="telegram">Telegram Chat ID
            <span class="hint">Open Telegram, message <b>@<?= e(TelegramService::botName()) ?></b> and press Start, then message @userinfobot to see your numeric ID.</span></label>
            <input id="telegram" name="telegram" type="text" inputmode="numeric" maxlength="21" value="<?= e($user['TelegramChatID']) ?>" placeholder="e.g. 100200302">
            <?php if ($user['TelegramChatID']): ?><span class="hint">Linked. Alerts go to chat <?= e($user['TelegramChatID']) ?>.</span><?php endif; ?></div>
        <div class="field"><label class="check"><input type="checkbox" name="email_alerts" value="1"<?= checked((bool) $user['EmailAlerts']) ?>>
            <span>Send me instant Telegram Bot alerts when a followed station is predicted to reach Warning or Danger (6h ahead)
            <span class="hint">Notifications still appear in the portal when this is off.</span></span></label></div>
        <button class="btn" type="submit">Save profile</button>
    </form>
    <form method="post" class="panel">
        <?= Csrf::field() ?><input type="hidden" name="action" value="password">
        <h2>Change password</h2>
        <div class="field"><label for="current_password">Current password</label><input id="current_password" name="current_password" type="password" required autocomplete="current-password"></div>
        <div class="field"><label for="new_password">New password <span class="hint">At least 8 characters with a letter and a number</span></label><input id="new_password" name="new_password" type="password" required autocomplete="new-password"></div>
        <div class="field"><label for="new_password_confirm">Repeat new password</label><input id="new_password_confirm" name="new_password_confirm" type="password" required autocomplete="new-password"></div>
        <button class="btn" type="submit">Change password</button>
    </form>
</div>
<?php layout_end();
