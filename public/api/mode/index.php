<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'mode';
    require dirname(__DIR__) . '/index.php';
    return;
}

if (isset($_SESSION['kioskDatabase'])) {
    throw new ApiError('This kiosk session uses Existing Payfactor mode.', 403);
}
$_SESSION['mode'] = appMode($input['mode'] ?? '');
respond(sessionData());
