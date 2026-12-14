<?php
/** Page header and navigation. Variables come from layout_start(). */
declare(strict_types=1);

$page = $GLOBALS['__page'] ?? ['title' => '', 'nav' => '', 'needs' => []];
$user = Auth::user();
$appName = Config::get('app', 'name', 'FloodSense — Selangor Proactive Flood Risk Decision Support System');
// "FloodSense" is the brand mark; the rest of the name is shown as a tagline beside it
[$brandMain, $brandTagline] = array_pad(array_map('trim', explode('—', $appName, 2)), 2, '');
$unread = $user ? (int) Database::value('SELECT COUNT(*) FROM dbo.Notifications WHERE UserID = ? AND IsRead = 0', [(int) $user['UserID']]) : 0;
$needs = $page['needs'];
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($page['title']) ?> | <?= e($appName) ?></title>
<?php if (in_array('map', $needs, true)): ?>
<link rel="stylesheet" href="<?= e(asset('vendor/leaflet/leaflet.css')) ?>">
<?php endif; ?>
<link rel="stylesheet" href="<?= e(asset('css/app.css')) ?>">
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect x='12' y='2' width='8' height='28' fill='%2314293A'/%3E%3Crect x='12' y='2' width='8' height='7' fill='%23C62828'/%3E%3Crect x='12' y='9' width='8' height='6' fill='%23E06C00'/%3E%3Crect x='0' y='20' width='32' height='12' fill='%230D6E7A' opacity='.8'/%3E%3C/svg%3E">
</head>
<body class="<?= $user ? 'has-shell' : 'no-shell' ?>">
<a class="skip-link" href="#main">Skip to content</a>
<p class="synthetic-strip">Demonstration system: every river and rain reading here is synthetic, calibrated to JPS thresholds.
    For real conditions use <a href="https://publicinfobanjir.water.gov.my" target="_blank" rel="noopener">Public InfoBanjir</a>.</p>
<header class="topbar">
    <a class="brand" href="<?= e(url($user ? Auth::homePath() : 'index.php')) ?>">
        <svg viewBox="0 0 32 32" width="26" height="26" aria-hidden="true"><rect x="12" y="2" width="8" height="28" fill="currentColor"/><rect x="12" y="2" width="8" height="7" fill="#C62828"/><rect x="12" y="9" width="8" height="6" fill="#E06C00"/><rect x="0" y="20" width="32" height="12" fill="#0D6E7A" opacity=".8"/></svg>
        <span><?= e($brandMain) ?></span>
        <?php if ($brandTagline !== ''): ?><small class="brand-tagline"><?= e($brandTagline) ?></small><?php endif; ?>
    </a>
    <div class="topbar-right">
        <?php if ($user): ?>
            <a class="bell<?= $unread ? ' has-unread' : '' ?>" href="<?= e(url('notifications.php')) ?>">
                Notifications<?php if ($unread): ?> <span class="count"><?= $unread ?></span><?php endif; ?>
            </a>
            <span class="who"><?= e($user['FullName']) ?> <span class="muted">(<?= e(Auth::ROLES[$user['Role']]) ?>)</span></span>
            <form method="post" action="<?= e(url('logout.php')) ?>" class="inline">
                <?= Csrf::field() ?><button class="btn btn-quiet btn-small" type="submit">Sign out</button>
            </form>
        <?php else: ?>
            <a href="<?= e(url('login.php')) ?>">Sign in</a>
            <a class="btn btn-small" href="<?= e(url('register.php')) ?>">Create account</a>
        <?php endif; ?>
    </div>
</header>
<div class="shell">
<?php if ($user): ?>
    <nav class="sidebar" aria-label="Main">
        <?php foreach (nav_items($user['Role']) as $group => $items): ?>
            <p class="nav-group"><?= e($group) ?></p>
            <ul>
                <?php foreach ($items as [$href, $label, $key]): ?>
                    <li><a href="<?= e(url($href)) ?>"<?= $page['nav'] === $key ? ' class="active" aria-current="page"' : '' ?>><?= e($label) ?></a></li>
                <?php endforeach; ?>
            </ul>
        <?php endforeach; ?>
    </nav>
<?php endif; ?>
<main id="main" class="main">
<?php foreach (take_flashes() as [$type, $message]): ?>
    <div class="flash flash-<?= e($type) ?>" role="status"><?= e($message) ?></div>
<?php endforeach; ?>
