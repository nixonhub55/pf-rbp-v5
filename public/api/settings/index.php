<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'settings';
    require dirname(__DIR__) . '/index.php';
    return;
}

require __DIR__ . '/data.php';

if ($method === 'POST' && ($input['mode'] ?? null) !== $session['mode']) {
    throw new ApiError('The application mode changed. Reload the setting before saving.', 409);
}
$route = authorizedRoute($user);
if ($route === 'setupPayfactorSalaryBands') {
    require __DIR__ . '/payfactor-salary-bands.php';
    session_write_close();
    requirePayfactorSalaryAccess($user['id']);
    respond($method === 'GET' ? payfactorSalaryBands() : savePayfactorSalaryBand($input));
}
respond(settings($route, $session['mode'], $user, $method, $input));
