<?php

declare(strict_types=1);

const VALID_PAYFACTOR_SALARY_BAND = 'band.status = 1 AND band.min > 0
    AND band.mid >= band.min AND band.max >= band.mid';

function payfactorSalaryBands(): array
{
    $valid = VALID_PAYFACTOR_SALARY_BAND;
    $rows = selectRows("SELECT p.positionCode, p.departmentCode, MAX(p.positionName) AS positionName,
        MAX(p.departmentName) AS departmentName, mapping.bandId,
        band.code AS bandCode, band.name AS bandName, band.min, band.mid, band.max
        FROM vw_rbp_pf_position_mapping p
        LEFT JOIN rbpPayfactorPositionSalaryBand mapping
          ON mapping.positionCode = p.positionCode AND mapping.departmentCode = p.departmentCode
        LEFT JOIN bandMaster band ON band.id = mapping.bandId AND $valid
        WHERE TRIM(p.departmentCode) NOT IN ('', '0') AND NULLIF(TRIM(p.positionCode), '') IS NOT NULL
        GROUP BY p.positionCode, p.departmentCode, mapping.bandId, band.code, band.name, band.min, band.mid, band.max
        ORDER BY positionName, p.positionCode, p.departmentCode");
    $bands = selectRows("SELECT band.id, band.code, band.name, band.min, band.mid, band.max
        FROM bandMaster band WHERE $valid ORDER BY band.min, band.code");
    return ['rows' => $rows, 'bands' => $bands];
}

function payfactorRequisitionSalaryBand(string $position, string $department): ?array
{
    $valid = VALID_PAYFACTOR_SALARY_BAND;
    return selectRows("SELECT band.name, band.min, band.mid, band.max
        FROM rbpPayfactorPositionSalaryBand mapping
        JOIN bandMaster band ON band.id = mapping.bandId AND $valid
        WHERE mapping.positionCode = ? AND mapping.departmentCode = ?", [$position, $department])[0] ?? null;
}

function savePayfactorSalaryBand(array $input): array
{
    $code = settingText($input, 'positionCode', 20, true);
    $department = settingText($input, 'departmentCode', 30, true);
    if ($department === '0') {
        throw new ApiError('Select a Payfactor position with a department.', 422);
    }
    $bandId = filter_var($input['bandId'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($bandId === false) {
        throw new ApiError('Select a salary band from the Standalone catalog.', 422);
    }
    if (!array_key_exists('previousBandId', $input)
        || ($input['previousBandId'] !== null && !is_string($input['previousBandId']))) {
        throw new ApiError('Reload the position before saving its salary band.', 422);
    }

    $db = db();
    $db->beginTransaction();
    try {
        // Serialize mappings for this position, including the first assignment.
        $positions = selectRows('SELECT positionCode FROM position WHERE positionCode = ? AND positionDepartmentLink = ?
            FOR UPDATE', [$code, $department]);
        if ($positions === [] || !selectRows('SELECT 1 FROM vw_rbp_pf_position_mapping
            WHERE positionCode = ? AND departmentCode = ? LIMIT 1', [$code, $department])) {
            throw new ApiError('Payfactor position not found in the selected department.', 404);
        }
        if (count($positions) !== 1) {
            throw new ApiError('This position code matches multiple Payfactor records.', 409);
        }
        $code = $positions[0]['positionCode'];
        $valid = VALID_PAYFACTOR_SALARY_BAND;
        if (!selectRows("SELECT band.id FROM bandMaster band WHERE band.id = ? AND $valid LOCK IN SHARE MODE", [$bandId])) {
            throw new ApiError('Select an active salary band with a valid minimum, midpoint, and maximum.', 422);
        }
        $previous = selectRows('SELECT bandId FROM rbpPayfactorPositionSalaryBand
            WHERE positionCode = ? AND departmentCode = ? FOR UPDATE', [$code, $department])[0]['bandId'] ?? null;
        if (($previous === null ? null : (string) $previous) !== $input['previousBandId']) {
            throw new ApiError('The salary band mapping changed. Return to the list and open it again.', 409);
        }
        $db->prepare('INSERT INTO rbpPayfactorPositionSalaryBand (positionCode, departmentCode, bandId)
            VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE bandId = VALUES(bandId)')->execute([$code, $department, $bandId]);
        $db->commit();
        return ['saved' => true];
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}
