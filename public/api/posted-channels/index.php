<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'posted-channels';
    require dirname(__DIR__) . '/index.php';
    return;
}

if (authorizedRoute($user) !== 'postedPosting') {
    throw new ApiError('Channel management is unavailable.', 403);
}
require __DIR__ . '/data.php';
session_write_close();
respond(postedChannels($method, $_GET, $input, $user['id']));
