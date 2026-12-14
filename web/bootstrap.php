<?php
/**
 * Loaded by every page and CLI script: configuration, autoloading, session, error handling.
 */
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__));            // project root: config/, python/, web/
define('WEB_DIR', __DIR__);
define('PUBLIC_DIR', __DIR__ . '/public');
define('STORAGE_DIR', __DIR__ . '/storage');

spl_autoload_register(static function (string $class): void {
    $file = __DIR__ . '/src/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});
if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require __DIR__ . '/vendor/autoload.php';   // PHPMailer (composer install)
}
require __DIR__ . '/src/helpers.php';

Config::load(APP_ROOT . '/config/app.ini');
date_default_timezone_set(Config::get('app', 'timezone', 'Asia/Kuala_Lumpur'));
error_reporting(E_ALL);
ini_set('display_errors', Config::get('app', 'debug', '0') === '1' ? '1' : '0');

if (PHP_SAPI !== 'cli') {
    session_name('floodrisk');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
    ob_start();   // lets the error handler replace a half-rendered page with a clean error page

    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');

    set_exception_handler(static function (Throwable $e): void {
        error_log((string) $e);
        try {
            Logger::log('ERROR', 'web', $e->getMessage(), ['file' => $e->getFile(), 'line' => $e->getLine()]);
        } catch (Throwable) {
            // database may be the thing that failed
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(500);
        render_error_page('Something went wrong', Config::get('app', 'debug', '0') === '1'
            ? $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')'
            : 'The error has been logged. Try again, or contact the administrator.');
    });
}
