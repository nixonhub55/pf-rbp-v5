<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'workspace';
    require dirname(__DIR__) . '/index.php';
    return;
}

require __DIR__ . '/data.php';

$route = authorizedRoute($user);
session_write_close();
respond(workspace($route, $user, $_GET));
