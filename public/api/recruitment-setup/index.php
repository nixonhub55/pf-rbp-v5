<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'recruitment-setup';
    require dirname(__DIR__) . '/index.php';
    return;
}

$route = authorizedRoute($user);
require __DIR__ . '/forms.php';
require __DIR__ . '/data.php';
session_write_close();
respond(recruitmentSetup($route, $user, $method, $_GET, $input, $session['mode']));
