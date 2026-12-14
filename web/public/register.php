<?php
/** Self-registration: Public Resident (instant access) or Authority Officer (needs JPS Admin approval). */
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

if (Auth::user()) {
    redirect(Auth::homePath());
}
$stations = StationRepo::options();
$errors = [];
$accountType = input('account_type') === 'AUTHORITY' ? 'AUTHORITY' : 'PUBLIC';
$form = ['name' => input('name'), 'email' => input('email'), 'phone' => input('phone'),
         'organization' => input('organization'), 'telegram' => input('telegram')];
$picked = array_map('intval', (array) ($_POST['stations'] ?? []));

if (is_post()) {
    Csrf::verify();
    $password = (string) ($_POST['password'] ?? '');
    if ($form['name'] === '' || mb_strlen($form['name']) > 100) {
        $errors[] = 'Enter your name (up to 100 characters).';
    }
    if (!filter_var($form['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Enter a valid email address.';
    } elseif (Database::value('SELECT 1 FROM dbo.Users WHERE Email = ?', [$form['email']])) {
        $errors[] = 'An account with this email already exists. Sign in instead.';
    }
    if ($form['phone'] !== '' && !preg_match('/^[0-9+\-\s]{7,20}$/', $form['phone'])) {
        $errors[] = 'Enter the phone number using digits, spaces, + or - only.';
    }
    if ($form['telegram'] !== '' && !TelegramService::validChatId($form['telegram'])) {
        $errors[] = 'The Telegram Chat ID should be a number (for example 100200302).';
    }
    if ($accountType === 'AUTHORITY' && ($form['organization'] === '' || mb_strlen($form['organization']) > 150)) {
        $errors[] = 'Enter your organisation, for example "BOMBA Selangor" or "MBSA Shah Alam".';
    }
    if ($problem = Auth::passwordProblem($password)) {
        $errors[] = 'Password: ' . $problem;
    } elseif ($password !== ($_POST['password_confirm'] ?? '')) {
        $errors[] = 'The two passwords do not match.';
    }

    if (!$errors) {
        $validIds = array_column($stations, 'StationID');
        $isAuthority = $accountType === 'AUTHORITY';
        $userId = Database::transaction(static function () use ($form, $password, $picked, $validIds, $accountType, $isAuthority): int {
            // Authority officers are saved inactive: a JPS administrator must approve them before they can sign in
            $id = (int) Database::value(
                "INSERT INTO dbo.Users (FullName, Email, PasswordHash, Role, Phone, Organization, TelegramChatID, IsActive)
                 OUTPUT INSERTED.UserID VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                [$form['name'], $form['email'], password_hash($password, PASSWORD_DEFAULT), $accountType,
                 $form['phone'] ?: null, $isAuthority ? $form['organization'] : null, $form['telegram'] ?: null, $isAuthority ? 0 : 1]
            );
            if (!$isAuthority) {
                foreach (array_intersect($picked, $validIds) as $sid) {
                    Database::exec('INSERT INTO dbo.Subscriptions (UserID, StationID) VALUES (?, ?)', [$id, (int) $sid]);
                }
            }
            return $id;
        });
        if ($isAuthority) {
            Logger::log('AUDIT', 'auth', 'Authority registration awaiting approval', ['organization' => $form['organization']], $userId);
            flash('success', 'Thank you. Your Authority request for ' . $form['organization'] . ' was sent to JPS Selangor. You can sign in once an administrator approves it.');
            redirect('login.php');
        }
        Logger::log('AUDIT', 'auth', 'New public account registered', ['stations' => count($picked)], $userId);
        Auth::login($userId);
        flash('success', 'Welcome. You will get a Telegram Bot alert when a station you follow is expected to reach Warning or Danger.');
        redirect('user/home.php');
    }
}

layout_start('Create account');
?>
<div style="max-width:760px">
    <h1>Create an account</h1>
    <p class="muted">Follow the Selangor river stations near you. When the model expects one of them to reach Warning or
        Danger within 6 hours, you get an instant Telegram Bot alert and a notification here.</p>
    <?php foreach ($errors as $err): ?><div class="flash flash-error" role="alert"><?= e($err) ?></div><?php endforeach; ?>
    <form method="post" class="panel" id="register-form">
        <?= Csrf::field() ?>
        <fieldset>
            <legend>I am registering as</legend>
            <label class="check"><input type="radio" name="account_type" value="PUBLIC"<?= checked($accountType === 'PUBLIC') ?>>
                <span>Public Resident <span class="hint">Instant access. Follow stations and get alerts.</span></span></label>
            <label class="check" style="margin-top:8px"><input type="radio" name="account_type" value="AUTHORITY"<?= checked($accountType === 'AUTHORITY') ?>>
                <span>Authority Officer (BOMBA / Local Council) <span class="hint">Gets priority alerts for every Selangor station. Needs approval from a JPS administrator before you can sign in.</span></span></label>
        </fieldset>
        <div class="field-row">
            <div class="field"><label for="name">Full name</label><input id="name" name="name" type="text" maxlength="100" value="<?= e($form['name']) ?>" required autocomplete="name"></div>
            <div class="field"><label for="email">Email</label><input id="email" name="email" type="email" value="<?= e($form['email']) ?>" required autocomplete="email"></div>
        </div>
        <div class="field" id="org-field" style="max-width:420px"<?= $accountType === 'AUTHORITY' ? '' : ' hidden' ?>>
            <label for="organization">Organisation <span class="hint">Required for Authority officers, e.g. BOMBA Selangor or MBSA Shah Alam</span></label>
            <input id="organization" name="organization" type="text" maxlength="150" value="<?= e($form['organization']) ?>"<?= $accountType === 'AUTHORITY' ? ' required' : '' ?>>
        </div>
        <div class="field-row">
            <div class="field"><label for="password">Password <span class="hint">At least 8 characters with a letter and a number</span></label><input id="password" name="password" type="password" required autocomplete="new-password"></div>
            <div class="field"><label for="password_confirm">Repeat password</label><input id="password_confirm" name="password_confirm" type="password" required autocomplete="new-password"></div>
        </div>
        <div class="field-row">
            <div class="field"><label for="phone">Phone <span class="hint">Optional</span></label><input id="phone" name="phone" type="tel" value="<?= e($form['phone']) ?>" autocomplete="tel"></div>
            <div class="field"><label for="telegram">Telegram Chat ID <span class="hint">Optional now. Message @<?= e(TelegramService::botName()) ?> and @userinfobot to find yours. You can add it later in Account.</span></label>
                <input id="telegram" name="telegram" type="text" inputmode="numeric" maxlength="21" value="<?= e($form['telegram']) ?>" placeholder="e.g. 100200302"></div>
        </div>
        <fieldset id="stations-field"<?= $accountType === 'AUTHORITY' ? ' hidden' : '' ?>>
            <legend>Stations to follow</legend>
            <?php if (!$stations): ?>
                <p class="muted">No stations yet. You can choose them later.</p>
            <?php endif; ?>
            <div class="station-picks">
                <?php foreach ($stations as $s): ?>
                    <label class="check"><input type="checkbox" name="stations[]" value="<?= (int) $s['StationID'] ?>"<?= checked(in_array((int) $s['StationID'], $picked, true)) ?>>
                        <span><?= e($s['StationName']) ?><span class="hint"><?= e($s['District']) ?>, <?= e($s['State']) ?></span></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <p class="note" id="authority-note"<?= $accountType === 'AUTHORITY' ? '' : ' hidden' ?>>Authority officers are alerted about every station, so there is nothing to choose here. Your account stays pending until JPS Selangor approves it.</p>
        <button class="btn" type="submit" id="register-submit"><?= $accountType === 'AUTHORITY' ? 'Request Authority account' : 'Create account' ?></button>
    </form>
</div>
<script>
(function () {
    var form = document.getElementById('register-form');
    var org = document.getElementById('org-field'), orgInput = document.getElementById('organization');
    var stations = document.getElementById('stations-field'), note = document.getElementById('authority-note');
    var submit = document.getElementById('register-submit');
    function sync() {
        var authority = form.querySelector('input[name=account_type]:checked').value === 'AUTHORITY';
        org.hidden = !authority; orgInput.required = authority;
        stations.hidden = authority; note.hidden = !authority;
        submit.textContent = authority ? 'Request Authority account' : 'Create account';
    }
    form.querySelectorAll('input[name=account_type]').forEach(function (r) { r.addEventListener('change', sync); });
})();
</script>
<?php layout_end();
