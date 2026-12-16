<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'job-posting';
    require dirname(__DIR__) . '/index.php';
    return;
}

$route = authorizedRoute($user);
if (!in_array($route, ['forPosting', 'draftPosting'], true)) {
    throw new ApiError('This posting action is unavailable.', 403);
}
require __DIR__ . '/../recruitment-setup/data.php';
require __DIR__ . '/../requisition/state.php';
require __DIR__ . '/data.php';
session_write_close();
respond(recruitmentPosting($route, $method, $_GET, $input, $user));
