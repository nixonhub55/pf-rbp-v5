<?php

declare(strict_types=1);

const JOB_TITLE_FIELDS = ['code', 'title', 'familyCode', 'levelCode', 'empTypeCode', 'centerId', 'bandCode'];
const JOB_TITLE_KEY = ['familyCode', 'levelCode', 'empTypeCode', 'centerId'];

function jobTitleForm(array $query, array $user): array
{
    $code = $query['code'] ?? '';
    if (!is_string($code) || preg_match_all('/./us', $code) > 20) {
        throw new ApiError('Choose a valid job title code.', 422);
    }
    $references = positionMappingReferences('titles');
    $references['departmentCode'] = array_map(static fn (array $row): array =>
        ['code' => $row['code'], 'label' => $row['family']], procedureRows('sp_familyMaster', array_fill(0, 6, 0)));
    $mappings = $code === '' ? [] : selectRows('SELECT code, title, familyCode, levelCode, empTypeCode, centerId, bandCode, createdBy
        FROM positionMaster WHERE code = ? AND status = 1 ORDER BY familyCode, levelCode, empTypeCode, centerId', [$code]);
    if ($code !== '' && $mappings === []) {
        throw new ApiError('This job title is no longer available.', 404);
    }
    $canEdit = true;
    foreach ($mappings as &$mapping) {
        $canEdit = $canEdit && isRecordAuthor($user, $mapping['createdBy']);
        unset($mapping['createdBy']);
    }
    return ['references' => $references, 'mappings' => $mappings, 'canEdit' => $canEdit];
}

function jobTitleValues(mixed $input, array $fields): array
{
    $limits = [20, 50, 50, 10, 50, 10, 20];
    $values = [];
    foreach ($fields as $field) {
        $value = is_array($input) ? ($input[$field] ?? '') : '';
        $length = is_string($value) ? preg_match_all('/./us', $value) : false;
        if ($length === false || $length > $limits[array_search($field, JOB_TITLE_FIELDS, true)] || trim($value) === '') {
            throw new ApiError('Complete the job title and mapping fields with valid values.', 422);
        }
        $values[$field] = trim($value);
    }
    return $values;
}

function saveJobTitle(array $input, array $user): array
{
    $actor = $user['id'];
    $operation = $input['operation'] ?? '';
    if (!in_array($operation, ['add', 'edit', 'delete'], true)) {
        throw new ApiError('Choose a job title action.', 422);
    }
    $data = jobTitleValues($input, $operation === 'delete' ? ['code'] : JOB_TITLE_FIELDS);
    $original = $operation === 'edit' ? jobTitleValues($input['original'] ?? null, JOB_TITLE_FIELDS) : [];
    if ($operation !== 'delete') {
        $references = jobTitleForm([], $user)['references'];
        foreach (['familyCode' => 'departmentCode', 'levelCode' => 'levelCode', 'empTypeCode' => 'employmentTypeCode',
            'centerId' => 'costCenterId', 'bandCode' => 'salaryBandCode'] as $field => $reference) {
            $unchanged = $operation === 'edit' && $data[$field] === $original[$field]
                && ($field !== 'levelCode' && $field !== 'centerId' || $data['familyCode'] === $original['familyCode']);
            $options = array_filter($references[$reference], static fn (array $option): bool =>
                !isset($option['departmentCode']) || (string) $option['departmentCode'] === $data['familyCode']);
            if (!$unchanged && !in_array($data[$field], array_map('strval', array_column($options, 'code')), true)) {
                throw new ApiError('Choose an available family, level, employment type, location and salary band.', 422);
            }
        }
    }
    $db = db();
    $lock = "CONCAT(DATABASE(), ':rbp:position-mapping-upload')";
    if ((int) $db->query("SELECT GET_LOCK($lock, 5)")->fetchColumn() !== 1) {
        throw new ApiError('Another position mapping change is running. Try again shortly.', 409);
    }
    try {
        foreach (selectRows('SELECT DISTINCT createdBy FROM positionMaster WHERE code = ? AND status = 1',
            [$data['code']]) as $mapping) {
            requireRecordAuthor($user, $mapping['createdBy']);
        }
        if ($operation === 'delete') {
            procedureRows('sp_positionMaster', [2, 0, $data['code'], ...array_fill(0, 7, 0), $actor], true);
        } elseif ($operation === 'add') {
            procedureRows('sp_positionMaster', [1, -1, ...array_values($data), 1, $actor], true);
        } else {
            updateJobTitleMapping($db, $data, $original);
        }
        return ['saved' => true];
    } finally {
        $db->query("SELECT RELEASE_LOCK($lock)")->closeCursor();
    }
}

function updateJobTitleMapping(PDO $db, array $data, array $original): void
{
    $key = static fn (array $row): array => [$row['code'], ...array_map(static fn (string $field): string => $row[$field], JOB_TITLE_KEY)];
    $where = 'code = ? AND familyCode = ? AND levelCode = ? AND empTypeCode = ? AND centerId = ?';
    $originalKey = $key($original);
    if ($data['code'] !== $original['code']) {
        throw new ApiError('The job title code cannot be changed.', 422);
    }
    $db->beginTransaction();
    try {
        $rows = selectRows("SELECT title, bandCode FROM positionMaster WHERE $where AND status = 1 FOR UPDATE", $originalKey);
        if (count($rows) !== 1 || (string) $rows[0]['title'] !== $original['title'] || (string) $rows[0]['bandCode'] !== $original['bandCode']) {
            throw new ApiError('This mapping changed or has duplicates. Reopen the job title before editing.', 409);
        }
        if ($key($data) !== $originalKey && selectRows("SELECT 1 FROM positionMaster WHERE $where FOR UPDATE", $key($data))) {
            throw new ApiError('A mapping with these selections already exists.', 409);
        }
        $db->prepare("UPDATE positionMaster SET familyCode = ?, levelCode = ?, empTypeCode = ?, centerId = ?, bandCode = ?
            WHERE $where AND status = 1")->execute([...array_slice(array_values($data), 2), ...$originalKey]);
        $db->prepare('UPDATE positionMaster SET title = ? WHERE code = ? AND status = 1')->execute([$data['title'], $data['code']]);
        $db->commit();
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}
