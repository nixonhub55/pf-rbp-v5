<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'login';
    require dirname(__DIR__) . '/index.php';
    return;
}

if (appConfig('RBP_MODE', '0') === '0') {
    throw new ApiError('Open RBP from the Payfactor kiosk.', 403);
}

$signIn = static function (array $input) use ($session): void {
    $username = is_string($input['username'] ?? null) ? trim($input['username']) : '';
    $password = $input['password'] ?? '';
    if ($username === '' || strlen($username) > 100 || !is_string($password) || $password === '' || strlen($password) > 1024) {
        throw new ApiError('Enter your Payfactor username and password.', 422);
    }

    $mode = appMode($input['mode'] ?? $session['mode']);
    $account = selectRows(
        'SELECT username, password, identityid, pStatus, access_locked FROM users WHERE username = ? LIMIT 1',
        [$username]
    )[0] ?? null;
    // Existing Payfactor accounts use the kiosk password format.
    $encoded = encodePayfactorPassword($password, $account['username'] ?? $username);
    if (!$account || !hash_equals((string) $account['password'], $encoded)
        || (int) $account['access_locked'] !== 0 || in_array((string) $account['pStatus'], ['', '0', 'T'], true)) {
        usleep(300000);
        throw new ApiError('Invalid username or password.', 401);
    }

    $identity = in_array($account['username'], ['ftsi', 'so_admin'], true)
        ? $account['username']
        : $account['identityid'];
    $roles = procedureRows('sp_rbpUserRoles', [11, 0, 0, 0, 0, 0, $identity]);
    $role = $roles === [] ? [] : end($roles);
    $menu = menuForRole((int) ($role['roleId'] ?? 0));
    if ($menu === []) {
        throw new ApiError('This account does not have a recruitment role.', 403);
    }

    session_regenerate_id(true);
    $_SESSION = [
        'mode' => $mode,
        'loginUsername' => $account['username'],
        'user' => [
            'id' => (string) $identity,
            'name' => $role['fullName'] ?? $account['username'],
            'department' => (string) ($role['departmentCode'] ?? ''),
            'role' => (int) $role['roleId'],
            'menu' => $menu,
        ],
    ];
};

$signIn($input);
respond(sessionData());
