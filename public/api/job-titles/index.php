<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'job-titles';
    require dirname(__DIR__) . '/index.php';
    return;
}

requireRoute($user, 'setupJobTitlesAndPositionMaster');
if ($session['mode'] !== 'standalone') {
    throw new ApiError('Job titles are managed in Payfactor in Existing Payfactor mode.', 403);
}
require dirname(__DIR__) . '/position-mapping-upload/data.php';
require __DIR__ . '/data.php';
session_write_close();
respond($method === 'POST' ? saveJobTitle($input, $user) : jobTitleForm($_GET, $user));
