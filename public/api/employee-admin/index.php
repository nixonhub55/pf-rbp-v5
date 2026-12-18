<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'employee-admin';
    require dirname(__DIR__) . '/index.php';
    return;
}

require __DIR__ . '/data.php';

$view = $_GET['view'] ?? '';
if ($view === 'roles') {
    requireRoute($user, 'setupJobUserRoles');
    session_write_close();
    if ($method === 'GET') {
        requireEmployeeRoleAdmin($user['id']);
        respond(existingPayfactorUserRoles());
    }
    respond(saveExistingPayfactorUserRole($input, $user['id']));
}

if ($view === 'references') {
    requireRoute($user, 'employeeSetup');
    $catalog = $_GET['catalog'] ?? '';
    if ($catalog === 'all') {
        require __DIR__ . '/workbook.php';
        session_write_close();
        $definitions = employeeCatalogWorkbookSheets();
        if ($method === 'GET') {
            downloadEmployeeWorkbook($definitions, 'employee-reference-template.xlsx');
        }
        $groups = readEmployeeWorkbook($input['workbook'] ?? null, $definitions);
        respond(['added' => saveEmployeeCatalogs($groups, $user['id'], true)]);
    }
    $spec = is_string($catalog) ? (employeeCatalogs()[$catalog] ?? null) : null;
    if ($spec === null) {
        throw new ApiError('Select a reference table.', 400);
    }
    if ($method === 'GET') {
        session_write_close();
        respond(['headers' => ['code', 'name'], 'rows' => employeeCatalogRows($spec)]);
    }
    $rows = array_key_exists('csv', $input)
        ? readEmployeeAdminCsv(['code' => $spec['codeLimit'], 'name' => $spec['nameLimit']], $input['csv'])
        : [1 => ['code' => employeeAdminText($input, 'code', $spec['codeLimit']),
            'name' => employeeAdminText($input, 'name', $spec['nameLimit'])]];
    respond(['added' => saveEmployeeCatalogs([$catalog => $rows], $user['id'])]);
}

if ($view !== 'identity') {
    throw new ApiError('Select an employee setup page.', 400);
}
requireRoute($user, 'identityAccess');
if (($_GET['workbook'] ?? '') === 'movement') {
    require __DIR__ . '/workbook.php';
    session_write_close();
    $definitions = employeeMovementWorkbookSheets();
    if ($method === 'GET') {
        downloadEmployeeWorkbook($definitions, 'employee-identities-and-movement-template.xlsx');
    }
    $groups = readEmployeeWorkbook($input['workbook'] ?? null, $definitions);
    respond(['added' => saveEmployeeMovementWorkbook($groups, $user['id'])]);
}
if ($method === 'GET') {
    session_write_close();
    respond(isset($_GET['identityId'])
        ? employeeIdentityDetail(employeeAdminText($_GET, 'identityId', 20))
        : ['headers' => array_keys(employeeIdentityFields()), 'rows' => employeeIdentityList()]);
}

$operation = $input['operation'] ?? '';
if ($operation === 'reset-password') {
    if ((int) $user['role'] !== 999999) {
        throw new ApiError('Only a System Admin can reset Payfactor passwords here.', 403);
    }
    $loginUsername = $_SESSION['loginUsername'] ?? '';
    if ($loginUsername === '') {
        throw new ApiError('Sign out and sign in again before resetting a password.', 403);
    }
    $attempts = $_SESSION['passwordResetAttempts'] ?? ['count' => 0, 'since' => time()];
    if (time() - $attempts['since'] >= 300) {
        $attempts = ['count' => 0, 'since' => time()];
    }
    if ($attempts['count'] >= 5) {
        throw new ApiError('Too many verification attempts. Try again in five minutes.', 429);
    }
    $_SESSION['passwordResetAttempts'] = ['count' => $attempts['count'] + 1, 'since' => $attempts['since']];
    $result = resetEmployeePassword($input, $loginUsername, (string) $user['id']);
    unset($_SESSION['passwordResetAttempts']);
    respond($result);
}
if ($operation === 'identity') {
    $rows = array_key_exists('csv', $input)
        ? readEmployeeAdminCsv(employeeIdentityFields(), $input['csv'])
        : [[
            'identityId' => employeeAdminText($input, 'identityId', 20),
            'firstName' => employeeAdminText($input, 'firstName', 50),
            'lastName' => employeeAdminText($input, 'lastName', 50),
            'email' => employeeAdminText($input, 'email', 50),
        ]];
    respond(['added' => createEmployeeIdentities($rows, $user['id'])]);
}
if ($operation === 'edit-identity') {
    respond(updateEmployeeIdentity($input));
}
if ($operation === 'movement') {
    respond(['lineId' => addEmployeeMovement($input)]);
}
if ($operation === 'access') {
    respond(saveEmployeeAccess($input, $user['id']));
}
throw new ApiError('Select an employee setup action.', 400);
