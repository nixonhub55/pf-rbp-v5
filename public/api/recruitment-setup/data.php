<?php

declare(strict_types=1);

function recruitmentSetup(string $route, array $user, string $method, array $query, array $input, string $appMode): array
{
    $actor = $user['id'];
    $mode = $query['mode'] ?? '';
    if ($route === 'documentsList' && !in_array($mode, ['WLCMPCK', 'CNTOFFR', 'JBPSTNG'], true)) {
        throw new ApiError('Select a document type.', 422);
    }
    $forms = recruitmentSetupForms($route, $mode);
    $department = '';
    $load = static fn (array $form): array => setupRows($form, $actor, $department);
    if ($method === 'GET' && !isset($query['section'])) {
        $tabs = [];
        foreach ($forms as $key => $form) {
            $rows = $load($form);
            $mapping = $form['mapping'] ?? '';
            if ($mapping !== '') {
                $parent = $forms[$mapping === 'screening' ? 'questions' : 'scopeTracks'];
                $mapped = array_column($rows, null, 'code');
                $rows = array_map(static fn (array $row): array => isset($mapped[$row['code']])
                    ? $mapped[$row['code']] + $row : $row, $load($parent));
                if ($mapping === 'screening' && $appMode === 'integrated') {
                    $levels = array_column(selectRows("SELECT qAndACode, GROUP_CONCAT(DISTINCT val ORDER BY val SEPARATOR ', ') AS levels
                        FROM screeningQA_Mapping WHERE mapType = 'pflevel' AND status = 1 GROUP BY qAndACode"), 'levels', 'qAndACode');
                    foreach ($rows as &$row) {
                        $row['levels'] = $levels[$row['code']] ?? '';
                    }
                    unset($row);
                }
            }
            $extraColumns = match ($key) {
                'rules' => ['appliesTo' => 'Applies to', 'aprvrs' => 'Approvers', 'type' => 'Type'],
                'questionMapping', 'scopeMapping' => ['departments' => 'Departments', 'centers' => 'Cost centers',
                    'levels' => 'Levels'] + ($key === 'questionMapping' ? ['emptypes' => 'Employment types'] : []),
                'tasks' => ['task' => 'Task type'],
                'documents' => ['departmentName' => 'Department', 'IsDefault' => 'Default', 'createdBy' => 'Created by'],
                'forms' => ['counts' => 'Items'],
                'stages' => ['departmentName' => 'Department', 'type' => 'Type', 'duration' => 'Duration', 'mode' => 'Mode'],
                default => [],
            };
            $columns = ['code' => 'Code', 'name' => 'Name', 'description' => 'Description', 'status' => 'Status'] + $extraColumns;
            if ($key === 'documents') {
                unset($columns['code'], $columns['description'], $columns['status']);
            }
            $tabs[] = ['key' => $key, 'title' => $form['title'], 'columns' => $columns, 'add' => $mapping === '',
                'rows' => array_map(static function (array $row) use ($form, $user, $extraColumns): array {
                    $id = (string) (isset($form['mapping']) ? ($row['code'] ?? '') : ($row['id'] ?? ''));
                    if ($form['procedure'] === 'sp_approvalMatrix') {
                        $scope = static fn ($value, string $all): string => in_array((string) $value, ['', '0'], true) ? $all : (string) $value;
                        $row['appliesTo'] = $scope($row['deptCode'] ?? null, 'All departments') . ' / '
                            . $scope($row['centerCode'] ?? null, 'All cost centers');
                    }
                    return ['id' => $id, 'code' => $row['code'] ?? '', 'name' => $row['name'] ?? $row['rule'] ?? $row['taskName'] ?? '',
                        'description' => $row['description'] ?? $row['descriptions'] ?? $row['departmentName'] ?? '',
                        'status' => $row['status'] ?? '', 'canEdit' => $id !== '' && setupOwned($user, $form, $id)]
                        + (isset($form['document']) ? ['html' => class_exists(DOMDocument::class)
                            ? safeSetupDocument((string) ($row['htmlContent'] ?? '')) : ''] : [])
                        + array_map(static fn ($value): string => is_scalar($value)
                            ? trim(html_entity_decode(strip_tags(preg_replace('~<br\s*/?>~i', ', ', (string) $value)))) : '',
                            array_intersect_key($row, $extraColumns));
                }, $rows)];
        }
        return ['tabs' => $tabs];
    }
    $section = $query['section'] ?? '';
    $form = is_string($section) ? ($forms[$section] ?? null) : null;
    if ($form === null) {
        throw new ApiError('Select a setup section.', 404);
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? '';
    if (!is_string($id) || strlen($id) > 100 || in_array($id, ['0', '-1'], true)) {
        throw new ApiError('Invalid setup record.', 422);
    }
    $record = [];
    $canEdit = true;
    if ($id !== '') {
        $list = $load($form);
        if (isset($form['mapping'])) {
            $list = $load($forms[$form['mapping'] === 'screening' ? 'questions' : 'scopeTracks']);
        }
        $key = isset($form['mapping']) ? 'code' : 'id';
        foreach ($list as $row) {
            if ((string) ($row[$key] ?? '') !== $id) {
                continue;
            }
            $record = match ($form['mapping'] ?? '') {
                'screening' => $row,
                'track' => setupMappingRow($form, $id, $row),
                default => (setupRows($form, $actor, $department, $id)[0] ?? []) + $row,
            };
            break;
        }
        if ($record === []) {
            throw new ApiError('Setup record not found.', 404);
        }
        $canEdit = setupOwned($user, $form, $id);
        if ($method !== 'GET' && !$canEdit) {
            throw new ApiError('Only the record author can edit this record.', 403);
        }
    } elseif (isset($form['mapping'])) {
        throw new ApiError('Select a template before setting up its mapping.', 422);
    }
    if ($section === 'questionMapping') {
        return screeningMapping($id, $record, $actor, $method, $input, $appMode === 'integrated') + ['canEdit' => $canEdit];
    }
    $scopes = $record['scopeDepartments'] ?? [];
    if (isset($form['document'])) {
        $scopes = array_column(array_filter(setupArray($record['positions'] ?? []), 'is_array'), 'deptCode');
    }
    $scopes = array_values(array_unique(array_filter(array_map('strval', $scopes))));
    if (count($scopes) > 1) {
        throw new ApiError('This editor cannot save a template assigned to several departments.', 422);
    }
    $existingDepartment = (string) ($scopes[0] ?? recordDepartment($record) ?? '');
    $isRequisitionRule = $form['procedure'] === 'sp_approvalMatrix';
    $viewGlobalChecklist = $section === 'checklists' && !$canEdit && $existingDepartment === '0';
    $department = $existingDepartment === '0' && !$isRequisitionRule && !$viewGlobalChecklist ? '' : $existingDepartment;
    $hasDepartment = in_array('department', array_column($form['fields'], 'kind'), true);
    $selected = $method === 'POST' ? ($input['values']['department'] ?? '') : ($query['optionDepartment'] ?? $department);
    $departments = $hasDepartment ? setupDepartments() : [];
    if ($isRequisitionRule || $viewGlobalChecklist) {
        array_unshift($departments, ['value' => '0', 'label' => 'All departments']);
    }
    if ($hasDepartment && (!is_string($selected)
        || ($selected !== '' && !in_array($selected, array_column($departments, 'value'), true))
        || ($method === 'POST' && $selected === ''))) {
        throw new ApiError('Select an available department.', 422);
    }
    $user['department'] = $hasDepartment ? $selected : '';
    $checklistScope = null;
    if ($section === 'checklists') {
        $record['empTypes'] ??= '[]';
        $record['workModes'] ??= '[]';
        $checklistScope = $selected === '' || $appMode === 'integrated' ? [] :
            (array_column(procedureRows('sp_rpb_department', [1, 0]), null, 'departmentCode')[$selected] ?? []);
    }
    $options = setupOptions($form['fields'], $user, $checklistScope);
    if ($section === 'checklists' && $appMode === 'integrated' && !in_array($selected, ['', '0'], true)) {
        $scope = payfactorRecruitmentScopeOptions($selected);
        $options['centers'] = array_map(static fn (array $option): array =>
            ['value' => substr($option['value'], 3), 'label' => $option['label']], $scope['centers']);
        $options['levels'] = array_map(static fn (array $option): array =>
            ['value' => 'PF:' . $option['value'], 'label' => $option['label']], $scope['levels']);
        $options['employment'] = array_map(static fn (array $option): array =>
            ['value' => $option['value'], 'label' => $option['label']], $scope['workModes']);
        $options['workModes'] = selectRows('SELECT code AS value, type AS label
            FROM workmodeMaster WHERE status = 1 ORDER BY type, code');
    }
    if ($section === 'checklists' && $id !== '' && $department === $selected) {
        $saved = setupValues($form['fields'], $record, $department);
        foreach (['centers', 'levels', 'workModes', 'employment'] as $kind) {
            $missing = array_diff($saved[$kind], array_column($options[$kind], 'value'));
            foreach ($missing as $value) {
                $options[$kind][] = ['value' => $value, 'label' => $method === 'GET'
                    ? savedChecklistScopeLabel($kind, (string) $value) : $value];
            }
        }
    }
    if ($hasDepartment) {
        $options['department'] = $departments;
    }
    if ($section === 'tracks') {
        $matching = $appMode === 'integrated'
            ? payfactorRecruitmentScopeOptions($user['department'])
            : interviewTemplateOptions($user['department']);
        $options = array_replace($options, $matching);
        if ($method === 'POST') {
            $selectedCenters = $input['values']['centers'] ?? [];
            if (!is_array($selectedCenters) || $selectedCenters === []) {
                throw new ApiError('Select at least one cost center.', 422);
            }
            if (count($selectedCenters) !== 1) {
                throw new ApiError('Select exactly one cost center for this interview template.', 422);
            }
            foreach (['workModes', 'levels'] as $kind) {
                $options[$kind] = array_values(array_filter($matching[$kind], static fn (array $option): bool =>
                    array_intersect($option['centers'], array_filter($selectedCenters, 'is_string')) !== []));
                if (empty($input['values'][$kind])) {
                    throw new ApiError('Select a work mode and level for the selected cost centers.', 422);
                }
            }
        }
    }

    if ($method === 'GET') {
        $values = setupValues($form['fields'], $record, $department);
        if ($section === 'stages') {
            foreach ($options['interviewType'] as $option) {
                if (strcasecmp($option['value'], $values['type']) === 0) {
                    $values['type'] = $option['value'];
                    break;
                }
            }
        }
        if ($section === 'questions') {
            foreach ($values['questions'] as &$question) {
                $question['mode'] = screeningQuestionMode($question['mode'], $values['mode'], $question['ans'] !== []);
            }
            unset($question);
        }
        return ['title' => $form['title'], 'fields' => $form['fields'], 'optionDepartment' => $user['department'], 'canEdit' => $canEdit,
            'values' => $values, 'options' => $options];
    }
    $values = setupValidate($form['fields'], $input['values'] ?? null, $options, $user['department']);
    if ($section === 'questions') {
        if ($values['questions'] === []) {
            throw new ApiError('Add at least one screening question.', 422);
        }
        foreach ($values['questions'] as &$question) {
            if ($question['mode'] === 'FIDB') {
                $question['ans'] = [];
            } elseif ($question['ans'] === []) {
                throw new ApiError('Add at least one choice for every question.', 422);
            } else {
                $question['isNum'] = '0';
            }
        }
        unset($question);
    }
    setupSave($form, $id, $values, $user);
    return ['saved' => true];
}

function setupRows(array $form, string $actor, string $department, string $id = ''): array
{
    if ($id !== '' && $form['procedure'] === 'sp_interviewStages') {
        return selectRows('SELECT * FROM interviewStages WHERE id = ?', [$id]);
    }
    $params = array_fill(0, $form['count'], 0);
    $params[0] = $id !== '' ? ($form['detailMode'] ?? $form['readMode'] ?? 0) : ($form['readMode'] ?? 0);
    $params[1] = $id === '' ? 0 : $id;
    if (isset($form['document'])) {
        $params[2] = $form['document'];
        $params[3] = $department === '' ? 0 : $department;
    }
    if (!empty($form['readActor'])) {
        $params[count($params) - 1] = $actor;
    }
    return procedureRows($form['procedure'], $params);
}

function setupOwned(array $user, array $form, string $id): bool
{
    $mapping = $form['mapping'] ?? '';
    if ($mapping === 'screening') {
        // Route access is sufficient to configure shared screening-question mappings.
        return true;
    }
    $procedure = $form['procedure'];
    static $owners = [];
    if (!isset($owners[$procedure])) {
        $queries = match ($mapping) {
            'track' => ['SELECT interViewCode AS recordKey, createdBy FROM interviewTrackTempMasterDep WHERE status = 1'],
            default => ['SELECT id AS recordKey, createdBy FROM ' . substr($procedure, 3)],
        };
        $owners[$procedure] = [];
        foreach ($queries as $query) {
            foreach (selectRows($query) as $row) {
                $owners[$procedure][$row['recordKey']][] = $row['createdBy'];
            }
        }
    }
    $authors = $owners[$procedure][$id] ?? [];
    if ($authors === [] && $mapping === 'track') {
        $authors = array_column(selectRows('SELECT createdBy FROM interviewTrackTempMaster WHERE code = ?', [$id]), 'createdBy');
    }
    if ($authors === []) {
        return false;
    }
    foreach ($authors as $author) {
        if (!isRecordAuthor($user, $author)) {
            return false;
        }
    }
    return true;
}

function setupMappingRow(array $form, string $id, array $row): array
{
    $detail = procedureRows($form['procedure'], [0, 0, $id, 0, 0])[0] ?? [];
    foreach (['scopeDepartments' => 'currentDepartments', 'centerCodes' => 'currentCenters', 'levelCodes' => 'currentLevels'] as $key => $source) {
        $detail[$key] = setupArray($detail[$source] ?? []);
    }
    $detail['globalMapping'] = $detail['scopeDepartments'] === []
        && ($detail['centerCodes'] !== [] || $detail['levelCodes'] !== []);
    return $detail + $row;
}

function screeningMapping(string $id, array $record, string $actor, string $method, array $input, bool $integrated): array
{
    $fields = ['centers' => 'centerArray', 'level' => 'levelArray', 'empType' => 'empTypeArray'];
    $levelType = $integrated ? 'pflevel' : 'level';
    $types = ['centers' => 'center', 'level' => $levelType, 'empType' => 'emptype'];
    $departments = [];
    foreach ($integrated ? [] : procedureRows('sp_pf_mapping_txt_and_value', [15]) as $row) {
        $code = (string) $row['departmentCode'];
        $departments[$code] = ['code' => $code, 'name' => (string) $row['departmentName']];
        foreach ($fields as $key => $source) {
            $options = [];
            foreach (setupArray($row[$source] ?? []) as $option) {
                if (is_array($option) && isset($option['code'], $option['name'])) {
                    $options[(string) $option['code']] = ['value' => (string) $option['code'], 'label' => (string) $option['name']];
                }
            }
            $departments[$code][$key] = array_values($options);
        }
    }
    if ($integrated) {
        $employment = selectRows("SELECT e.code AS value, COALESCE(MAX(l.laborName), MAX(e.description), e.code) AS label
            FROM employmentMaster e LEFT JOIN labor l ON l.laborCode = e.code
            WHERE e.status = 1 GROUP BY e.code ORDER BY label");
        $departments = [];
        foreach (selectRows("SELECT DISTINCT departmentCode, departmentName, costCode, costName, positionLevel
            FROM vw_rbp_pf_position_mapping WHERE TRIM(departmentCode) NOT IN ('', '0')
            ORDER BY departmentName, costName, positionLevel") as $row) {
            $code = (string) $row['departmentCode'];
            $departments[$code] ??= ['code' => $code, 'name' => $row['departmentName'] ?: $code,
                'centers' => [], 'level' => [], 'empType' => $employment];
            $cost = trim((string) $row['costCode']);
            $level = trim((string) $row['positionLevel']);
            if (!in_array($cost, ['', '0'], true)) {
                $departments[$code]['centers'][$cost] = ['value' => $cost, 'label' => $row['costName'] ?: $cost];
            }
            if (!in_array($level, ['', '0'], true)) {
                $departments[$code]['level'][$level] = ['value' => $level, 'label' => "Payfactor level $level"];
            }
        }
        foreach ($departments as &$department) {
            $department['centers'] = array_values($department['centers']);
            $department['level'] = array_values($department['level']);
        }
        unset($department);
    }
    $mapping = [];
    $keys = array_flip($types);
    foreach (selectRows("SELECT deptCode, mapType, val FROM screeningQA_Mapping
        WHERE qAndACode = ? AND status = 1 AND mapType IN ('center', ?, 'emptype') ORDER BY id", [$id, $levelType]) as $row) {
        $code = (string) $row['deptCode'];
        if ($code === '') {
            continue;
        }
        $departments[$code] ??= ['code' => $code, 'name' => $code, 'centers' => [], 'level' => [], 'empType' => []];
        $mapping[$code] ??= ['department' => $code, 'centers' => [], 'level' => [], 'empType' => []];
        $key = $keys[$row['mapType']] ?? null;
        if ($key !== null && (string) $row['val'] !== '') {
            $value = (string) $row['val'];
            $mapping[$code][$key][] = $value;
            // Existing values can outlive a change to the department's option list.
            if (!in_array($value, array_column($departments[$code][$key], 'value'), true)) {
                $departments[$code][$key][] = ['value' => $value, 'label' => $value];
            }
        }
    }
    if ($method === 'GET') {
        return ['name' => (string) ($record['name'] ?? $id), 'departments' => array_values($departments), 'mapping' => array_values($mapping)];
    }
    $groups = $input['mapping'] ?? null;
    if (!is_array($groups) || !array_is_list($groups) || count($groups) > count($departments)) {
        throw new ApiError('Review the department mappings.', 422);
    }
    $payload = [];
    foreach ($groups as $group) {
        $code = $group['department'] ?? null;
        if (!is_string($code) || !isset($departments[$code]) || isset($payload[$code])) {
            throw new ApiError('Select valid departments for the mapping.', 422);
        }
        $payload[$code] = ['department' => $code];
        foreach ($fields as $key => $_) {
            $selected = $group[$key] ?? null;
            $allowed = [...array_column($departments[$code][$key], 'value'), ...($mapping[$code][$key] ?? [])];
            if (!is_array($selected) || !array_is_list($selected) || count($selected) > count($allowed)
                || array_filter($selected, static fn ($value): bool => !is_string($value) || !in_array($value, $allowed, true))) {
                throw new ApiError('Review the cost centers, levels, and employment types for each department.', 422);
            }
            $payload[$code][$key] = array_values(array_unique($selected));
        }
        if ($payload[$code]['centers'] === [] && $payload[$code]['level'] === [] && $payload[$code]['empType'] === []) {
            throw new ApiError('Select at least one cost center, level, or employment type for each selected department.', 422);
        }
    }
    // The legacy write procedure inserts zero IDs under NO_AUTO_VALUE_ON_ZERO.
    // Let MariaDB generate IDs while replacing the mapping in a single transaction.
    $db = db();
    $db->beginTransaction();
    try {
        if (selectRows('SELECT id FROM screeningQAMaster WHERE code = ? FOR UPDATE', [$id]) === []) {
            throw new ApiError('The question set no longer exists.', 404);
        }
        $db->prepare("DELETE FROM screeningQA_Mapping WHERE qAndACode = ? AND mapType IN ('center', ?, 'emptype')")
            ->execute([$id, $levelType]);
        $insert = $db->prepare('INSERT INTO screeningQA_Mapping (qAndACode, deptCode, val, mapType, createdBy)
            VALUES (?, ?, ?, ?, ?)');
        foreach ($payload as $group) {
            foreach ($types as $key => $type) {
                foreach ($group[$key] as $value) {
                    $insert->execute([$id, $group['department'], $value, $type, $actor]);
                }
            }
        }
        $db->commit();
    } catch (Throwable $failure) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $failure;
    }
    return ['saved' => true];
}

function setupArray(mixed $value): array
{
    if (is_array($value)) {
        return $value;
    }
    if (!is_string($value) || trim($value) === '') {
        return [];
    }
    $decoded = json_decode($value, true);
    return is_array($decoded) ? $decoded : array_values(array_filter(str_getcsv($value), static fn ($part): bool => $part !== ''));
}

function savedChecklistScopeLabel(string $kind, string $value): string
{
    $label = match ($kind) {
        'centers' => (ctype_digit($value) ? selectRows("SELECT CONCAT_WS(' · ', p.costName, l.location) AS label
            FROM costCenterMaster c LEFT JOIN costcenter p ON p.costCode = c.code
            LEFT JOIN locationMaster l ON l.code = c.locationCode WHERE c.id = ? LIMIT 1", [$value])
            : selectRows('SELECT costName AS label FROM costcenter WHERE costCode = ? LIMIT 1', [$value]))[0]['label'] ?? '',
        'levels' => str_starts_with($value, 'PF:') ? 'Payfactor level ' . substr($value, 3)
            : selectRows('SELECT jobCategoryName AS label FROM jobcategory WHERE jobCategoryCode = ? LIMIT 1',
                [preg_replace('/^\d+-/', '', $value)])[0]['label'] ?? '',
        'workModes' => selectRows('SELECT type AS label FROM workmodeMaster WHERE code = ? ORDER BY status DESC LIMIT 1',
            [$value])[0]['label'] ?? '',
        'employment' => selectRows('SELECT laborName AS label FROM labor WHERE laborCode = ? LIMIT 1', [$value])[0]['label'] ?? '',
    };
    return $label !== '' ? $label : $value;
}

function payfactorRecruitmentScopeOptions(string $department): array
{
    $centers = [];
    $levels = [];
    foreach (selectRows("SELECT DISTINCT costCode, costName, positionLevel
        FROM vw_rbp_pf_position_mapping
        WHERE departmentCode = ? AND TRIM(costCode) NOT IN ('', '0') AND TRIM(positionLevel) NOT IN ('', '0')
        ORDER BY costName, costCode, positionLevel", [$department]) as $row) {
        $center = 'PF:' . $row['costCode'];
        $level = (string) $row['positionLevel'];
        $centers[$center] = ['value' => $center, 'label' => $row['costName'] ?: $row['costCode']];
        $levels[$level] ??= ['value' => $level, 'label' => "Payfactor level $level", 'centers' => []];
        $levels[$level]['centers'][] = $center;
    }
    $employment = selectRows("SELECT e.code AS value, COALESCE(MAX(l.laborName), MAX(e.description), e.code) AS label
        FROM employmentMaster e LEFT JOIN labor l ON l.laborCode = e.code
        WHERE e.status = 1 GROUP BY e.code ORDER BY label");
    foreach ($employment as &$option) {
        $option['centers'] = array_keys($centers);
    }
    unset($option);
    return ['centers' => array_values($centers), 'workModes' => $employment, 'levels' => array_values($levels)];
}

function interviewTemplateOptions(string $department): array
{
    $options = ['centers' => [], 'workModes' => [], 'levels' => []];
    if ($department === '') {
        return $options;
    }
    // The existing track procedure stores location codes and employment codes in its center and work-mode arrays.
    $rows = selectRows('SELECT DISTINCT c.code AS centerCode, c.locationCode, l.location,
            COALESCE(w.type, l.workMode) AS workMode, p.empTypeCode, labor.laborName, p.levelCode, j.jobCategoryName
        FROM costCenterMaster c
        JOIN locationMaster l ON l.code = c.locationCode AND l.status = 1
        LEFT JOIN workmodeMaster w ON w.code = l.workMode AND w.status = 1
        LEFT JOIN positionMaster p ON p.centerId = c.id AND p.familyCode = c.deptCode AND p.status = 1
        LEFT JOIN labor ON labor.laborCode = p.empTypeCode
        LEFT JOIN jobcategory j ON j.jobCategoryCode = p.levelCode
        WHERE c.deptCode = ? AND c.status = 1 ORDER BY c.code, l.location', [$department]);
    foreach ($rows as $row) {
        $location = (string) $row['locationCode'];
        $options['centers'][$location]['value'] = $location;
        $options['centers'][$location]['names'][$row['centerCode']] = $row['centerCode'];
        $options['centers'][$location]['location'] = $row['location'];
        foreach (['workModes' => ['empTypeCode', 'laborName'], 'levels' => ['levelCode', 'jobCategoryName']] as $kind => [$key, $label]) {
            $value = (string) $row[$key];
            if ($value === '') {
                continue;
            }
            $options[$kind][$value]['value'] = $value;
            $options[$kind][$value]['label'] = $row[$label] ?: $value;
            $options[$kind][$value]['centers'][$location] = $location;
            if ($kind === 'workModes' && !empty($row['workMode'])) {
                $options[$kind][$value]['modes'][$row['workMode']] = $row['workMode'];
            }
        }
    }
    $options['centers'] = array_map(static fn (array $row): array => ['value' => $row['value'],
        'label' => implode(' / ', $row['names']) . " \u{00B7} " . $row['location']], $options['centers']);
    foreach (['workModes', 'levels'] as $kind) {
        $options[$kind] = array_map(static fn (array $row): array => ['value' => $row['value'],
            'label' => empty($row['modes']) ? $row['label'] : implode(' / ', $row['modes']) . " \u{00B7} " . $row['label'],
            'centers' => array_values($row['centers'])], $options[$kind]);
    }
    return array_map('array_values', $options);
}

function setupDepartments(): array
{
    return array_map(static fn (array $row): array => ['value' => (string) $row['code'], 'label' => $row['label']],
        selectRows("SELECT departmentCode AS code, MAX(departmentName) AS label FROM department
            WHERE NULLIF(TRIM(departmentCode), '') IS NOT NULL GROUP BY departmentCode ORDER BY label"));
}

function setupOptions(array $fields, array $user, ?array $checklistScope = null): array
{
    $actor = $user['id'];
    $department = (string) $user['department'];
    $kinds = [];
    foreach ($fields as $field) {
        $kinds[] = $field['kind'];
        $kinds = [...$kinds, ...array_column($field['children'], 'kind')];
    }
    $options = [];
    $map = static fn (int $mode): array => procedureRows('sp_pf_mapping_txt_and_value', [$mode]);
    foreach (array_unique($kinds) as $kind) {
        if ($department === '' && in_array($kind, ['center', 'centers', 'approver', 'stages', 'positions'], true)) {
            $options[$kind] = [];
            continue;
        }
        [$rows, $key, $label] = match ($kind) {
            'center', 'centers' => [procedureRows('sp_costCenterMaster', [0, 0, 0, $department, 0, 0, 0, 0]), 'code', 'costName'],
            'levels' => $checklistScope === null ? [$map(2), 'val', 'txt']
                : [setupArray($checklistScope['deptLevels'] ?? []), 'code', 'jobCategoryCode'],
            'employment' => $checklistScope === null ? [$map(3), 'val', 'txt']
                : [setupArray($checklistScope['deptEmpTypes'] ?? []), 'laborCode', 'laborName'],
            'workModes' => $checklistScope === null ? [$map(5), 'val', 'txt']
                : [setupArray($checklistScope['deptWorkMode'] ?? []), 'code', 'type'],
            'approvalMode' => [procedureRows('sp_approvalMode', [0, 0, 0, 0, 0]), 'code', 'type'],
            'approver' => [procedureRows('sp_rbpUserRoles', [10, 0, 0, $department, 0, 0, 0]), 'code', 'fullName'],
            'screenMode' => [procedureRows('sp_screeningQAModeMaster', [0]), 'code', 'mode'],
            'interviewRole', 'interviewType', 'interviewMode' => [procedureRows('sp_iterview_ddl_maps',
                [['interviewRole' => 0, 'interviewType' => 1, 'interviewMode' => 2][$kind], 0, 0, 0, 0, 0, $actor]), 'val', 'txt'],
            'scorecards' => [procedureRows('sp_scoreCardMaster', [0, 0, 0, 0, 0, 0, $actor]), 'code', 'name'],
            'stages' => [procedureRows('sp_interviewStages', [0, 0, 0, $department, 0, 0, 0, 0, 0, 0, 0, $actor]), 'code', 'name'],
            'taskCategory' => [procedureRows('sp_onboardingTaskLibraryMaster', [0, 0, 0, 0, 0, 0, $actor]), 'code', 'taskName'],
            'taskGroup', 'taskItems' => [procedureRows('sp_onboardingTaskLibraryDept', [0, 0, 0, 0, 0, 0, 0, 0, $actor]), 'code', 'taskName'],
            'positions' => [array_filter(procedureRows('sp_positionMaster', array_fill(0, 11, 0)),
                static fn (array $r): bool => (string) recordDepartment($r) === (string) $user['department']), 'code', 'title'],
            default => [[], '', ''],
        };
        $choices = [];
        foreach ($rows as $row) {
            if (isset($row[$key])) {
                $text = (string) ($row[$label] ?? $row[$key]);
                $role = $kind === 'approver' ? trim((string) ($row['roleName'] ?? '')) : '';
                $choices[(string) $row[$key]] = ['value' => (string) $row[$key],
                    'label' => $role !== '' ? "$text ($role)" : $text];
            }
            if ($kind === 'taskItems' && isset($row['code'])) {
                foreach (setupArray($row['jsonContent'] ?? []) as $item) {
                    $name = is_array($item) ? ($item['_name'] ?? $item['name'] ?? '') : $item;
                    if ($name !== '') {
                        $choices[$row['code'] . ':' . $name] = ['value' => (string) $name, 'label' => (string) $name,
                            'group' => (string) $row['code']];
                    }
                }
                unset($choices[$row['code']]);
            }
        }
        if ($key !== '') {
            $options[$kind] = array_values($choices);
        }
    }
    foreach ([
        'status' => ['1' => 'Active', '0' => 'Inactive'], 'owner' => ['Owner' => 'Owner', 'HR' => 'HR'],
        'questionType' => ['FLNTBLNK' => 'Fill in the blank', 'PCKSNGL' => 'Single answer', 'PCKMLTI' => 'Multiple answers'],
        'screenAnswer' => ['FIDB' => 'Fill in the blank', 'MLPLC' => 'Single answer', 'MLPLC2' => 'Multiple answers', 'DDL' => 'Dropdown'],
    ] as $kind => $choices) {
        if (in_array($kind, $kinds, true)) {
            $options[$kind] = array_map(static fn ($key, $label): array => ['value' => (string) $key, 'label' => $label],
                array_keys($choices), array_values($choices));
        }
    }
    if (in_array('html', $kinds, true) && class_exists(DOMDocument::class)) {
        $options['documentFields'] = array_values(array_map(static fn (array $row): array => [
            'value' => safeSetupDocument((string) $row['htmlElem']), 'label' => (string) $row['name'],
        ], array_filter(procedureRows('sp_templateFieldObjects', [0, 0, $actor]),
            static fn (array $row): bool => isset($row['htmlElem'], $row['name']))));
    }
    return $options;
}


function setupMulti(string $kind): bool
{
    return in_array($kind, ['centers', 'levels', 'employment', 'workModes', 'stages', 'scorecards', 'positions', 'taskItems', 'lines'], true);
}

function setupValues(array $fields, array $record, string $department): array
{
    $values = [];
    foreach ($fields as $field) {
        ['key' => $key, 'kind' => $kind, 'source' => $source] = $field;
        $current = $record[$source ?? $key] ?? $record[$key] ?? null;
        if ($kind === 'department') {
            $values[$key] = $department;
        } elseif ($kind === 'html') {
            $values[$key] = is_string($current) && $current !== '' ? safeSetupDocument($current) : '';
        } elseif ($kind === 'items') {
            $values[$key] = array_values(array_map(static fn (array $item): array =>
                setupValues($field['children'], $item, $department), array_filter(setupArray($current), 'is_array')));
        } elseif (setupMulti($kind)) {
            $list = setupArray($current);
            if ($kind === 'positions') {
                $list = [];
                foreach (setupArray($current) as $group) {
                    if (is_array($group) && (string) ($group['deptCode'] ?? '') === $department) {
                        $list = [...$list, ...setupArray($group['positions'] ?? [])];
                    }
                }
            }
            $values[$key] = array_values(array_filter(array_map(static fn ($item): string =>
                (string) (is_array($item) ? ($item['code'] ?? $item['positionCode'] ?? $item['val'] ?? $item['name'] ?? '') : $item),
                $list), static fn (string $value): bool => $value !== ''));
        } else {
            $values[$key] = is_scalar($current) ? (string) $current : match ($kind) {
                'status' => '1', 'flag', 'center' => '0', 'owner' => 'Owner', 'screenAnswer' => 'FIDB', default => '',
            };
        }
    }
    return $values;
}

function setupValidate(array $fields, mixed $input, array $options, string $department): array
{
    if (!is_array($input)) {
        throw new ApiError('Complete the setup form.', 422);
    }
    $values = [];
    foreach ($fields as $field) {
        ['key' => $key, 'kind' => $kind, 'label' => $label] = $field;
        $value = $input[$key] ?? null;
        $choices = $options[$kind] ?? null;
        if ($kind === 'taskItems') {
            $choices = array_filter($choices ?? [], static fn (array $option): bool => ($option['group'] ?? '') === ($input['code'] ?? ''));
        }
        $allowed = $choices === null ? null : array_column($choices, 'value');
        if ($kind === 'department') {
            $values[$key] = $department;
        } elseif ($kind === 'items') {
            if (!is_array($value) || !array_is_list($value) || count($value) > 150) {
                throw new ApiError("Review $label.", 422);
            }
            $values[$key] = array_map(static fn ($item): array =>
                setupValidate($field['children'], $item, $options, $department), $value);
            if (in_array('taskGroup', array_column($field['children'], 'kind'), true)) {
                $codes = array_column($values[$key], 'code');
                if (count($codes) !== count(array_unique($codes))) {
                    throw new ApiError('Select each task group only once per checklist.', 422);
                }
            }
            foreach ($field['children'] as $child) {
                if ($child['kind'] === 'approver') {
                    $codes = array_column($values[$key], $child['key']);
                    if (count($codes) !== count(array_unique($codes))) {
                        throw new ApiError('Select each approver only once per approval route.', 422);
                    }
                }
            }
        } elseif (setupMulti($kind)) {
            if (!is_array($value) || !array_is_list($value) || count($value) > 250
                || array_filter($value, static fn ($item): bool =>
                    !is_string($item) || strlen($item) > 500 || ($allowed !== null && !in_array($item, $allowed, true)))) {
                throw new ApiError("Review $label.", 422);
            }
            $values[$key] = array_values(array_unique($kind === 'lines' ? array_filter(array_map('trim', $value), 'strlen') : $value));
        } elseif (!is_string($value) || strlen($value) > ($kind === 'html' ? 200000 : 4000)
            || ($kind !== 'textarea' && trim($value) === '')
            || ($kind === 'number' && !preg_match('/^\d{1,6}$/D', $value))
            || ($kind === 'flag' && !in_array($value, ['0', '1'], true))
            || ($allowed !== null && !in_array($value, $allowed, true) && !($kind === 'center' && $value === '0'))) {
            throw new ApiError("Review $label.", 422);
        } else {
            $values[$key] = $value;
        }
    }
    return $values;
}

function setupSave(array $form, string $id, array $values, array $user): void
{
    $actor = $user['id'];
    $dept = (string) $user['department'];
    $json = static fn (array $value): string => json_encode($value, JSON_THROW_ON_ERROR);
    if ($form['procedure'] === 'sp_interviewStages' && $id !== '') {
        $stage = selectRows('SELECT code, type, createdBy FROM interviewStages WHERE id = ?', [$id])[0] ?? null;
        if ($stage === null) {
            throw new ApiError('Interview stage not found.', 404);
        }
        requireRecordAuthor($user, $stage['createdBy']);
        if ($values['code'] !== $stage['code']) {
            throw new ApiError('The interview stage code is fixed because interview templates can reference it.', 422);
        }
        $type = strcasecmp($stage['type'], $values['type']) === 0 ? $stage['type'] : $values['type'];
        db()->prepare('UPDATE interviewStages SET deptCode = ?, name = ?, type = ?, duration = ?,
            mode = ?, jsonRoles = ?, jsonScoreCard = ?, status = ? WHERE id = ? AND createdBy = ? AND code = ?')
            ->execute([$dept, $values['name'], $type, $values['duration'], $values['mode'],
                $values['role'], $json($values['scorecards']), $values['status'], $id, $stage['createdBy'], $stage['code']]);
        return;
    }
    $recordId = $id === '' ? (in_array($form['procedure'], ['sp_onboardingChecklistMaster', 'sp_onboardingTaskLibraryDept'], true) ? 0 : -1) : $id;
    if (isset($form['document'])) {
        $positions = procedureRows('sp_positionMaster', array_fill(0, 11, 0));
        $names = array_column(array_filter($positions, static fn (array $row): bool =>
            (string) recordDepartment($row) === (string) $user['department']), 'title', 'code');
        $assignments = array_map(static fn (string $code): array =>
            ['positionCode' => $code, 'positionName' => $names[$code] ?? $code], $values['positions']);
        $departmentName = selectRows('SELECT departmentName FROM department WHERE departmentCode = ? LIMIT 1', [$dept])[0]['departmentName'] ?? $dept;
        $content = safeSetupDocument($values['html']);
        if (trim($content) === '') {
            throw new ApiError('Add document content before saving.', 422);
        }
        $args = [1, $id === '' ? 0 : $id, $form['document'], 0,
            $json([['deptCode' => $dept, 'name' => $departmentName, 'positions' => $assignments]]),
            $values['name'], $content, 1, $actor];
    } elseif (($form['mapping'] ?? '') === 'track') {
        $args = [1, 0, $id, $json(['departments' => [$dept], 'centers' => $values['centers'], 'levels' => $values['levels']]), $actor];
    } else {
        if ($form['procedure'] === 'sp_interviewAssissments') {
            foreach ($values['questions'] as $index => &$question) {
                $question['no'] = $index + 1;
            }
            unset($question);
        }
        $args = [1, $recordId];
        foreach ($form['arguments'] as $argument) {
            $value = is_int($argument) ? $argument : $values[$argument];
            $args[] = is_array($value) ? $json($value) : $value;
        }
        $args[] = $actor;
    }
    procedureRows($form['procedure'], $args, true);
}

function safeSetupDocument(string $html, array $fields = []): string
{
    if (!class_exists(DOMDocument::class)) {
        throw new ApiError('The server needs PHP DOM to save document templates.', 503);
    }
    $doc = new DOMDocument();
    $doc->loadHTML('<!doctype html><html><head><meta charset="UTF-8"></head><body>' . $html . '</body></html>',
        LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $allowed = explode(' ', 'div span p br h1 h2 h3 h4 h5 h6 strong b em i u s sub sup ul ol li table thead tbody tr td th blockquote hr');
    $attributes = ['class', 'id', 'style', 'colspan', 'rowspan', 'align', 'data-code', 'data-field'];
    $body = $doc->getElementsByTagName('body')[0];
    foreach (iterator_to_array($body->getElementsByTagName('*')) as $element) {
        if (in_array($element->tagName, ['elem', 'label'], true) && $element->parentNode !== null) {
            // Older Laravel templates wrap editable blocks and fields in these elements.
            while ($element->firstChild !== null) {
                $element->parentNode->insertBefore($element->firstChild, $element);
            }
            $element->parentNode->removeChild($element);
            continue;
        }
        if ($element->tagName === 'span' && preg_match('/(?:^|\s)sClose(?:\s|$)/', $element->getAttribute('class'))) {
            $element->parentNode?->removeChild($element);
            continue;
        }
        if (!in_array($element->tagName, $allowed, true)) {
            $element->parentNode?->removeChild($element);
            continue;
        }
        foreach (iterator_to_array($element->attributes) as $attribute) {
            if (!in_array($attribute->name, $attributes, true)
                || ($attribute->name === 'style' && !preg_match('/^[a-z0-9\s:#.,%+;\x22\x27-]*$/iD', $attribute->value))) {
                $element->removeAttributeNode($attribute);
            }
        }
    }
    if ($fields !== []) {
        foreach ((new DOMXPath($doc))->query('.//text()', $body) as $text) {
            $text->nodeValue = preg_replace_callback('/\$[a-zA-Z_][a-zA-Z_0-9]*/',
                static fn (array $token): string => $fields[$token[0]] ?? $token[0], $text->nodeValue);
        }
    }
    $clean = '';
    foreach ($body->childNodes as $node) {
        $clean .= $doc->saveHTML($node);
    }
    return $clean;
}
