<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'sourcing-tracker';
    require dirname(__DIR__) . '/index.php';
    return;
}

if (authorizedRoute($user) !== 'sourcingTracker') {
    throw new ApiError('Sourcing Tracker is unavailable.', 403);
}
require __DIR__ . '/data.php';
session_write_close();
respond(sourcingTracker($method, $_GET, $input, $user['id']));
