<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'employee-profile-sync';
    require dirname(__DIR__) . '/index.php';
    return;
}

requireRoute($user, 'handoverEmployeeProfileSync');
require_once __DIR__ . '/data.php';
session_write_close();
respond(employeeProfileSync($method, $_GET, $input, $user));
