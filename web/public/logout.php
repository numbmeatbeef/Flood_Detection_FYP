<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';

if (is_post()) {
    Csrf::verify();
    Auth::logout();
    flash('success', 'You have signed out.');
}
redirect('index.php');
