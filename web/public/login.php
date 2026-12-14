<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

if (Auth::user()) {
    redirect(Auth::homePath());
}
$error = null;
$email = input('email');

if (is_post()) {
    Csrf::verify();
    $error = Auth::attempt($email, (string) ($_POST['password'] ?? ''));
    if ($error === null) {
        redirect(safe_next(input('next'), url(Auth::homePath())));
    }
}

layout_start('Sign in');
?>
<div class="auth-split">
    <div class="auth-form">
        <p><span class="eyebrow">Welcome back</span></p>
        <h1>Sign <span class="accent">in.</span></h1>
        <p class="muted">Residents, authority officers and administrators all sign in here.</p>
        <?php if ($error): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>
        <form method="post">
            <?= Csrf::field() ?>
            <input type="hidden" name="next" value="<?= e(input('next')) ?>">
            <div class="field">
                <label for="email">Email</label>
                <input id="email" name="email" type="email" value="<?= e($email) ?>" placeholder="name@example.com" autocomplete="email" required autofocus>
            </div>
            <div class="field">
                <label for="password">Password</label>
                <input id="password" name="password" type="password" autocomplete="current-password" required>
            </div>
            <button class="btn btn-block" type="submit">Sign in &rarr;</button>
        </form>
        <p class="auth-foot">New here? <a href="<?= e(url('register.php')) ?>">Create a resident account</a> to get alerts for the stations near you.</p>
    </div>
    <div class="auth-art" aria-hidden="true">
        <div class="art-badge">
            <svg viewBox="0 0 32 32" width="48" height="48"><rect x="12" y="2" width="8" height="28" fill="#fff"/><rect x="12" y="2" width="8" height="7" fill="#C62828"/><rect x="12" y="9" width="8" height="6" fill="#E06C00"/><rect x="0" y="20" width="32" height="12" fill="#8EC5FF" opacity=".95"/></svg>
        </div>
        <h2>Predict. <span>Prepare.</span></h2>
        <p>Six-hour-ahead flood risk for Selangor's river stations, with Telegram alerts before the water rises.</p>
        <div class="levels">
            <span><i style="background:var(--normal)"></i>Normal</span>
            <span><i style="background:var(--alert)"></i>Alert</span>
            <span><i style="background:var(--warning)"></i>Warning</span>
            <span><i style="background:var(--danger)"></i>Danger</span>
        </div>
        <svg class="waves" viewBox="0 0 600 140" preserveAspectRatio="none">
            <path d="M0 70 C100 40 200 100 300 70 S500 40 600 70 V140 H0Z" fill="#1F6FD1" opacity=".35"/>
            <path d="M0 95 C120 70 220 120 330 95 S520 70 600 95 V140 H0Z" fill="#5AA6F0" opacity=".3"/>
        </svg>
    </div>
</div>
<?php layout_end();
