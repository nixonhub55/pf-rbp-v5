<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'onboarding-orientation';
    require dirname(__DIR__) . '/index.php';
    return;
}

requireRoute($user, 'handoverstartDateAndOrientation');
require __DIR__ . '/data.php';
session_write_close();
respond(onboardingOrientation($method, $_GET, $input, $user));
