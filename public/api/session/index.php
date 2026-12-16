<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'session';
    require dirname(__DIR__) . '/index.php';
    return;
}

respond($session);
