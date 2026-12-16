<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'notifications';
    require dirname(__DIR__) . '/index.php';
    return;
}

require dirname(__DIR__) . '/workspace/data.php';
require dirname(__DIR__) . '/requisition/data.php';
require __DIR__ . '/data.php';
session_write_close();
respond(workflowNotifications($user));
