<?php

declare(strict_types=1);

final class ApiError extends RuntimeException {}

const PAYFACTOR_POSITION_SOURCE = 'RBP-PAYFACTOR';

const PLANNED_WORKSPACE_ROUTES = [
    'myApprovals', 'myCandidates', 'myCalendar', 'myMessages', 'myPolicies', 'mySettings',
    'setupCollateralLibraryComposer', 'handoverDocumentCollection', 'handoverTasksReminders',
];

function encodePayfactorPassword(string $password, string $username): string
{
    $encrypted = openssl_encrypt($password, 'AES-256-CBC', hash('sha256', $username), 0,
        substr(hash('sha256', 'p@yf@ct0rt34m2018'), 0, 16));
    if ($encrypted === false) {
        throw new ApiError('The Payfactor credential could not be processed.', 503);
    }
    return base64_encode($encrypted);
}

function screeningQuestionMode(string $questionMode, string $setMode, bool $hasChoices): string
{
    if (!$hasChoices) {
        return 'FIDB';
    }
    $choiceModes = ['MLPLC', 'MLPLC2', 'DDL'];
    if (in_array($questionMode, $choiceModes, true)) {
        return $questionMode;
    }
    $labels = ['single choice' => 'MLPLC', 'multiple choice' => 'MLPLC2',
        'drop down selection' => 'DDL', 'dropdown selection' => 'DDL'];
    $setMode = $labels[strtolower(trim($setMode))] ?? strtoupper(trim($setMode));
    return in_array($setMode, $choiceModes, true) ? $setMode : 'DDL';
}

function appConfig(string $key, string $default = ''): string
{
    static $file;
    if ($file === null) {
        $project = dirname(__DIR__, 2);
        $path = getenv('RBP_ENV_FILE');
        if ($path === false || $path === '') {
            $installation = dirname($project);
            if (is_dir($installation . '/rbp')) {
                $path = $installation . '/.env';
                if (!is_file($path)) {
                    throw new ApiError('The Payfactor database configuration file is missing.', 503);
                }
            } else {
                $path = $project . '/.env';
            }
        }
        $file = is_file($path) ? parse_ini_file($path, false, INI_SCANNER_RAW) : [];
    }

    $value = getenv($key);
    return $value !== false ? $value : ($file[$key] ?? $default);
}

function db(): PDO
{
    static $connection;
    if ($connection instanceof PDO) {
        return $connection;
    }

    $database = $_SESSION['kioskDatabase'] ?? appConfig('DB_DATABASE');
    if ($database === '' || appConfig('DB_USERNAME') === '') {
        throw new ApiError('Configure the React app database connection.', 503);
    }

    try {
        $connection = new PDO(
            sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
                appConfig('DB_HOST', '127.0.0.1'),
                (int) appConfig('DB_PORT', '3309'),
                $database
            ),
            appConfig('DB_USERNAME'),
            appConfig('DB_PASSWORD'),
            // This server returns MariaDB error 1615 for native prepared queries on its mapping view.
            [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => true]
        );
    } catch (PDOException $exception) {
        error_log('RBP database connection error: ' . $exception->getCode());
        throw new ApiError('The recruitment database is unavailable.', 503);
    }
    return $connection;
}

function selectRows(string $sql, array $params = []): array
{
    $statement = db()->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll();
}

function procedure(string $name, array $params): array
{
    $db = db();
    $db->exec('SET @num = NULL, @msg = NULL');
    $placeholders = implode(', ', array_fill(0, count($params), '?'));
    // Procedure identifiers come exclusively from server-owned handlers.
    $statement = $db->prepare("CALL {$name}(" . ($placeholders === '' ? '' : "$placeholders, ") . '@num, @msg)');
    $statement->execute($params);
    try {
        $rows = $statement->columnCount() ? $statement->fetchAll() : [];
        while ($statement->nextRowset()) {
            // Drain the call before selecting its output parameters.
        }
    } finally {
        $statement->closeCursor();
    }
    $output = $db->query('SELECT @num AS num, @msg AS msg')->fetch();
    return ['rows' => $rows, 'num' => (int) $output['num'], 'msg' => $output['msg']];
}

function procedureRows(string $name, array $params, bool $write = false): array
{
    $result = procedure($name, $params);
    if ($result['num'] !== 0) {
        if ($write && is_string($result['msg']) && !str_starts_with(ltrim($result['msg']), '{')) {
            throw new ApiError($result['msg'] ?: 'The changes could not be saved.', 422);
        }
        error_log('RBP procedure error in ' . $name);
        throw new ApiError($write ? 'The changes could not be saved.' : 'The records could not be loaded.', $write ? 422 : 500);
    }
    return $result['rows'];
}

function menuForRole(int $role, string $mode = 'standalone'): array
{
    $bundled = __DIR__ . '/navigation.php';
    $navigation = require (is_file($bundled) ? $bundled : dirname(__DIR__, 3) . '/config/navigation.php');
    $groups = [];
    $payfactorSetup = [
        'setuEmploymentTypes', 'setupWorkmode', 'setupLocations', 'setupCostCenters',
        'setupDepartmentAndCostCenter', 'setupJobTitlesAndPositionMaster',
    ];
    foreach ($navigation['menu_groups'] as $group) {
        $documentStaff = $role === 100004 && $group['label'] === 'Candidates';
        if (!$documentStaff && !in_array($role, $group['roles'], true)) {
            continue;
        }
        $items = [];
        foreach ($group['items'] as $item) {
            if (in_array($item['route'], PLANNED_WORKSPACE_ROUTES, true)) {
                continue;
            }
            if ($mode === 'standalone' && $item['route'] === 'setupJobUserRoles') {
                continue;
            }
            if ($mode === 'integrated' && in_array($item['route'], $payfactorSetup, true)) {
                continue;
            }
            if ($documentStaff ? $item['route'] === 'candidateDashboard' : in_array($role, $item['roles'] ?? $group['roles'], true)) {
                if ($mode === 'integrated' && $item['route'] === 'setupBandReference') {
                    $item['label'] = 'Salary Bands';
                    $item['route'] = 'setupPayfactorSalaryBands';
                }
                unset($item['roles']);
                $items[] = $item;
            }
        }
        if ($group['label'] === 'Settings' && $mode === 'standalone' && $role === 999999) {
            $items[] = ['label' => 'Employee Setup', 'route' => 'employeeSetup', 'icon' => 'bi-sliders'];
            $items[] = ['label' => 'Identity & Access', 'route' => 'identityAccess', 'icon' => 'bi-person-vcard'];
            $items[] = ['label' => 'Mailer Tester', 'route' => 'mailerTester', 'icon' => 'bi-envelope-check'];
        }
        if ($items !== []) {
            $groups[] = ['label' => $group['label'], 'icon' => $group['icon'], 'items' => $items];
        }
    }
    return $groups;
}

function requireRoute(array $user, string $route): void
{
    $aliases = [
        'setuEmploymentTypeDetails' => 'setuEmploymentTypes',
        'setupWorkmodeDetails' => 'setupWorkmode',
        'setupLocationDetails' => 'setupLocations',
        'setupCostCentersDetails' => 'setupCostCenters',
        'setupBandReferenceDetails' => 'setupBandReference',
        'setupPostingChannelDetails' => 'setupPostingChannelsList',
        'setupdepartmentAndCostCenterDetails' => 'setupDepartmentAndCostCenter',
        'setupFamiliesDetails' => 'setupPositionAndLevels',
    ];
    $route = $aliases[$route] ?? $route;
    foreach ($user['menu'] as $group) {
        foreach ($group['items'] as $item) {
            if (explode('?', $item['route'], 2)[0] === $route) {
                return;
            }
        }
    }
    throw new ApiError('You do not have access to this page.', 403);
}

function canEditDepartment(array $user, mixed $department): bool
{
    if ((int) $user['role'] === 999999) {
        return true;
    }
    $assigned = trim((string) ($user['department'] ?? ''));
    return $assigned !== '' && $assigned !== '0' && is_scalar($department)
        && strcasecmp($assigned, trim((string) $department)) === 0;
}

function requireEditDepartment(array $user, mixed $department): void
{
    if (!canEditDepartment($user, $department)) {
        throw new ApiError('Only members of this department can make changes.', 403);
    }
}

function recordDepartment(array $row): mixed
{
    return $row['departmentCode'] ?? $row['deptCode'] ?? $row['familyCode'] ?? null;
}

function candidateDepartment(array $row, string $actor): mixed
{
    $department = recordDepartment($row);
    if ($department !== null && trim((string) $department) !== '' && (string) $department !== '0') {
        return $department;
    }
    $id = $row['stId'] ?? null;
    if ($id === null) {
        return null;
    }
    static $departments = [];
    if (!array_key_exists($id, $departments)) {
        $details = procedureRows('sp_candidateMovement', [0, 0, $id, 0, 0, 0, 0, 0, $actor]);
        $departments[$id] = recordDepartment($details[0] ?? []);
    }
    return $departments[$id];
}

function isRecordAuthor(array $user, mixed $author): bool
{
    $id = trim((string) ($user['id'] ?? ''));
    return $id !== '' && $id !== '0' && is_scalar($author) && strcasecmp($id, trim((string) $author)) === 0;
}

function requireRecordAuthor(array $user, mixed $author): void
{
    if (!isRecordAuthor($user, $author)) {
        throw new ApiError('Only the record author can make changes.', 403);
    }
}
