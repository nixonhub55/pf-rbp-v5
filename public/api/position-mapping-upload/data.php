<?php

declare(strict_types=1);

function positionMappingHeaders(string $mapping): array
{
    return match ($mapping) {
        'tracks' => ['positionCode', 'departmentCode', 'track', 'levelCode'],
        'titles' => ['jobTitleCode', 'title', 'departmentCode', 'levelCode', 'employmentTypeCode', 'costCenterId', 'salaryBandCode'],
    };
}

function positionMappingReferences(string $mapping): array
{
    $references = [
        'departmentCode' => selectRows('SELECT DISTINCT departmentCode AS code, departmentName AS label FROM department
            WHERE NULLIF(TRIM(departmentCode), \'\') IS NOT NULL ORDER BY label'),
        'levelCode' => selectRows('SELECT DISTINCT jobCategoryCode AS code, jobCategoryName AS label FROM jobcategory
            WHERE NULLIF(TRIM(jobCategoryCode), \'\') IS NOT NULL ORDER BY label'),
    ];
    if ($mapping === 'tracks') {
        $references['positionCode'] = selectRows('SELECT DISTINCT positionCode AS code, positionName AS label FROM position
            WHERE NULLIF(TRIM(positionCode), \'\') IS NOT NULL ORDER BY label');
        $references['track'] = [
            ['code' => 'IC', 'label' => 'IC'], ['code' => 'Mgr', 'label' => 'Mgr'], ['code' => 'Both', 'label' => 'Both'],
        ];
    } else {
        $references['levelCode'] = selectRows('SELECT DISTINCT p.jobCategoryCode AS code, j.jobCategoryName AS label,
            p.departmentCode FROM positionLvlMaster p JOIN jobcategory j ON j.jobCategoryCode = p.jobCategoryCode
            WHERE p.status = 1 ORDER BY p.departmentCode, j.jobCategoryName');
        $references['employmentTypeCode'] = selectRows('SELECT DISTINCT e.code, COALESCE(l.laborName, e.code) AS label
            FROM employmentMaster e LEFT JOIN labor l ON l.laborCode = e.code WHERE e.status = 1 ORDER BY label');
        $references['costCenterId'] = selectRows('SELECT c.id AS code, CONCAT(c.code, \' / \', c.locationCode) AS label,
            c.deptCode AS departmentCode FROM costCenterMaster c WHERE status = 1 ORDER BY c.deptCode, c.code, c.locationCode');
        $references['salaryBandCode'] = selectRows('SELECT code, name AS label FROM bandMaster WHERE status = 1 ORDER BY code');
    }
    return $references;
}

function readPositionMappingCsv(string $mapping, mixed $csv): array
{
    if (!is_string($csv) || $csv === '' || strlen($csv) > 262144 || !mb_check_encoding($csv, 'UTF-8')) {
        throw new ApiError('Choose a UTF-8 CSV file up to 256 KB.', 422);
    }
    $headers = positionMappingHeaders($mapping);
    $stream = fopen('php://temp', 'w+');
    try {
        fwrite($stream, str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv);
        rewind($stream);
        $actual = fgetcsv($stream, escape: '');
        if ($actual === false || array_map('trim', $actual) !== $headers) {
            throw new ApiError('The CSV headers must match the downloaded template.', 422);
        }
        $rows = [];
        $record = 1;
        while (($fields = fgetcsv($stream, escape: '')) !== false) {
            ++$record;
            if ($fields === [null]) {
                continue;
            }
            if (count($fields) !== count($headers) || count($rows) >= 500) {
                throw new ApiError("Check CSV record $record. Use the template columns and no more than 500 records.", 422);
            }
            $values = array_map('trim', $fields);
            if (in_array('', $values, true)) {
                throw new ApiError("CSV record $record has an empty field.", 422);
            }
            $rows[$record] = array_combine($headers, $values);
        }
    } finally {
        fclose($stream);
    }
    if ($rows === []) {
        throw new ApiError('The CSV contains no mappings.', 422);
    }
    return $rows;
}

function importPositionMappings(string $mapping, mixed $csv, array $user): array
{
    $actor = $user['id'];
    $rows = readPositionMappingCsv($mapping, $csv);
    $references = positionMappingReferences($mapping);
    $lookup = array_map(static fn (array $entries): array => array_column($entries, null, 'code'), $references);
    $departmentLevels = [];
    if ($mapping === 'titles') {
        foreach ($references['levelCode'] as $level) {
            $departmentLevels[$level['departmentCode']][$level['code']] = true;
        }
    }
    $limits = $mapping === 'tracks'
        ? ['positionCode' => 15, 'departmentCode' => 10, 'levelCode' => 15]
        : ['jobTitleCode' => 20, 'title' => 50, 'departmentCode' => 50, 'levelCode' => 10, 'employmentTypeCode' => 50,
            'costCenterId' => 10, 'salaryBandCode' => 20];
    foreach ($rows as $record => $row) {
        requireEditDepartment($user, $row['departmentCode']);
        foreach ($limits as $field => $max) {
            $length = preg_match_all('/./us', $row[$field]);
            if ($length === false || $length > $max) {
                throw new ApiError("CSV record $record exceeds the length for $field.", 422);
            }
        }
        foreach ($lookup as $field => $entries) {
            if (!isset($entries[$row[$field]])) {
                throw new ApiError("CSV record $record uses an unknown value for $field. Check the reference codes.", 422);
            }
        }
        if ($mapping === 'titles' && $lookup['costCenterId'][$row['costCenterId']]['departmentCode'] !== $row['departmentCode']) {
            throw new ApiError("CSV record $record uses a cost center from another department.", 422);
        }
        if ($mapping === 'titles' && !isset($departmentLevels[$row['departmentCode']][$row['levelCode']])) {
            throw new ApiError("CSV record $record uses a level that is not mapped to its department.", 422);
        }
    }

    // The legacy procedures commit per mapping. Use one transaction so a CSV is applied as a batch.
    $db = db();
    $lock = "CONCAT(DATABASE(), ':rbp:position-mapping-upload')";
    if ((int) $db->query("SELECT GET_LOCK($lock, 5)")->fetchColumn() !== 1) {
        throw new ApiError('Another position mapping upload is running. Try again shortly.', 409);
    }
    try {
        $db->beginTransaction();
        $added = $mapping === 'tracks' ? insertTrackMappings($rows, $actor) : insertTitleMappings($rows, $actor);
        $db->commit();
        return ['added' => $added, 'skipped' => count($rows) - $added];
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        $db->query("SELECT RELEASE_LOCK($lock)")->closeCursor();
    }
}

function insertTrackMappings(array $rows, string $actor): int
{
    $db = db();
    $family = $db->prepare('INSERT INTO familyMaster (familyCode, createdBy)
        SELECT ?, ? WHERE NOT EXISTS (SELECT 1 FROM familyMaster WHERE familyCode = ?)');
    $insert = $db->prepare('INSERT INTO positionLvlMaster (code, departmentCode, jobCategoryCode, track, createdBy)
        VALUES (?, ?, ?, ?, ?)');
    $added = 0;
    foreach ($rows as $record => $row) {
        $current = selectRows('SELECT departmentCode, jobCategoryCode, track, status
            FROM positionLvlMaster WHERE code = ? FOR UPDATE', [$row['positionCode']]);
        $exists = false;
        foreach ($current as $mapping) {
            if ($mapping['departmentCode'] !== $row['departmentCode'] || $mapping['track'] !== $row['track']) {
                throw new ApiError("CSV record $record conflicts with the position’s existing department or track.", 409);
            }
            if ($mapping['jobCategoryCode'] === $row['levelCode']) {
                if ((int) $mapping['status'] !== 1) {
                    throw new ApiError("CSV record $record matches an inactive position level.", 409);
                }
                $exists = true;
            }
        }
        if (!$exists) {
            $family->execute([$row['departmentCode'], $actor, $row['departmentCode']]);
            $insert->execute([$row['positionCode'], $row['departmentCode'], $row['levelCode'], $row['track'], $actor]);
            ++$added;
        }
    }
    return $added;
}

function insertTitleMappings(array $rows, string $actor): int
{
    $insert = db()->prepare('INSERT INTO positionMaster
        (code, title, familyCode, levelCode, empTypeCode, centerId, bandCode, createdBy) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
    $added = 0;
    foreach ($rows as $record => $row) {
        $key = [$row['jobTitleCode'], $row['departmentCode'], $row['levelCode'], $row['employmentTypeCode'], $row['costCenterId']];
        $matches = selectRows('SELECT title, bandCode, status FROM positionMaster WHERE code = ? AND familyCode = ?
            AND levelCode = ? AND empTypeCode = ? AND centerId = ? FOR UPDATE', $key);
        if ($matches !== []) {
            foreach ($matches as $current) {
                if ($current['title'] !== $row['title'] || $current['bandCode'] !== $row['salaryBandCode'] || (int) $current['status'] !== 1) {
                    throw new ApiError("CSV record $record conflicts with an existing job title mapping.", 409);
                }
            }
            continue;
        }
        $insert->execute([$row['jobTitleCode'], $row['title'], ...array_slice($key, 1), $row['salaryBandCode'], $actor]);
        ++$added;
    }
    return $added;
}
