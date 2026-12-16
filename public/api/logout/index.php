<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'logout';
    require dirname(__DIR__) . '/index.php';
    return;
}

session_regenerate_id(true);
$_SESSION = [];
respond(sessionData());
