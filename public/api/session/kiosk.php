<?php

declare(strict_types=1);

function kioskHandoffClaims(string $handoff, string $secret, array $databases, int $now): ?array
{
    if (strlen($secret) < 32 || strlen($handoff) > 4096) {
        return null;
    }

    [$encoded, $signature] = array_pad(explode('.', $handoff, 2), 2, '');
    if (!hash_equals(hash_hmac('sha256', 'payfactor-rbp:' . $encoded, $secret), $signature)) {
        return null;
    }

    $json = base64_decode(strtr($encoded, '-_', '+/'), true);
    $claims = $json === false ? null : json_decode($json, true, 8);
    if (!is_array($claims)
        || !is_int($claims['exp'] ?? null) || $claims['exp'] <= $now || $claims['exp'] > $now + 90
        || !is_string($claims['identity'] ?? null) || $claims['identity'] === '' || strlen($claims['identity']) > 100
        || !is_string($claims['database'] ?? null) || !preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $claims['database'])
        || !in_array($claims['database'], $databases, true)) {
        return null;
    }

    return $claims;
}

function acceptKioskHandoff(): void
{
    $handoff = $_COOKIE['rbp_kiosk_handoff'] ?? null;
    if (!is_string($handoff) || appConfig('RBP_MODE', '0') !== '0') {
        return;
    }

    $databases = array_map('trim', explode(',', appConfig('RBP_KIOSK_DATABASES')));
    $claims = kioskHandoffClaims($handoff, appConfig('RBP_KIOSK_SECRET'), $databases, time());
    if ($claims === null) {
        throw new ApiError('The kiosk handoff could not be verified. Open RBP again from the kiosk.', 403);
    }

    session_regenerate_id(true);
    $_SESSION = ['mode' => 'integrated', 'kioskDatabase' => $claims['database']];
    try {
        $roles = procedureRows('sp_rbpUserRoles', [11, 0, 0, 0, 0, 0, $claims['identity']]);
        $role = $roles === [] ? [] : end($roles);
        $roleId = (int) ($role['roleId'] ?? 0);
        if (menuForRole($roleId, 'integrated') === []) {
            throw new ApiError('This kiosk account does not have a recruitment role.', 403);
        }
        $_SESSION['user'] = [
            'id' => $claims['identity'],
            'name' => $role['fullName'] ?? $claims['identity'],
            'department' => (string) ($role['departmentCode'] ?? ''),
            'role' => $roleId,
        ];
    } catch (Throwable $error) {
        $_SESSION = [];
        throw $error;
    }

    $cookie = session_get_cookie_params();
    unset($cookie['lifetime']);
    setcookie('rbp_kiosk_handoff', '', ['expires' => 1] + $cookie);
}
