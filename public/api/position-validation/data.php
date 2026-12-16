<?php

declare(strict_types=1);

function requisitionPositions(string $mode, bool $includeDepartment = false): array
{
    if ($mode === 'integrated') {
        $department = $includeDepartment ? ', departmentCode AS familyCode' : '';
        return selectRows("SELECT DISTINCT positionCode AS code, positionName AS title$department
            FROM vw_rbp_pf_position_mapping
            WHERE NULLIF(TRIM(positionCode), '') IS NOT NULL
            ORDER BY title, code");
    }
    $columns = $includeDepartment ? 'code, title, familyCode' : 'code, title';
    return selectRows("SELECT DISTINCT $columns FROM positionMaster WHERE status = 1 ORDER BY title, code");
}

function validateRequisitionPosition(string $mode, string $code): void
{
    if ($mode === 'integrated') {
        $rows = selectRows('SELECT departmentCode, costCode, positionLevel
            FROM vw_rbp_pf_position_mapping WHERE positionCode = ?', [$code]);
        if ($rows === []) {
            throw new ApiError('This position does not exist in Payfactor Admin.', 422);
        }
        $labels = ['departmentCode' => 'department', 'costCode' => 'cost center', 'positionLevel' => 'position level'];
        $missing = array_keys($labels);
        foreach ($rows as $row) {
            $rowMissing = array_filter(array_keys($labels), static fn (string $field): bool =>
                in_array(trim((string) ($row[$field] ?? '')), ['', '0'], true));
            if ($rowMissing === []) {
                return;
            }
            if (count($rowMissing) < count($missing)) {
                $missing = $rowMissing;
            }
        }
        throw new ApiError('Complete the position mapping in Payfactor Admin. Missing from a single mapping: '
            . implode(', ', array_intersect_key($labels, array_flip($missing))) . '.', 422);
    }

    if (selectRows('SELECT 1 FROM positionMaster WHERE code = ? AND status = 1 LIMIT 1', [$code]) === []) {
        throw new ApiError('This position is not active in RBP Job Titles.', 422);
    }
}
