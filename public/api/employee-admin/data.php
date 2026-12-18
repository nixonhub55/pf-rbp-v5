<?php

declare(strict_types=1);

function readEmployeeAdminCsv(array $fields, mixed $csv): array
{
    if (!is_string($csv) || $csv === '' || strlen($csv) > 262144 || preg_match('//u', $csv) !== 1) {
        throw new ApiError('Choose a UTF-8 CSV or tab-delimited file up to 256 KB.', 422);
    }
    $handle = fopen('php://temp', 'w+');
    $rows = [];
    try {
        fwrite($handle, str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv);
        rewind($handle);
        $separator = ',';
        $headers = fgetcsv($handle, separator: $separator, escape: '');
        if ($headers === false || array_map('trim', $headers) !== array_keys($fields)) {
            rewind($handle);
            $separator = "\t";
            $headers = fgetcsv($handle, separator: $separator, escape: '');
        }
        if ($headers === false || array_map('trim', $headers) !== array_keys($fields)) {
            throw new ApiError('The CSV headers must match the downloaded template.', 422);
        }
        $record = 1;
        while (($values = fgetcsv($handle, separator: $separator, escape: '')) !== false) {
            ++$record;
            if ($values === [null]) {
                continue;
            }
            if (count($values) !== count($fields) || count($rows) >= 500) {
                throw new ApiError("CSV record $record: Use the template columns and no more than 500 records.", 422);
            }
            $row = array_combine(array_keys($fields), array_map('trim', $values));
            foreach ($fields as $field => $max) {
                if (preg_match('/^[^\x00-\x1f\x7f]{1,' . $max . '}$/uD', $row[$field]) !== 1) {
                    throw new ApiError("CSV record $record: Check the value of $field (maximum $max characters).", 422);
                }
            }
            $rows[$record] = $row;
        }
    } finally {
        fclose($handle);
    }
    if ($rows === []) {
        throw new ApiError('The file contains no records.', 422);
    }
    return $rows;
}

function employeeCatalogs(): array
{
    return [
        'employment-types' => ['table' => 'labor', 'key' => 'laborCode', 'name' => 'laborName', 'codeLimit' => 20, 'nameLimit' => 100],
        'work-modes' => ['table' => 'workmodeMaster', 'key' => 'code', 'name' => 'type', 'codeLimit' => 10, 'nameLimit' => 50],
        'locations' => ['table' => 'location', 'key' => 'locationCode', 'name' => 'locationName', 'codeLimit' => 50, 'nameLimit' => 100],
        'cost-centers' => ['table' => 'costCenter', 'key' => 'costCode', 'name' => 'costName', 'codeLimit' => 20, 'nameLimit' => 100],
        'departments' => ['table' => 'department', 'key' => 'departmentCode', 'name' => 'departmentName', 'codeLimit' => 20, 'nameLimit' => 100],
        'job-categories' => ['table' => 'jobcategory', 'key' => 'jobCategoryCode', 'name' => 'jobCategoryName', 'codeLimit' => 20, 'nameLimit' => 100],
        'positions' => ['table' => 'position', 'key' => 'positionCode', 'name' => 'positionName', 'codeLimit' => 20, 'nameLimit' => 100],
    ];
}

function employeeCatalogRows(array $spec): array
{
    $table = $spec['table'];
    $key = $spec['key'];
    $name = $spec['name'];
    return selectRows("SELECT DISTINCT `$key` AS code, `$name` AS name FROM `$table`
        WHERE NULLIF(TRIM(`$key`), '') IS NOT NULL ORDER BY name, code");
}

function employeeCatalogSheets(): array
{
    return [
        'employment-types' => 'Employment Types',
        'work-modes' => 'Work Mode',
        'locations' => 'Locations',
        'cost-centers' => 'Cost Centers',
        'departments' => 'Departments',
        'job-categories' => 'Job Category',
        'positions' => 'Positions',
    ];
}

function employeeAdminText(array $input, string $key, int $limit): string
{
    $value = is_string($input[$key] ?? null) ? trim($input[$key]) : '';
    if ($value === '' || preg_match('/^[^\x00-\x1f\x7f]{1,' . $limit . '}$/uD', $value) !== 1) {
        throw new ApiError("Enter a valid $key (up to $limit characters).", 422);
    }
    return $value;
}

function employeeAdminTransaction(callable $action): mixed
{
    $db = db();
    $lock = "CONCAT(DATABASE(), ':rbp:employee-admin')";
    if ((int) $db->query("SELECT GET_LOCK($lock, 5)")->fetchColumn() !== 1) {
        throw new ApiError('Another employee setup change is in progress. Try again shortly.', 409);
    }
    try {
        $db->beginTransaction();
        $result = $action($db);
        $db->commit();
        return $result;
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $db->query("SELECT RELEASE_LOCK($lock)")->closeCursor();
    }
}

function resetEmployeePassword(array $input, string $loginUsername, string $actor): array
{
    $username = employeeAdminText($input, 'username', 20);
    $currentPassword = $input['currentPassword'] ?? null;
    if (!is_string($currentPassword) || $currentPassword === '' || strlen($currentPassword) > 1024) {
        throw new ApiError('Enter your current password.', 422);
    }
    return employeeAdminTransaction(static function (PDO $db) use ($username, $currentPassword, $loginUsername, $actor): array {
        $admin = selectRows('SELECT username, password, pStatus, access_locked FROM users WHERE username = ? FOR UPDATE',
            [$loginUsername])[0] ?? null;
        if (!$admin || (int) $admin['access_locked'] !== 0 || !in_array($admin['pStatus'], ['D', 'E'], true)
            || !hash_equals((string) $admin['password'], encodePayfactorPassword($currentPassword, $admin['username']))) {
            throw new ApiError('Your current password could not be verified.', 403);
        }
        $actorRoles = procedureRows('sp_rbpUserRoles', [11, 0, 0, 0, 0, 0, $actor]);
        if ((int) ((end($actorRoles) ?: [])['roleId'] ?? 0) !== 999999) {
            throw new ApiError('An active System Admin role is required to reset passwords.', 403);
        }
        $target = selectRows('SELECT username, identityid, email, pStatus, access_locked FROM users WHERE username = ? FOR UPDATE',
            [$username])[0] ?? null;
        if (!$target || !in_array($target['pStatus'], ['D', 'E'], true)) {
            throw new ApiError('Enter the username of an active Payfactor account.', 422);
        }
        if ((int) $target['access_locked'] !== 0) {
            throw new ApiError('This Payfactor account is locked. Unlock it in Payfactor before resetting its password.', 422);
        }
        $identity = in_array(strtolower($target['username']), ['ftsi', 'so_admin'], true) ? $target['username'] : $target['identityid'];
        if (!$identity || procedureRows('sp_rbpUserRoles', [11, 0, 0, 0, 0, 0, $identity]) === []) {
            throw new ApiError('The selected account needs an active recruitment role.', 422);
        }
        $matches = empty($target['identityid']) ? [] : selectRows(
            'SELECT emailAddress FROM `identity` WHERE identityId = ? LIMIT 2 FOR UPDATE', [$target['identityid']]);
        if (count($matches) > 1) {
            throw new ApiError('The account matches multiple employee identities. Resolve the duplicate identities before resetting the password.', 409);
        }
        $email = trim((string) ($matches === [] ? $target['email'] : $matches[0]['emailAddress']));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError($matches === []
                ? 'Set a valid email address on this Payfactor account before resetting the password.'
                : 'Set a valid email address on the employee identity before resetting the password.', 422);
        }
        $password = bin2hex(random_bytes(12));
        $db->prepare('UPDATE users SET password = ? WHERE username = ?')
            ->execute([encodePayfactorPassword($password, $target['username']), $target['username']]);
        emailEmployeePassword($email, $target['username'], $password, 'Payfactor password reset');
        return ['username' => $target['username'], 'email' => $email];
    });
}

function emailEmployeePassword(string $email, string $username, string $password, string $subject): void
{
    require_once __DIR__ . '/credentials.php';
    sendCompanySmtp(companySmtpSettings(), $email, $subject,
        "Sign in to Payfactor with the credentials below.\n\nUsername: $username\nTemporary password: $password\n\n"
        . "Change your password after signing in. If you did not expect this email, contact your Payfactor administrator.",
        'The mail server did not accept the credentials email. Check the company mail settings and try again.');
}

function saveEmployeeCatalogs(array $groups, string $actor, bool $workbook = false): int
{
    return employeeAdminTransaction(static function (PDO $db) use ($groups, $actor, $workbook): int {
        $added = 0;
        $catalogs = employeeCatalogs();
        foreach ($groups as $catalog => $rows) {
            $sheet = $workbook ? employeeCatalogSheets()[$catalog] : null;
            $added += writeEmployeeCatalogRows($db, $catalogs[$catalog], $rows, $actor, $sheet);
        }
        return $added;
    });
}

function writeEmployeeCatalogRows(PDO $db, array $spec, array $rows, string $actor, ?string $sheet): int
{
    $table = $spec['table'];
    $key = $spec['key'];
    $name = $spec['name'];
    $select = "SELECT `$name` AS name FROM `$table` WHERE `$key` = ? FOR UPDATE";
    $columns = "`$key`, `$name`";
    $values = '?, ?';
    if ($table === 'labor') {
        $columns .= ', active';
        $values .= ', 1';
    }
    if ($table === 'workmodeMaster') {
        $columns .= ', createdBy';
        $values .= ', ?';
    }
    $insert = $db->prepare("INSERT INTO `$table` ($columns) VALUES ($values)");
    $added = 0;
    foreach ($rows as $record => $row) {
        $code = employeeAdminText($row, 'code', $spec['codeLimit']);
        $label = employeeAdminText($row, 'name', $spec['nameLimit']);
        $existing = selectRows($select, [$code]);
        foreach ($existing as $item) {
            if ($item['name'] !== $label) {
                $where = $sheet === null ? "Record $record" : "$sheet, row $record";
                throw new ApiError("$where: Code '$code' is already mapped to a different name.", 409);
            }
        }
        if ($existing === []) {
            $insert->execute($table === 'workmodeMaster' ? [$code, $label, $actor] : [$code, $label]);
            ++$added;
        }
    }
    return $added;
}

function employeeIdentityList(): array
{
    return selectRows('SELECT i.identityId, i.firstName, i.lastName, i.emailAddress AS email,
        m.departmentCode, m.positionCode,
        COALESCE((SELECT COALESCE(roles.name, r.roleId)
            FROM rbpUserRoles r LEFT JOIN rbpRoleMaster roles ON roles.code = r.roleId
            WHERE r.code = i.code AND r.status = 1 ORDER BY r.id DESC, roles.id DESC LIMIT 1), \'Unassigned\') AS roleName
        FROM `identity` i
        LEFT JOIN vw_rpt_max_employeemovement latest ON latest.Code = i.code
        LEFT JOIN employeeMovement m ON m.code = i.code AND m.lineId = latest.LineId
        WHERE NULLIF(TRIM(i.identityId), \'\') IS NOT NULL ORDER BY i.lastName, i.firstName, i.identityId');
}

function employeeIdentity(string $id, bool $lock = false): array
{
    $rows = selectRows('SELECT code, identityId, firstName, lastName, emailAddress, location FROM `identity` WHERE identityId = ?'
        . ($lock ? ' FOR UPDATE' : ''), [$id]);
    if (count($rows) !== 1) {
        throw new ApiError('The identity ID must match exactly one employee.', $rows === [] ? 404 : 409);
    }
    return $rows[0];
}

function latestEmployeeMovement(mixed $code): ?array
{
    return selectRows('SELECT lineId, departmentCode, positionCode, laborCode, costCode, jobCategoryCode, dateEffective
        FROM employeeMovement WHERE code = ? ORDER BY lineId DESC LIMIT 1', [$code])[0] ?? null;
}

function employeeIdentityDetail(string $id): array
{
    $identity = employeeIdentity($id);
    $catalogs = employeeCatalogs();
    return [
        'identity' => $identity,
        'movement' => latestEmployeeMovement($identity['code']),
        'accounts' => selectRows('SELECT username, pStatus, access_locked FROM users WHERE identityid = ? ORDER BY username', [$id]),
        'role' => selectRows('SELECT roleId FROM rbpUserRoles WHERE code = ? AND status = 1 ORDER BY id DESC LIMIT 1', [$identity['code']])[0]['roleId'] ?? '',
        'roles' => assignableEmployeeRoles(),
        'choices' => [
            'departmentCode' => employeeCatalogRows($catalogs['departments']),
            'positionCode' => employeeCatalogRows($catalogs['positions']),
            'costCode' => employeeCatalogRows($catalogs['cost-centers']),
            'jobCategoryCode' => employeeCatalogRows($catalogs['job-categories']),
            'laborCode' => selectRows('SELECT DISTINCT laborCode AS code, laborName AS name FROM labor WHERE COALESCE(active, 1) = 1 AND NULLIF(TRIM(laborCode), \'\') IS NOT NULL ORDER BY name, code'),
            'locationCode' => employeeCatalogRows($catalogs['locations']),
        ],
    ];
}

function createEmployeeIdentities(array $rows, string $actor): int
{
    return employeeAdminTransaction(static fn (PDO $db): int => writeEmployeeIdentities($db, $rows, $actor));
}

function employeeIdentityFields(): array
{
    return ['identityId' => 20, 'firstName' => 50, 'lastName' => 50, 'email' => 50];
}

function updateEmployeeIdentity(array $input): array
{
    $fields = employeeIdentityFields();
    $id = employeeAdminText($input, 'identityId', $fields['identityId']);
    $firstName = employeeAdminText($input, 'firstName', $fields['firstName']);
    $lastName = employeeAdminText($input, 'lastName', $fields['lastName']);
    $email = employeeAdminText($input, 'email', $fields['email']);
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        throw new ApiError('Enter a valid employee email address.', 422);
    }
    return employeeAdminTransaction(static function (PDO $db) use ($id, $firstName, $lastName, $email): array {
        $identity = employeeIdentity($id, true);
        $db->prepare('UPDATE `identity` SET firstName = ?, lastName = ?, emailAddress = ?, dateUpdated = NOW() WHERE code = ?')
            ->execute([$firstName, $lastName, $email, $identity['code']]);
        return ['saved' => true];
    });
}

function writeEmployeeIdentities(PDO $db, array $rows, string $actor, ?string $sheet = null): int
{
    $insert = $db->prepare('INSERT INTO `identity` (identityId, firstName, middleName, lastName, emailAddress, createdBy)
        VALUES (?, ?, \'\', ?, ?, ?)');
    foreach ($rows as $record => $row) {
        $where = $sheet === null ? "Record $record" : "$sheet, row $record";
        $id = employeeAdminText($row, 'identityId', 20);
        $email = employeeAdminText($row, 'email', 50);
        if (strcasecmp($id, 'ftsi') === 0 || strcasecmp($id, 'so_admin') === 0 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError("$where: Enter an employee identity ID and a valid email address.", 422);
        }
        if (selectRows('SELECT code FROM `identity` WHERE identityId = ? FOR UPDATE', [$id])) {
            throw new ApiError("$where: Identity ID '$id' already exists.", 409);
        }
        $insert->execute([$id, employeeAdminText($row, 'firstName', 50), employeeAdminText($row, 'lastName', 50), $email, $actor]);
    }
    return count($rows);
}

function addEmployeeMovement(array $input): int
{
    return employeeAdminTransaction(static fn (PDO $db): int => writeEmployeeMovement($db, $input));
}

function employeeMovementCodes(): array
{
    return [
        'departmentCode' => ['department', 'departmentCode', 20],
        'positionCode' => ['position', 'positionCode', 20],
        'costCode' => ['costCenter', 'costCode', 20],
        'jobCategoryCode' => ['jobcategory', 'jobCategoryCode', 20],
        'laborCode' => ['labor', 'laborCode', 20],
        'locationCode' => ['location', 'locationCode', 50],
    ];
}

function writeEmployeeMovement(PDO $db, array $input, bool $workbook = false): int
{
    $id = employeeAdminText($input, 'identityId', 20);
    $date = employeeAdminText($input, 'dateEffective', 10);
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) {
        throw new ApiError('Enter a valid effective date in YYYY-MM-DD format.', 422);
    }
    $identity = employeeIdentity($id, true);
    $movement = latestEmployeeMovement($identity['code']);
    if ($workbook && selectRows('SELECT 1 FROM employeeMovement WHERE code = ? AND dateEffective = ? LIMIT 1',
        [$identity['code'], $date])) {
        throw new ApiError("Identity ID '$id' already has a movement dated $date.", 409);
    }
    if (!empty($movement['dateEffective']) && $date < $movement['dateEffective']) {
        throw new ApiError('The effective date must be on or after the latest movement.', 422);
    }
    $codes = [];
    foreach (employeeMovementCodes() as $field => [$table, $key, $limit]) {
        $value = employeeAdminText($input, $field, $limit);
        $filter = $table === 'labor' ? ' AND COALESCE(active, 1) = 1' : '';
        if (!selectRows("SELECT 1 FROM `$table` WHERE `$key` = ?$filter LIMIT 1 LOCK IN SHARE MODE", [$value])) {
            throw new ApiError($workbook ? "Unknown or inactive $field '$value'." : "Select an existing $field.", 422);
        }
        $codes[$field] = $value;
    }
    $line = (int) ($movement['lineId'] ?? 0) + 1;
    $db->prepare('INSERT INTO employeeMovement
        (code, lineId, departmentCode, positionCode, costCode, jobCategoryCode, laborCode, dateEffective)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$identity['code'], $line,
            $codes['departmentCode'], $codes['positionCode'], $codes['costCode'], $codes['jobCategoryCode'], $codes['laborCode'], $date]);
    $db->prepare('UPDATE `identity` SET location = ?, dateUpdated = NOW() WHERE code = ?')->execute([$codes['locationCode'], $identity['code']]);
    return $line;
}

function saveEmployeeMovementWorkbook(array $groups, string $actor): int
{
    return employeeAdminTransaction(static function (PDO $db) use ($groups, $actor): int {
        $identities = $groups['identity'] ?? [];
        $movements = $groups['movement'] ?? [];
        if ($identities !== []) {
            writeEmployeeIdentities($db, $identities, $actor, 'Employee Identities');
        }
        foreach ($movements as $record => $row) {
            try {
                writeEmployeeMovement($db, $row, true);
            } catch (ApiError $error) {
                $status = $error->getCode() === 404 ? 422 : $error->getCode();
                throw new ApiError("Employee Movement, row $record: " . $error->getMessage(), $status);
            }
        }
        return count($identities) + count($movements);
    });
}

function existingPayfactorUserRoles(): array
{
    $rows = selectRows("SELECT i.identityId, CONCAT_WS(' ', i.firstName, NULLIF(i.middleName, ''), i.lastName) AS fullName,
        COALESCE(NULLIF(d.departmentName, ''), m.departmentCode) AS departmentName,
        COALESCE(r.roleId, '') AS roleId, COALESCE(roles.name, r.roleId, 'Unassigned') AS roleName
        FROM identity i
        LEFT JOIN vw_rpt_max_employeemovement latest ON latest.code = i.code
        LEFT JOIN employeeMovement m ON m.code = i.code AND m.lineId = latest.lineId
        LEFT JOIN department d ON d.departmentCode = m.departmentCode
        LEFT JOIN rbpUserRoles r ON r.id = (SELECT MAX(a.id) FROM rbpUserRoles a WHERE a.code = i.code AND a.status = 1)
        LEFT JOIN rbpRoleMaster roles ON roles.code = r.roleId
        WHERE NULLIF(TRIM(i.identityId), '') IS NOT NULL AND EXISTS (
            SELECT 1 FROM users u WHERE u.identityid = i.identityId AND COALESCE(u.access_locked, 0) = 0
                AND u.pStatus NOT IN ('', '0', 'T') AND u.username NOT IN ('ftsi', 'so_admin'))
        ORDER BY fullName, i.identityId");
    return ['rows' => $rows, 'roles' => assignableEmployeeRoles()];
}

function assignableEmployeeRoles(): array
{
    return selectRows("SELECT code, name FROM rbpRoleMaster WHERE status = 1 AND code <> '100004' ORDER BY id");
}

function requireEmployeeRoleAdmin(string $actor): void
{
    $roles = procedureRows('sp_rbpUserRoles', [11, 0, 0, 0, 0, 0, $actor]);
    if ((int) ((end($roles) ?: [])['roleId'] ?? 0) !== 999999) {
        throw new ApiError('An active System Admin role is required to manage recruitment roles.', 403);
    }
}

function saveExistingPayfactorUserRole(array $input, string $actor): array
{
    $id = employeeAdminText($input, 'identityId', 20);
    $role = employeeAdminText($input, 'role', 10);
    $previousRole = $input['previousRole'] ?? null;
    if (!is_string($previousRole) || strlen($previousRole) > 10) {
        throw new ApiError('Reload the table and select a recruitment role.', 422);
    }
    if (strcasecmp($id, $actor) === 0) {
        throw new ApiError('Ask another System Admin to change your recruitment role.', 403);
    }
    return employeeAdminTransaction(static function (PDO $db) use ($id, $role, $previousRole, $actor): array {
        requireEmployeeRoleAdmin($actor);
        $identity = employeeIdentity($id, true);
        $code = (string) $identity['code'];
        if (!selectRows("SELECT username FROM users WHERE identityid = ? AND COALESCE(access_locked, 0) = 0
            AND pStatus NOT IN ('', '0', 'T') AND username NOT IN ('ftsi', 'so_admin') FOR UPDATE", [$id])) {
            throw new ApiError('This employee needs an active Payfactor account.', 409);
        }
        $movement = latestEmployeeMovement($code);
        if (empty($movement['departmentCode']) || empty($movement['positionCode'])) {
            throw new ApiError('Set the employee department and position in Payfactor first.', 422);
        }
        if (strlen($code) > 10) {
            throw new ApiError('This employee code does not fit the existing recruitment role table.', 422);
        }
        $roleName = employeeRoleName($role, $code);
        $current = selectRows('SELECT roleId FROM rbpUserRoles WHERE code = ? AND status = 1 ORDER BY id DESC FOR UPDATE', [$code]);
        if ((string) ($current[0]['roleId'] ?? '') !== $previousRole) {
            throw new ApiError('This role was changed. Refresh the table and try again.', 409);
        }
        replaceEmployeeRole($db, $code, $role, $actor, $current);
        return ['roleId' => $role, 'roleName' => $roleName];
    });
}

function employeeRoleName(string $role, string $employeeCode): string
{
    if ($role === '100004') {
        throw new ApiError('The Doc Staff role is retired. Choose an active recruitment role.', 422);
    }
    $row = selectRows('SELECT name FROM rbpRoleMaster WHERE code = ? AND status = 1 LIMIT 1 LOCK IN SHARE MODE', [$role])[0] ?? null;
    if ($row === null) {
        throw new ApiError('Choose an active recruitment role.', 422);
    }
    if ($role === '100003' && selectRows('SELECT id FROM rbpUserRoles WHERE roleId = ? AND status = 1 AND code <> ? LIMIT 1 FOR UPDATE',
        [$role, $employeeCode])) {
        throw new ApiError('An active Executive role is already assigned to another employee.', 409);
    }
    return (string) $row['name'];
}

function replaceEmployeeRole(PDO $db, string $employeeCode, string $role, string $actor, array $currentRoles): void
{
    if ($currentRoles === [['roleId' => $role]]) {
        return;
    }
    $db->prepare('UPDATE rbpUserRoles SET status = 0 WHERE code = ? AND status = 1')->execute([$employeeCode]);
    $db->prepare('INSERT INTO rbpUserRoles (code, roleId, createdBy) VALUES (?, ?, ?)')->execute([$employeeCode, $role, $actor]);
}

function saveEmployeeAccess(array $input, string $actor): array
{
    $id = employeeAdminText($input, 'identityId', 20);
    $username = employeeAdminText($input, 'username', 20);
    $role = $input['role'] ?? null;
    if (!is_string($role) || $role === '' || strlen($role) > 10 || preg_match('/^[a-zA-Z0-9_.-]{1,20}$/D', $username) !== 1
        || in_array(strtolower($username), ['ftsi', 'so_admin'], true)) {
        throw new ApiError('Choose a recruitment role and enter a valid employee username.', 422);
    }
    return employeeAdminTransaction(static function (PDO $db) use ($id, $username, $role, $actor): array {
        $identity = employeeIdentity($id, true);
        employeeRoleName($role, (string) $identity['code']);
        $movement = latestEmployeeMovement($identity['code']);
        if (empty($movement['departmentCode']) || empty($movement['positionCode'])) {
            throw new ApiError('Save an employee movement with a department and position before setting access.', 422);
        }
        if (strlen((string) $identity['code']) > 10) {
            throw new ApiError('This employee code does not fit the existing recruitment role table.', 422);
        }
        $login = selectRows('SELECT username, identityid, pStatus, access_locked FROM users
            WHERE username = ? OR identityid = ? FOR UPDATE', [$username, $id]);
        if (count($login) > 1 || ($login !== [] && (strcasecmp($login[0]['username'], $username) !== 0
            || strcasecmp((string) $login[0]['identityid'], $id) !== 0))) {
            throw new ApiError('Use the employee’s existing username or choose an unused username for a new account.', 409);
        }
        if ($login !== [] && ((int) $login[0]['access_locked'] !== 0 || !in_array($login[0]['pStatus'], ['D', 'E'], true))) {
            throw new ApiError('This Payfactor account is locked or inactive. Resolve its account status before assigning recruitment access.', 409);
        }
        $currentRoles = selectRows('SELECT roleId FROM rbpUserRoles WHERE code = ? AND status = 1 FOR UPDATE', [$identity['code']]);
        replaceEmployeeRole($db, (string) $identity['code'], $role, $actor, $currentRoles);
        if ($login !== []) {
            return ['created' => false];
        }
        $email = trim((string) ($identity['emailAddress'] ?? ''));
        if (strlen($email) > 50 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new ApiError('Set a valid employee email address before creating an account.', 422);
        }
        $password = bin2hex(random_bytes(12));
        $db->prepare("INSERT INTO users (identityid, username, password, usertype, pStatus, firstName, lastName, email, access_locked)
            VALUES (?, ?, ?, 'user', 'D', ?, ?, ?, 0)")
            ->execute([$id, $username, encodePayfactorPassword($password, $username), $identity['firstName'], $identity['lastName'], $email]);
        emailEmployeePassword($email, $username, $password, 'Your Payfactor account');
        return ['created' => true, 'username' => $username, 'email' => $email];
    });
}
