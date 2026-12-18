<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'session';
    require dirname(__DIR__) . '/index.php';
    return;
}

if (($_GET['view'] ?? '') === 'profile') {
    $profile = $session['user'] ?? throw new ApiError('Sign in to view your profile.', 401);
    session_write_close();
    $department = trim((string) ($profile['department'] ?? ''));
    $role = (int) $profile['role'];
    $labels = selectRows('SELECT
        (SELECT NULLIF(TRIM(departmentName), \'\') FROM department WHERE departmentCode = ? LIMIT 1) AS departmentName,
        (SELECT NULLIF(TRIM(name), \'\') FROM rbpRoleMaster WHERE code = ? ORDER BY status DESC, id DESC LIMIT 1) AS roleName',
        [$department, (string) $role])[0] ?? [];
    respond([
        'identityId' => $profile['id'],
        'name' => $profile['name'],
        'department' => $labels['departmentName'] ?? ($department !== '' && $department !== '0' ? $department : 'Unassigned'),
        'role' => $labels['roleName'] ?? ($role > 0 ? (string) $role : 'Unassigned'),
    ]);
}

respond($session);
