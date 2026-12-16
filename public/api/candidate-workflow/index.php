<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'candidate-workflow';
    require dirname(__DIR__) . '/index.php';
    return;
}

$route = authorizedRoute($user);
if (!in_array($route, ['applicantList', 'interviewOutcomeAndStageTransition', 'myInterviews', 'interviewSchedulingAndCoordination'], true)) {
    throw new ApiError('This candidate workflow action is unavailable.', 403);
}
require __DIR__ . '/data.php';
session_write_close();
respond(candidateWorkflow($route, $method, $_GET, $input, $user));

