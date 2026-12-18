<?php

declare(strict_types=1);

function settings(string $route, string $mode, array $user, string $method, array $input): array
{
    $actor = $user['id'];
    $routes = [
        'setuEmploymentTypes' => ['employment', false],
        'setuEmploymentTypeDetails' => ['employment', true],
        'setupWorkmode' => ['work-mode', false],
        'setupWorkmodeDetails' => ['work-mode', true],
        'setupLocations' => ['locations', false],
        'setupLocationDetails' => ['locations', true],
        'setupCostCenters' => ['cost-centers', false],
        'setupCostCentersDetails' => ['cost-centers', true],
        'setupBandReference' => ['bands', false],
        'setupBandReferenceDetails' => ['bands', true],
        'setupPostingChannelsList' => ['posting-channels', false],
        'setupPostingChannelDetails' => ['posting-channels', true],
        'setupDepartmentAndCostCenter' => ['departments', false],
        'setupdepartmentAndCostCenterDetails' => ['departments', true],
        'setupPositionAndLevels' => ['positions', false],
        'setupFamiliesDetails' => ['positions', true],
    ];
    [$section, $detail] = $routes[$route] ?? throw new ApiError('Settings page not found.', 404);
    $integrated = $mode === 'integrated';
    $id = $detail ? settingsId($input['id'] ?? $_GET['id'] ?? '') : '0';
    $mapping = in_array($section, ['departments', 'positions'], true);
    if ($method === 'POST') {
        if (!$detail || $section === 'departments' || ($integrated && $mapping)) {
            throw new ApiError('This setting is managed at its source.', 403);
        }
        if ($id !== '-1' && !settingAuthorAccess($section, $id, $user)) {
            throw new ApiError('Only the record author can make changes.', 403);
        }
        saveSetting($section, $id, $input, $actor);
        return ['saved' => true];
    }

    if ($integrated && $mapping) {
        return ['rows' => integratedSettings($section, $detail, $id), 'editable' => false];
    }
    if ($section === 'departments') {
        return [
            'rows' => $detail
                ? procedureRows('sp_costCenterMaster', [0, 0, 0, $id, 0, 0, 0, 0])
                : standaloneDepartmentRows(),
            'editable' => false,
        ];
    }
    if ($section === 'positions') {
        $rows = procedureRows('sp_familyMaster2', [0, $detail ? $id : '', 0, 0, 0, 0, $actor]);
        if (!$detail) {
            return ['rows' => array_map(static fn (array $row): array =>
                ['canEdit' => settingAuthorAccess('positions', (string) $row['code'], $user)] + $row, $rows), 'editable' => true];
        }
        if ($id !== '-1') {
            if (!settingAuthorAccess('positions', $id, $user)) {
                throw new ApiError('Only the record author can make changes.', 403);
            }
        }
        $record = $rows[0] ?? throw new ApiError('Position not found.', 404);
        if (trim((string) ($record['departmentCode'] ?? '')) === '0') {
            $record['departmentCode'] = '';
        }
        return [
            'record' => $record,
            'options' => [
                'departmentCode' => standaloneDepartmentRows(),
                'trackValue' => procedureRows('sp_familyTrack', [0]),
                'levels' => procedureRows('sp_pf_mapping_txt_and_value', [2]),
            ],
        ];
    }

    if ($section === 'posting-channels') {
        return postingChannelSettings($detail, $id, $user);
    }

    [$procedure, $length] = match ($section) {
        'employment' => ['sp_employmentMaster', 9],
        'work-mode' => ['sp_workmodeMaster', 7],
        'locations' => ['sp_locationMaster', 12],
        'cost-centers' => ['sp_costCenterMaster', 8],
        'bands' => ['sp_bandMaster', 9],
    };
    if (!$detail) {
        $rows = procedureRows($procedure, array_fill(0, $length, 0));
        return ['rows' => array_map(static fn (array $row): array =>
            ['canEdit' => settingAuthorAccess($section, (string) $row['id'], $user)] + $row, $rows), 'editable' => true];
    }
    $numericId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => -1, 'max_range' => 2147483647]]);
    if ($numericId === false || $numericId === 0) {
        throw new ApiError('Invalid setting ID.', 422);
    }
    $params = array_fill(0, $length, 0);
    $params[1] = $numericId;
    $record = $numericId === -1 ? (object) [] : (($section === 'bands'
        ? selectRows('SELECT id, code, name, `min`, mid, `max`, status FROM bandMaster WHERE id = ?', [$numericId])
        : procedureRows($procedure, $params))[0] ?? null);
    if ($record === null) {
        throw new ApiError('Setting not found.', 404);
    }
    if ($numericId !== -1 && !settingAuthorAccess($section, (string) $numericId, $user)) {
        throw new ApiError('Only the record author can make changes.', 403);
    }
    $options = match ($section) {
        'employment' => ['code' => procedureRows('sp_pf_mapping_txt_and_value', [3])],
        'locations' => [
            'code' => $integrated ? procedureRows('sp_pf_mapping_txt_and_value', [9]) : [],
            'workMode' => procedureRows('sp_workmodeMaster', array_fill(0, 7, 0)),
        ],
        'cost-centers' => [
            'code' => procedureRows('sp_pf_mapping_txt_and_value', [12]),
            'deptCode' => procedureRows('sp_rpb_department', [0, 0]),
            'locationCode' => $numericId === -1
                ? selectRows('SELECT DISTINCT code, location FROM locationMaster WHERE status = 1 ORDER BY location, code')
                : procedureRows('sp_locationMaster', array_fill(0, 12, 0)),
        ],
        default => [],
    };
    return ['record' => $record, 'options' => (object) $options];
}

function settingAuthorAccess(string $section, string $id, array $user): bool
{
    $table = match ($section) {
        'positions' => 'positionLvlMaster', 'employment' => 'employmentMaster', 'work-mode' => 'workmodeMaster',
        'locations' => 'locationMaster', 'cost-centers' => 'costCenterMaster', 'bands' => 'bandMaster',
        'posting-channels' => 'postChanelMaster',
    };
    $key = $section === 'positions' ? 'code' : 'id';
    static $authors = [];
    if (!isset($authors[$section])) {
        $authors[$section] = [];
        foreach (selectRows("SELECT $key AS recordKey, createdBy FROM $table") as $row) {
            $authors[$section][$row['recordKey']][] = $row['createdBy'];
        }
    }
    $owners = $authors[$section][$id] ?? [];
    if ($owners === []) {
        return $section === 'positions' && selectRows('SELECT 1 FROM position WHERE positionCode = ? LIMIT 1', [$id]) !== [];
    }
    foreach ($owners as $owner) {
        if (!isRecordAuthor($user, $owner)) {
            return false;
        }
    }
    return true;
}

function standaloneDepartmentRows(): array
{
    $mapped = array_column(procedureRows('sp_rpb_department', [1, 0]), null, 'departmentCode');
    $rows = [];
    foreach (selectRows('SELECT DISTINCT departmentCode, departmentName FROM department
        WHERE NULLIF(TRIM(departmentCode), \'\') IS NOT NULL ORDER BY departmentName, departmentCode') as $department) {
        $code = $department['departmentCode'];
        $rows[$code] = $mapped[$code] ?? $department + ['locations' => null, 'DefaultCC' => null];
    }
    return array_values($rows);
}

function settingsId(mixed $value): string
{
    if ((!is_string($value) && !is_int($value)) || $value === '' || strlen((string) $value) > 60) {
        throw new ApiError('Invalid setting ID.', 422);
    }
    return (string) $value;
}

function integratedSettings(string $section, bool $detail, string $id): array
{
    $view = 'vw_rbp_pf_position_mapping';
    return match ($section) {
        'departments' => $detail
            ? selectRows("SELECT DISTINCT costCode AS code, costName FROM $view
                          WHERE departmentCode = ? AND costCode IS NOT NULL ORDER BY costName", [$id])
            : selectRows("SELECT DISTINCT departmentCode, departmentName FROM $view ORDER BY departmentName"),
        'positions' => selectRows("SELECT DISTINCT positionCode AS code, positionName, departmentName,
                                          positionLevel AS levels FROM $view ORDER BY departmentName, positionName"),
    };
}

function payfactorSalaryDepartment(string $actor): string
{
    $roles = procedureRows('sp_rbpUserRoles', [11, 0, 0, 0, 0, 0, $actor]);
    $role = end($roles) ?: [];
    $department = trim((string) ($role['departmentCode'] ?? ''));
    if ((int) ($role['roleId'] ?? 0) !== 100001 || in_array($department, ['', '0'], true)) {
        throw new ApiError('An active Staff role with a department is required to manage salary bands.', 403);
    }
    return $department;
}

function settingText(array $values, string $key, int $max, bool $required = false): string
{
    $value = $values[$key] ?? '';
    $length = is_string($value) ? preg_match_all('/./us', $value) : false;
    if ($length === false || $length > $max || ($required && trim($value) === '')) {
        throw new ApiError('Check the required fields and field lengths.', 422);
    }
    return trim($value);
}

function settingChoice(array $values, string $key, array $options): string
{
    $value = $values[$key] ?? null;
    if (!in_array($value, $options, true)) {
        throw new ApiError('Select a valid value.', 422);
    }
    return $value;
}

function addCostCenterLocations(string $code, string $department, array $input, string $actor): void
{
    $locations = $input['locationCodes'] ?? [$input['locationCode'] ?? null];
    if (!is_array($locations) || !array_is_list($locations) || $locations === []
        || array_filter($locations, static fn ($location): bool => !is_string($location) || trim($location) === '')) {
        throw new ApiError('Select at least one available location.', 422);
    }
    $locations = array_values(array_unique($locations));
    $placeholders = implode(', ', array_fill(0, count($locations), '?'));
    $available = selectRows("SELECT DISTINCT code FROM locationMaster WHERE status = 1 AND code IN ($placeholders)", $locations);
    if (array_diff($locations, array_column($available, 'code')) !== []) {
        throw new ApiError('One or more selected locations are unavailable. Reload the form and try again.', 422);
    }
    $default = settingChoice($input, 'isDefault', ['0', '1']);
    $db = db();
    $lock = "CONCAT(SUBSTR(DATABASE(), 1, 40), ':rbp:cost-centers')";
    if ((int) $db->query("SELECT GET_LOCK($lock, 5)")->fetchColumn() !== 1) {
        throw new ApiError('Another cost center assignment is being saved. Try again shortly.', 409);
    }
    try {
        $existing = selectRows("SELECT locationCode FROM costCenterMaster WHERE code = ? AND deptCode = ?
            AND locationCode IN ($placeholders) LIMIT 1", [$code, $department, ...$locations]);
        if ($existing !== []) {
            throw new ApiError("This cost center is already assigned to location {$existing[0]['locationCode']} in this department.", 409);
        }
        $rows = implode(', ', array_fill(0, count($locations), '(?, ?, ?, ?, ?)'));
        $params = [];
        foreach ($locations as $location) {
            array_push($params, $code, $department, $location, $default, $actor);
        }
        $db->prepare("INSERT INTO costCenterMaster (code, deptCode, locationCode, isDefault, createdBy) VALUES $rows")
            ->execute($params);
    } finally {
        $db->query("SELECT RELEASE_LOCK($lock)")->closeCursor();
    }
}

const POSTING_CHANNEL_KITS = ['PDF', 'Snippet', 'UTM'];

function postingChannelSettings(bool $detail, string $id, array $user): array
{
    if (!$detail) {
        $rows = selectRows("SELECT id, code, chanel, defaultExpiry, postType, applyMethod,
            CASE WHEN status = 1 THEN 'Active' ELSE 'Inactive' END AS status FROM postChanelMaster ORDER BY id");
        return ['rows' => array_map(static fn (array $row): array =>
            ['canEdit' => settingAuthorAccess('posting-channels', (string) $row['id'], $user)] + $row, $rows), 'editable' => true];
    }
    if ($id === '-1') {
        return ['record' => (object) []];
    }
    $record = selectRows('SELECT id, code, chanel, defaultExpiry, postType, applyMethod, postingKits, status, createdBy
        FROM postChanelMaster WHERE id = ? LIMIT 1', [$id])[0] ?? null;
    if ($record === null) {
        throw new ApiError('Posting channel not found.', 404);
    }
    requireRecordAuthor($user, $record['createdBy']);
    $kits = json_decode($record['postingKits'], true);
    foreach (POSTING_CHANNEL_KITS as $kit) {
        $record[$kit] = is_array($kits) && in_array($kit, $kits, true) ? '1' : '0';
    }
    unset($record['postingKits'], $record['createdBy']);
    $record['postType'] ??= '';
    $record['applyMethod'] ??= '';
    return ['record' => $record];
}

function savePostingChannel(string $id, array $input, string $actor): void
{
    $code = settingText($input, 'code', 30, true);
    $name = settingText($input, 'chanel', 60, true);
    $expiryInput = $input['defaultExpiry'] ?? null;
    $expiry = is_string($expiryInput) ? filter_var($expiryInput, FILTER_VALIDATE_INT,
        ['options' => ['min_range' => 1, 'max_range' => 2147483647]]) : false;
    if ($expiry === false) {
        throw new ApiError('Enter a positive whole number of expiry days.', 422);
    }
    $type = settingChoice($input, 'postType', ['', 'Internal', 'Linked', 'Manual']);
    $application = settingChoice($input, 'applyMethod', ['', 'Internal', 'External']);
    $status = settingChoice($input, 'status', ['0', '1']);
    $kits = array_values(array_filter(POSTING_CHANNEL_KITS,
        static fn (string $kit): bool => settingChoice($input, $kit, ['0', '1']) === '1'));
    $values = [$name, $expiry, $type ?: null, $application ?: null, json_encode($kits, JSON_THROW_ON_ERROR), $status];

    $db = db();
    if ($id !== '-1') {
        $record = selectRows('SELECT code FROM postChanelMaster WHERE id = ? LIMIT 1', [$id])[0] ?? null;
        if ($record === null) {
            throw new ApiError('Posting channel not found.', 404);
        }
        if ($code !== $record['code']) {
            throw new ApiError('Posting channel codes are fixed after creation.', 422);
        }
        $db->prepare('UPDATE postChanelMaster SET chanel = ?, defaultExpiry = ?, postType = ?, applyMethod = ?,
            postingKits = ?, status = ? WHERE id = ? AND code = ?')->execute([...$values, $id, $code]);
        return;
    }

    $lock = "CONCAT(SUBSTR(DATABASE(), 1, 40), ':rbp:posting-channels')";
    if ((int) $db->query("SELECT GET_LOCK($lock, 5)")->fetchColumn() !== 1) {
        throw new ApiError('Another posting channel is being saved. Try again shortly.', 409);
    }
    try {
        if (selectRows('SELECT id FROM postChanelMaster WHERE code = ? LIMIT 1', [$code]) !== []) {
            throw new ApiError('This posting channel code is already in use.', 409);
        }
        $db->prepare('INSERT INTO postChanelMaster (code, chanel, defaultExpiry, postType, applyMethod, postingKits, status, createdBy)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$code, ...$values, $actor]);
    } finally {
        $db->query("SELECT RELEASE_LOCK($lock)")->closeCursor();
    }
}

function saveBandReference(string $id, string $code, array $input, string $actor): void
{
    $name = settingText($input, 'name', 20, true);
    $status = settingChoice($input, 'status', ['0', '1']);
    $amounts = [];
    foreach (['min' => 'Minimum', 'mid' => 'Midpoint', 'max' => 'Maximum'] as $field => $label) {
        $amount = $input[$field] ?? null;
        if (!is_string($amount) || !preg_match('/^(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:e[+-]?[0-9]+)?$/iD', $amount)
            || (float) $amount > 3.4028234663852886e38) {
            throw new ApiError("$label must be a valid nonnegative amount.", 422);
        }
        $amounts[] = (float) $amount;
    }
    [$minimum, $midpoint, $maximum] = $amounts;
    if ($minimum > $midpoint || $midpoint > $maximum) {
        throw new ApiError('Enter amounts in order from minimum to midpoint to maximum.', 422);
    }

    $db = db();
    if ($id !== '-1') {
        $record = selectRows('SELECT code FROM bandMaster WHERE id = ? LIMIT 1', [$id])[0] ?? null;
        if ($record === null) {
            throw new ApiError('This band is unavailable.', 404);
        }
        if ($code !== $record['code']) {
            throw new ApiError('Band codes are fixed after creation.', 422);
        }
        $db->prepare('UPDATE bandMaster SET name = ?, `min` = ?, mid = ?, `max` = ?, status = ?
            WHERE id = ? AND code = ?')->execute([$name, ...$amounts, $status, $id, $code]);
        return;
    }

    $lock = "CONCAT(SUBSTR(DATABASE(), 1, 40), ':rbp:bands')";
    if ((int) $db->query("SELECT GET_LOCK($lock, 5)")->fetchColumn() !== 1) {
        throw new ApiError('Another band is being saved. Try again shortly.', 409);
    }
    try {
        if (selectRows('SELECT id FROM bandMaster WHERE code = ? LIMIT 1', [$code]) !== []) {
            throw new ApiError('This band code is already in use.', 409);
        }
        $db->prepare('INSERT INTO bandMaster (code, name, `min`, mid, `max`, status, createdBy)
            VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$code, $name, ...$amounts, $status, $actor]);
    } finally {
        $db->query("SELECT RELEASE_LOCK($lock)")->closeCursor();
    }
}

function saveSetting(string $section, string $id, array $input, string $actor): void
{
    $text = static fn (string $key, int $max, bool $required = false): string =>
        settingText($input, $key, $max, $required);
    $flag = static fn (string $key): string => settingChoice($input, $key, ['0', '1']);
    $optional = static fn (string $key): string => settingChoice($input, $key, ['0', '1', '2']);

    if ($section === 'positions') {
        $levels = $input['levels'] ?? null;
        $allowed = array_map('strval', array_column(procedureRows('sp_pf_mapping_txt_and_value', [2]), 'jobCategoryCode'));
        if (!is_array($levels) || $levels === [] || !array_is_list($levels)
            || array_filter($levels, static fn ($level) => !in_array($level, $allowed, true))) {
            throw new ApiError('Select at least one available level.', 422);
        }
        $encoded = json_encode(array_values(array_unique($levels)), JSON_THROW_ON_ERROR);
        if (strlen($encoded) > 200) {
            throw new ApiError('The selected levels exceed the database limit.', 422);
        }
        procedureRows('sp_familyMaster2', [1, $id, $text('departmentCode', 10, true),
            $text('trackValue', 50, true), $id, $encoded, $actor], true);
        return;
    }

    if (!preg_match('/^(?:-1|[1-9][0-9]{0,9})$/D', $id) || (int) $id > 2147483647) {
        throw new ApiError('Invalid setting ID.', 422);
    }
    if ($section === 'posting-channels') {
        savePostingChannel($id, $input, $actor);
        return;
    }
    $code = $text('code', 10, true);
    if ($section === 'bands') {
        saveBandReference($id, $code, $input, $actor);
        return;
    }
    if ($section === 'cost-centers' && $id === '-1') {
        addCostCenterLocations($code, $text('deptCode', 30, true), $input, $actor);
        return;
    }
    [$procedure, $params] = match ($section) {
        'employment' => ['sp_employmentMaster', [$code, $text('description', 100),
            $optional('requiresEndDate'), $optional('benefits'), $flag('countsToPlan'), $flag('status')]],
        'work-mode' => ['sp_workmodeMaster', [$code, $text('type', 50, true), $text('description', 100), $flag('status')]],
        'locations' => ['sp_locationMaster', [$code, $text('location', 50, true), $text('region', 50),
            $text('country', 50), $text('city', 50), $text('timeZone', 20), $text('workMode', 20),
            $text('currency', 10, true), $flag('status')]],
        'cost-centers' => ['sp_costCenterMaster', [$code, $text('deptCode', 60, true),
            $text('locationCode', 60, true), $flag('isDefault'), 1]],
    };

    if ($section === 'locations' && (int) $id > 0) {
        // The installed procedure assigns the city to timeZone and ignores status on updates.
        $statement = db()->prepare('UPDATE locationMaster SET code = ?, location = ?, region = ?, country = ?,
            city = ?, timeZone = ?, workMode = ?, currency = ?, status = ? WHERE id = ?');
        $statement->execute([...$params, $id]);
        return;
    }
    if ($section === 'locations' && $params[8] === '0') {
        // This procedure always inserts using the default active status.
        $statement = db()->prepare('INSERT INTO locationMaster
            (code, location, region, country, city, timeZone, workMode, currency, status, createdBy)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([...$params, $actor]);
        return;
    }
    if ($section === 'employment' && (int) $id > 0) {
        // The employment routine omits status from its update.
        $statement = db()->prepare('UPDATE employmentMaster SET code = ?, description = ?,
            requiresEndDate = ?, benefits = ?, countsToPlan = ?, status = ? WHERE id = ?');
        $statement->execute([...$params, $id]);
        return;
    }
    if ($section === 'employment' && $params[5] === '0') {
        $statement = db()->prepare('INSERT INTO employmentMaster
            (code, description, requiresEndDate, benefits, countsToPlan, status, createdBy)
            VALUES (?, ?, ?, ?, ?, ?, ?)');
        $statement->execute([...$params, $actor]);
        return;
    }
    if ($section === 'work-mode' && (int) $id > 0) {
        // This routine also omits status from its update.
        $statement = db()->prepare('UPDATE workmodeMaster SET code = ?, type = ?, description = ?, status = ? WHERE id = ?');
        $statement->execute([...$params, $id]);
        return;
    }
    if ($section === 'work-mode' && $params[3] === '0') {
        $statement = db()->prepare('INSERT INTO workmodeMaster (code, type, description, status, createdBy) VALUES (?, ?, ?, ?, ?)');
        $statement->execute([...$params, $actor]);
        return;
    }
    procedureRows($procedure, [1, $id, ...$params, $actor], true);
}
