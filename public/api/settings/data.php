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
        'setupDepartmentAndCostCenter' => ['departments', false],
        'setupdepartmentAndCostCenterDetails' => ['departments', true],
        'setupPositionAndLevels' => ['positions', false],
        'setupFamiliesDetails' => ['positions', true],
    ];
    [$section, $detail] = $routes[$route] ?? throw new ApiError('Settings page not found.', 404);
    $integrated = $mode === 'integrated';
    $id = $detail ? settingsId($input['id'] ?? $_GET['id'] ?? '') : '0';
    $mapping = in_array($section, ['departments', 'cost-centers', 'positions'], true);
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

    [$procedure, $length] = match ($section) {
        'employment' => ['sp_employmentMaster', 9],
        'work-mode' => ['sp_workmodeMaster', 7],
        'locations' => ['sp_locationMaster', 12],
        'cost-centers' => ['sp_costCenterMaster', 8],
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
    $record = $numericId === -1 ? (object) [] : (procedureRows($procedure, $params)[0] ?? null);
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
            'locationCode' => procedureRows('sp_locationMaster', array_fill(0, 12, 0)),
        ],
        default => [],
    };
    return ['record' => $record, 'options' => (object) $options];
}

function settingAuthorAccess(string $section, string $id, array $user): bool
{
    $table = match ($section) {
        'positions' => 'positionLvlMaster', 'employment' => 'employmentMaster', 'work-mode' => 'workmodeMaster',
        'locations' => 'locationMaster', 'cost-centers' => 'costCenterMaster',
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
        'cost-centers' => selectRows("SELECT DISTINCT costCode AS code, costName, departmentName FROM $view
                                      WHERE costCode IS NOT NULL ORDER BY departmentName, costName"),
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
    $code = $text('code', 10, true);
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
