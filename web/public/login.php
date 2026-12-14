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
<div class="narrow" style="max-width:420px">
    <h1>Sign in</h1>
    <p class="muted">Residents, authority officers and administrators all sign in here.</p>
    <?php if ($error): ?><div class="flash flash-error" role="alert"><?= e($error) ?></div><?php endif; ?>
    <form method="post" class="panel">
        <?= Csrf::field() ?>
        <input type="hidden" name="next" value="<?= e(input('next')) ?>">
        <div class="field">
            <label for="email">Email</label>
            <input id="email" name="email" type="email" value="<?= e($email) ?>" autocomplete="email" required autofocus>
        </div>
        <div class="field">
            <label for="password">Password</label>
            <input id="password" name="password" type="password" autocomplete="current-password" required>
        </div>
        <button class="btn" type="submit">Sign in</button>
    </form>
    <p>New here? <a href="<?= e(url('register.php')) ?>">Create a resident account</a> to get alerts for the stations near you.</p>
</div>
<?php layout_end();
