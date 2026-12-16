<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'onboarding-handover';
    require dirname(__DIR__) . '/index.php';
    return;
}

$route = authorizedRoute($user);
if (!in_array($route, ['finalselectionofferhandOver', 'handoverDashaboard'], true)) {
    throw new ApiError('This onboarding action is unavailable.', 403);
}
require __DIR__ . '/data.php';
session_write_close();
respond(onboardingHandover($route, $method, $_GET, $input, $user));
