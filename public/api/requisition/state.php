<?php

declare(strict_types=1);

const REQUISITION_CANCELLED = 4;

function requisitionHiringCounts(array $groups): array
{
    if ($groups === []) {
        return [];
    }
    $placeholders = implode(', ', array_fill(0, count($groups), '?'));
    return array_column(selectRows("SELECT request.system_date, MAX(request.maxCount) AS openings,
        COUNT(DISTINCT movement.stId) AS hires
        FROM jobRequestMaster AS request
        LEFT JOIN sourcingTrackerMaster AS candidate ON candidate.jobReqId = request.id
        LEFT JOIN candidateMovement AS movement ON movement.stId = candidate.id
            AND movement.decisionCode = 'HIRED' AND movement.status = 1
        WHERE request.system_date IN ($placeholders)
        GROUP BY request.system_date HAVING SUM(request.status = 3) > 0", $groups), null, 'system_date');
}

function requisitionIsFilled(?array $counts): bool
{
    return $counts !== null && (int) $counts['openings'] > 0 && (int) $counts['hires'] >= (int) $counts['openings'];
}

function excludeFilledRequisitions(array $rows): array
{
    $requestIds = array_values(array_unique(array_column($rows, 'jobReqId')));
    if ($requestIds === []) {
        return $rows;
    }
    $placeholders = implode(', ', array_fill(0, count($requestIds), '?'));
    $groups = array_column(selectRows("SELECT id, system_date FROM jobRequestMaster WHERE id IN ($placeholders)",
        $requestIds), 'system_date', 'id');
    $capacity = requisitionHiringCounts(array_values(array_unique($groups)));
    return array_values(array_filter($rows, static fn (array $row): bool =>
        !requisitionIsFilled($capacity[$groups[$row['jobReqId'] ?? ''] ?? ''] ?? null)));
}

function withRequisitionStateLock(string $id, bool $byId, callable $action): array
{
    $group = $byId ? (selectRows('SELECT system_date FROM jobRequestMaster WHERE id = ?', [$id])[0]['system_date'] ?? null) : $id;
    $db = db();
    $db->beginTransaction();
    try {
        // The legacy procedures share one request timestamp across all recruiter rows.
        $rows = $group === null
            ? selectRows('SELECT * FROM jobRequestMaster WHERE id = ? FOR UPDATE', [$id])
            : selectRows('SELECT * FROM jobRequestMaster WHERE system_date = ? ORDER BY id FOR UPDATE', [$group]);
        $result = $action($rows);
        if ($db->inTransaction()) {
            $db->commit();
        }
        return $result;
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}
