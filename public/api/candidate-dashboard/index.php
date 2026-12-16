<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'candidate-dashboard';
    require dirname(__DIR__) . '/index.php';
    return;
}

if (authorizedRoute($user) !== 'candidateDashboard') {
    throw new ApiError('Candidates Dashboard is unavailable.', 403);
}
require_once __DIR__ . '/data.php';
session_write_close();
respond(candidateDashboard($method, $method === 'POST' ? $input : $_GET, $user));
