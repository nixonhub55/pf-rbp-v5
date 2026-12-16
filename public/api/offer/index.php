<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'offer';
    require dirname(__DIR__) . '/index.php';
    return;
}
$route = authorizedRoute($user);
$phase = ['finalselectionofferofferPackageBulider' => 'build', 'finalselectionofferaApproval' => 'approval',
    'finalselectionofferLogAndOutcome' => 'outcome'][$route] ?? null;
if ($phase === null) {
    throw new ApiError('This offer action is unavailable.', 403);
}
require __DIR__ . '/data.php';
session_write_close();
respond(recruitmentOffer($phase, $method, $_GET, $input, $user));
