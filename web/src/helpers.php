<?php
/**
 * Small helper functions used by every page.
 */
declare(strict_types=1);

// Fallbacks in case the mbstring extension is not enabled in php.ini (enable it if you can).
if (!function_exists('mb_strlen')) {
    function mb_strlen(string $s, ?string $encoding = null): int
    {
        return (int) preg_match_all('/./us', $s);
    }
}
if (!function_exists('mb_substr')) {
    function mb_substr(string $s, int $start, ?int $length = null, ?string $encoding = null): string
    {
        $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return implode('', array_slice($chars, $start, $length));
    }
}

// --------------------------------------------------------------------- output

function e(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function json_script(string $id, mixed $data): string
{
    $json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);
    return '<script type="application/json" id="' . e($id) . '">' . $json . '</script>';
}

// --------------------------------------------------------------------- urls

function base_url(): string
{
    static $base = null;
    if ($base !== null) {
        return $base;
    }
    $configured = Config::get('app', 'base_url');
    if ($configured !== '') {
        return $base = rtrim($configured, '/');
    }
    // auto-detect: path of web/public below the web server's document root
    $doc = str_replace('\\', '/', (string) realpath($_SERVER['DOCUMENT_ROOT'] ?? ''));
    $pub = str_replace('\\', '/', (string) realpath(PUBLIC_DIR));
    $base = ($doc !== '' && stripos($pub, $doc) === 0) ? substr($pub, strlen($doc)) : '';
    return $base = rtrim($base, '/');
}

function url(string $path = ''): string
{
    return base_url() . '/' . ltrim($path, '/');
}

function asset(string $path): string
{
    $file = PUBLIC_DIR . '/assets/' . $path;
    return url('assets/' . $path) . '?v=' . (is_file($file) ? filemtime($file) : '0');
}

function redirect(string $path): never
{
    header('Location: ' . (preg_match('#^(https?:)?/#', $path) ? $path : url($path)));
    exit;
}

/** Only allow redirects back into this site (used for ?next=). */
function safe_next(string $next, string $fallback): string
{
    return ($next !== '' && str_starts_with($next, '/') && !str_starts_with($next, '//')) ? $next : $fallback;
}

function query_with(array $changes): string
{
    $query = array_merge($_GET, $changes);
    $query = array_filter($query, static fn($v) => $v !== '' && $v !== null);
    return $query ? '?' . http_build_query($query) : '?';
}

// --------------------------------------------------------------------- request

function is_post(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
}

function input(string $key, string $default = ''): string
{
    $value = $_POST[$key] ?? $_GET[$key] ?? $default;
    return is_string($value) ? trim($value) : $default;
}

function input_int(string $key, int $default = 0): int
{
    $value = input($key);
    return is_numeric($value) ? (int) $value : $default;
}

function input_float(string $key): ?float
{
    $value = input($key);
    return is_numeric($value) ? (float) $value : null;
}

function valid_date(string $value): bool
{
    $d = DateTime::createFromFormat('Y-m-d', $value);
    return $d !== false && $d->format('Y-m-d') === $value;
}

// --------------------------------------------------------------------- flash messages

function flash(string $type, string $message): void
{
    $_SESSION['flash'][] = [$type, $message];
}

function take_flashes(): array
{
    $items = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $items;
}

// --------------------------------------------------------------------- formatting

function fmt_dt(mixed $value, string $format = 'd M Y, H:i'): string
{
    if ($value === null || $value === '') {
        return '—';
    }
    $ts = $value instanceof DateTimeInterface ? $value->getTimestamp() : strtotime((string) $value);
    return $ts === false ? (string) $value : date($format, $ts);
}

function fmt_level(mixed $value): string
{
    return $value === null ? '—' : number_format((float) $value, 2) . ' m';
}

function fmt_num(mixed $value, int $decimals = 0): string
{
    return $value === null ? '—' : number_format((float) $value, $decimals);
}

function pct(mixed $value, int $decimals = 0): string
{
    return $value === null ? '—' : number_format((float) $value * 100, $decimals) . '%';
}

function checked(bool $on): string
{
    return $on ? ' checked' : '';
}

function selected(mixed $a, mixed $b): string
{
    return (string) $a === (string) $b ? ' selected' : '';
}

// --------------------------------------------------------------------- pagination & csv

/** @return array{0: int, 1: int, 2: int} page, offset, pages */
function paginate(int $total, int $perPage = 25): array
{
    $pages = max(1, (int) ceil($total / $perPage));
    $page = min(max(1, input_int('page', 1)), $pages);
    return [$page, ($page - 1) * $perPage, $pages];
}

function pager(int $page, int $pages): string
{
    if ($pages <= 1) {
        return '';
    }
    $html = '<nav class="pager" aria-label="Pages">';
    if ($page > 1) {
        $html .= '<a href="' . e(query_with(['page' => $page - 1])) . '">Previous</a>';
    }
    $html .= '<span>Page ' . $page . ' of ' . $pages . '</span>';
    if ($page < $pages) {
        $html .= '<a href="' . e(query_with(['page' => $page + 1])) . '">Next</a>';
    }
    return $html . '</nav>';
}

function csv_download(string $filename, array $headers, iterable $rows): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();   // stream large exports instead of buffering them
    }
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");   // UTF-8 BOM so Excel opens it correctly
    fputcsv($out, $headers);
    foreach ($rows as $row) {
        fputcsv($out, array_values($row));
    }
    fclose($out);
    exit;
}

// --------------------------------------------------------------------- layout

/**
 * @param string[] $needs 'chart' and/or 'map' to load Chart.js / Leaflet
 */
function layout_start(string $title, string $nav = '', array $needs = []): void
{
    $GLOBALS['__page'] = ['title' => $title, 'nav' => $nav, 'needs' => $needs];
    require WEB_DIR . '/templates/header.php';
}

function layout_end(): void
{
    require WEB_DIR . '/templates/footer.php';
}

function nav_items(?string $role): array
{
    $monitor = [];
    $manage = [];
    switch ($role) {
        case 'ADMIN':
            $monitor = [
                ['admin/index.php', 'Overview', 'admin'],
                ['authority/dashboard.php', 'Risk dashboard', 'dashboard'],
                ['index.php', 'Station board', 'board'],
                ['authority/predictions.php', 'Predictions', 'predictions'],
            ];
            $manage = [
                ['admin/users.php', 'Users', 'users'],
                ['admin/stations.php', 'Stations', 'stations'],
                ['admin/data.php', 'Flood data', 'data'],
                ['admin/model.php', 'Models', 'models'],
                ['admin/alerts.php', 'Alerts & Telegram Bot', 'alerts'],
                ['reports.php', 'Reports', 'reports'],
                ['admin/logs.php', 'System log', 'logs'],
            ];
            break;
        case 'AUTHORITY':
            $monitor = [
                ['authority/dashboard.php', 'Risk dashboard', 'dashboard'],
                ['index.php', 'Station board', 'board'],
                ['authority/predictions.php', 'Predictions', 'predictions'],
                ['authority/alerts.php', 'Alert history', 'alerts'],
                ['reports.php', 'Reports', 'reports'],
            ];
            break;
        case 'PUBLIC':
            $monitor = [
                ['user/home.php', 'My stations', 'home'],
                ['user/subscriptions.php', 'Choose stations', 'subscriptions'],
                ['index.php', 'All stations', 'board'],
            ];
            break;
    }
    $you = [
        ['notifications.php', 'Notifications', 'notifications'],
        ['account.php', 'Account', 'account'],
    ];
    return array_filter(['Monitor' => $monitor, 'Manage' => $manage, 'You' => $you]);
}

function render_error_page(string $title, string $message): void
{
    $css = function_exists('asset') && defined('PUBLIC_DIR') ? asset('css/app.css') : '';
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . e($title) . '</title><link rel="stylesheet" href="' . e($css) . '"></head><body class="no-shell">'
        . '<main class="main narrow"><div class="panel error-page"><h1>' . e($title) . '</h1><p>' . e($message) . '</p>'
        . '<p><a class="btn" href="' . e(url('index.php')) . '">Go to the station board</a></p></div></main></body></html>';
}

// --------------------------------------------------------------------- components

/**
 * A river staff gauge drawn in SVG: the four JPS bands painted on a post, the
 * water standing at the current level, and a marker on the band the model
 * predicts for six hours ahead.
 */
function staff_gauge(array $s, int $height = 168): string
{
    $n = (float) $s['NormalLevel'];
    $a = (float) $s['AlertLevel'];
    $w = (float) $s['WarningLevel'];
    $d = (float) $s['DangerLevel'];
    $level = isset($s['WaterLevelM']) ? (float) $s['WaterLevelM'] : null;
    $predicted = (!empty($s['PredictionIsFresh']) && isset($s['PredictedLevel'])) ? (int) $s['PredictedLevel'] : null;

    $span = max($d - $n, 0.01);
    $bottom = $n - 0.6 * ($a - $n);
    $top = $d + max(0.35 * $span, 0.6 * ($d - $w));
    if ($level !== null) {
        $bottom = min($bottom, $level - 0.08 * $span);
        $top = max($top, $level + 0.08 * $span);
    }
    $pad = 8;
    $usable = $height - 2 * $pad;
    $y = static fn(float $v): float => round($pad + ($top - $v) / ($top - $bottom) * $usable, 1);

    $bands = [[0, $bottom, $a], [1, $a, $w], [2, $w, $d], [3, $d, $top]];
    $label = 'Staff gauge. ' . ($level !== null ? 'Water level ' . number_format($level, 2) . ' m, ' . Risk::name($s['CurrentLevel'] ?? null) . '.' : 'No reading.')
        . ($predicted !== null ? ' Predicted ' . Risk::name($predicted) . ' in 6 hours.' : '');

    $svg = '<svg class="gauge" viewBox="0 0 100 ' . $height . '" width="100" height="' . $height . '" role="img" aria-label="' . e($label) . '">';
    if ($level !== null) {
        $wy = $y($level);
        $svg .= '<rect class="gauge-water" x="0" y="' . $wy . '" width="64" height="' . ($height - $pad - $wy) . '"/>';
    }
    foreach ($bands as [$lvl, $lo, $hi]) {
        $svg .= '<rect class="band band-' . Risk::CSS[$lvl] . '" x="24" y="' . $y($hi) . '" width="18" height="' . max(0, $y($lo) - $y($hi)) . '">'
            . '<title>' . Risk::NAMES[$lvl] . ($lvl > 0 ? ' from ' . number_format($lo, 2) . ' m' : '') . '</title></rect>';
    }
    // painted graduations, like a real staff gauge
    $step = $span / 8;
    for ($v = ceil($bottom / $step) * $step, $i = 0; $v <= $top; $v += $step, $i++) {
        $ty = $y($v);
        $svg .= '<line class="gauge-tick" x1="24" x2="' . ($i % 2 ? 30 : 34) . '" y1="' . $ty . '" y2="' . $ty . '"/>';
    }
    if ($predicted !== null) {
        [, $lo, $hi] = $bands[$predicted];
        $mid = ($y($hi) + $y($lo)) / 2;
        $svg .= '<rect class="gauge-predicted" x="21" y="' . $y($hi) . '" width="24" height="' . max(0, $y($lo) - $y($hi)) . '"/>'
            . '<path class="gauge-arrow arrow-' . Risk::CSS[$predicted] . '" d="M6 ' . ($mid - 6) . ' L17 ' . $mid . ' L6 ' . ($mid + 6) . ' Z">'
            . '<title>Predicted in 6 hours: ' . Risk::NAMES[$predicted] . '</title></path>';
    }
    if ($level !== null) {
        $wy = $y($level);
        $svg .= '<line class="gauge-level" x1="0" x2="64" y1="' . $wy . '" y2="' . $wy . '"/>'
            . '<text class="gauge-value" x="98" y="' . ($wy + 4) . '" text-anchor="end">' . number_format($level, 2) . '</text>';
    }
    return $svg . '</svg>';
}

/**
 * One station's card. When the page header already states the latest reading and prediction time
 * ($pageLatest, $pageTarget), the card repeats a time only if this station's differs (e.g. late data).
 */
function station_card(array $s, mixed $pageLatest = null, mixed $pageTarget = null): string
{
    $fresh = !empty($s['PredictionIsFresh']);
    $accent = Risk::css($fresh ? $s['PredictedLevel'] : $s['CurrentLevel']);
    $prob = $fresh ? ((int) $s['PredictedLevel'] === 3 ? (float) $s['ProbDanger'] : (float) $s['ProbWarning'] + (float) $s['ProbDanger']) : null;
    $showTarget = $pageTarget === null || (string) $s['TargetTime'] !== (string) $pageTarget;
    $showStamp = $pageLatest === null || (string) $s['ReadingTime'] !== (string) $pageLatest;
    $forecast = $fresh
        ? Risk::badge($s['PredictedLevel']) . ($showTarget ? ' <span class="muted small">by ' . e(fmt_dt($s['TargetTime'], 'H:i')) . '</span>' : '')
        : '<span class="muted">Not predicted yet</span>';

    return '<article class="station-card accent-' . $accent . '">'
        . '<div class="station-card-gauge">' . staff_gauge($s) . '</div>'
        . '<div class="station-card-body">'
        . '<h3><a href="' . e(url('station.php?id=' . (int) $s['StationID'])) . '">' . e($s['StationName']) . '</a></h3>'
        . '<p class="muted small">' . e($s['District']) . ', ' . e($s['State']) . '</p>'
        . '<dl class="readout">'
        . '<div><dt>Now</dt><dd>' . e(fmt_level($s['WaterLevelM'])) . ' ' . Risk::badge($s['CurrentLevel']) . '</dd></div>'
        . '<div><dt>In 6 hours</dt><dd>' . $forecast . '</dd></div>'
        . ($fresh && (int) $s['PredictedLevel'] >= 2 ? '<div><dt>Confidence</dt><dd>' . pct($prob) . '</dd></div>' : '')
        . '<div><dt>Rain, 24 h</dt><dd>' . e(fmt_num($s['Rain24h'], 1)) . ' mm</dd></div>'
        . '</dl>'
        . ($showStamp ? '<p class="stamp">Reading at ' . e(fmt_dt($s['ReadingTime'], 'd M, H:i')) . '</p>' : '')
        . '</div></article>';
}

/** Four probability bars for a prediction row. */
function prob_bars(array $p): string
{
    $values = [(float) $p['ProbNormal'], (float) $p['ProbAlert'], (float) $p['ProbWarning'], (float) $p['ProbDanger']];
    $html = '<div class="prob-bars">';
    foreach ($values as $lvl => $v) {
        $html .= '<div class="prob-row"><span>' . Risk::NAMES[$lvl] . '</span>'
            . '<span class="prob-track"><span class="prob-fill fill-' . Risk::CSS[$lvl] . '" style="width:' . round($v * 100, 1) . '%"></span></span>'
            . '<span class="num">' . pct($v) . '</span></div>';
    }
    return $html . '</div>';
}

/** Output panel for a Python run started from an admin page. */
function python_output(?array $run): string
{
    if (!$run) {
        return '';
    }
    $status = $run['ok'] ? '<span class="badge badge-normal">Finished</span>' : '<span class="badge badge-danger">Failed (exit code ' . (int) $run['code'] . ')</span>';
    return '<section class="panel run-output"><h2>Last run: <code>' . e($run['command']) . '</code> ' . $status . '</h2>'
        . '<pre class="console">' . e($run['output']) . '</pre></section>';
}

/** Station points for the Leaflet map. */
function map_points(array $statuses): array
{
    return array_map(static fn(array $s): array => [
        'name'      => $s['StationName'],
        'lat'       => $s['Latitude'] !== null ? (float) $s['Latitude'] : null,
        'lng'       => $s['Longitude'] !== null ? (float) $s['Longitude'] : null,
        'level'     => $s['WaterLevelM'] !== null ? (float) $s['WaterLevelM'] : null,
        'current'   => $s['CurrentLevel'] !== null ? (int) $s['CurrentLevel'] : null,
        'predicted' => (!empty($s['PredictionIsFresh']) && $s['PredictedLevel'] !== null) ? (int) $s['PredictedLevel'] : null,
        'url'       => url('station.php?id=' . (int) $s['StationID']),
    ], $statuses);
}

/** Keep a Python run across the redirect after a POST (post/redirect/get). */
function remember_run(array $run): void
{
    $run['output'] = mb_substr($run['output'], -20000);
    $_SESSION['last_run'] = $run;
    flash($run['ok'] ? 'success' : 'error', $run['ok'] ? 'Task finished. Output is below.' : 'Task failed. Check the output below.');
}

function take_run(): ?array
{
    $run = $_SESSION['last_run'] ?? null;
    unset($_SESSION['last_run']);
    return $run;
}
