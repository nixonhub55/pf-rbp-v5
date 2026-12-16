<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'candidate-engagement';
    require dirname(__DIR__) . '/index.php';
    return;
}

if (authorizedRoute($user) !== 'candidateEngagement') {
    throw new ApiError('Candidate Engagement is unavailable.', 403);
}
require __DIR__ . '/data.php';
session_write_close();
respond(candidateEngagement($method === 'POST' ? $input : $_GET, $user['id'], $method === 'POST'));
