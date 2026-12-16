<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require __DIR__ . '/session/kiosk.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

ini_set('display_errors', '0');
ini_set('session.use_strict_mode', '1');
session_name('pf_rbp_react');
$cookiePath = preg_replace('~/api/(?:[^/]+/)?index\.php$~', '/', $_SERVER['SCRIPT_NAME']);
session_set_cookie_params([
    'path' => $cookiePath,
    'httponly' => true,
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'samesite' => 'Lax',
]);
session_start();

function respond(mixed $result): never
{
    echo json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    exit;
}

function sessionData(): array
{
    if (($_SESSION['user']['accountSource'] ?? '') === 'standalone') {
        session_regenerate_id(true);
        $_SESSION = ['mode' => 'standalone'];
    }
    $configuredMode = appConfig('RBP_MODE', '0');
    $mode = $_SESSION['mode'] ?? ($configuredMode === '1' ? 'standalone' : 'integrated');
    $user = $_SESSION['user'] ?? null;
    if ($user !== null) {
        $user['menu'] = menuForRole($user['role'], $mode);
    }
    return [
        'csrf' => $_SESSION['csrf'] ??= bin2hex(random_bytes(32)),
        'user' => $user,
        'mode' => $mode,
        'kioskSession' => isset($_SESSION['kioskDatabase']),
        'kioskContext' => $configuredMode === '0' && $user === null ? [
            'username' => is_string($_COOKIE['current_user'] ?? null) ? $_COOKIE['current_user'] : '',
            'database' => is_string($_COOKIE['database'] ?? null) ? $_COOKIE['database'] : '',
        ] : null,
    ];
}

function appMode(mixed $value): string
{
    if (!in_array($value, ['standalone', 'integrated'], true)) {
        throw new ApiError('Select a valid application mode.', 422);
    }
    return $value;
}

function authorizedRoute(array $user): string
{
    $route = $_GET['route'] ?? '';
    if (!is_string($route)) {
        throw new ApiError('Invalid page.', 400);
    }
    requireRoute($user, $route);
    return $route;
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $action = $apiEndpoint ?? $_GET['action'] ?? 'session';
    $integrated = appConfig('RBP_MODE', '0') === '0';
    $hasKioskSession = isset($_SESSION['kioskDatabase']);
    $kioskContextChanged = $hasKioskSession && (
        ($_COOKIE['current_user'] ?? '') !== ($_SESSION['user']['id'] ?? null)
        || ($_COOKIE['database'] ?? '') !== $_SESSION['kioskDatabase']
    );
    if (isset($_SESSION['user']) && ($integrated !== $hasKioskSession || $kioskContextChanged)) {
        session_regenerate_id(true);
        $_SESSION = [];
    }
    if ($action === 'session' && $method === 'GET') {
        acceptKioskHandoff();
    }
    $session = sessionData();
    $input = [];
    if ($method === 'POST') {
        if (!hash_equals($session['csrf'], $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')) {
            throw new ApiError('Your session changed. Refresh the page and try again.', 403);
        }
        $input = json_decode(file_get_contents('php://input'), true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($input)) {
            throw new ApiError('Invalid request.', 400);
        }
    }

    $endpoints = [
        'session' => ['GET'],
        'login' => ['POST'],
        'logout' => ['POST'],
        'mode' => ['POST'],
        'dashboard' => ['GET'],
        'settings' => ['GET', 'POST'],
        'position-validation' => ['GET'],
        'position-mapping-upload' => ['GET', 'POST'],
        'employee-admin' => ['GET', 'POST'],
        'mailer-test' => ['GET', 'POST'],
        'candidate-workflow' => ['GET', 'POST'],
        'candidate-engagement' => ['GET', 'POST'],
        'candidate-dashboard' => ['GET', 'POST'],
        'offer' => ['GET', 'POST'],
        'job-titles' => ['GET', 'POST'],
        'job-posting' => ['GET', 'POST'],
        'posted-channels' => ['GET', 'POST'],
        'sourcing-tracker' => ['GET', 'POST'],
        'onboarding-orientation' => ['GET', 'POST'],
        'onboarding-handover' => ['GET', 'POST'],
        'employee-profile-sync' => ['GET', 'POST'],
        'notifications' => ['GET'],
        'requisition' => ['GET', 'POST'],
        'recruitment-setup' => ['GET', 'POST'],
        'workspace' => ['GET'],
    ];
    if (!is_string($action) || !isset($endpoints[$action])) {
        throw new ApiError('Page not found.', 404);
    }
    if (!in_array($method, $endpoints[$action], true)) {
        header('Allow: ' . implode(', ', $endpoints[$action]));
        throw new ApiError('Method not allowed.', 405);
    }
    if (!in_array($action, ['session', 'login'], true)) {
        $user = $session['user'] ?? throw new ApiError('Sign in to continue.', 401);
    }
    define('RBP_API_DISPATCH', true);
    require __DIR__ . '/' . $action . '/index.php';
} catch (ApiError $exception) {
    http_response_code($exception->getCode());
    respond(['message' => $exception->getMessage()]);
} catch (JsonException) {
    http_response_code(400);
    respond(['message' => 'Invalid JSON request.']);
} catch (Throwable $exception) {
    error_log('RBP API error: ' . $exception->getCode() . ' at ' . basename($exception->getFile()) . ':' . $exception->getLine());
    http_response_code(500);
    respond(['message' => 'Something went wrong loading recruitment data.']);
}
