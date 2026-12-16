<?php

declare(strict_types=1);

require_once __DIR__ . '/../requisition/state.php';

function offerApprovalsResolved(array $approvers): bool
{
    $counteredBy = [];
    foreach ($approvers as $approver) {
        $response = (string) ($approver['responseCode'] ?? '');
        if ($response === '1') {
            continue;
        }
        if ($response !== '2' || empty($approver['identityId'])) {
            return false;
        }
        $counteredBy[] = (string) $approver['identityId'];
    }
    if ($counteredBy === []) {
        return $approvers !== [];
    }
    $declined = selectRows('SELECT createdBy FROM counterOfferMaster WHERE opId = ?
        GROUP BY createdBy HAVING SUM(status = 0) > 0 AND SUM(status = 1) = 0', [$approvers[0]['id']]);
    return array_diff($counteredBy, array_column($declined, 'createdBy')) === [];
}

function handoverOffers(int $mode, string $actor): array
{
    $offers = [];
    foreach (procedureRows('sp_offerPackageMaster', [$mode, ...array_fill(0, 13, 0), $actor]) as $row) {
        if ($row['aprvrRspnsCount'] == $row['aprvrCount'] && (string) ($row['offPckgResponseCode'] ?? '') === '1') {
            $offers[$row['stId']] ??= $row;
        }
    }
    return $offers;
}

function onboardingChecklistForCandidate(string $id): array
{
    $scope = selectRows('SELECT offer.id AS offerId, COALESCE(position.familyCode, request.departmentCode) AS departmentCode, request.centerId,
        request.centerCode, request.jobcategoryCode, request.wmCode, request.empTypeCode,
        position.levelCode AS payfactorLevel
        FROM sourcingtrackermaster AS candidate
        JOIN vw_rbp_source_tracker AS request ON request.jobReqId = candidate.jobReqId
        JOIN offerPackageMaster AS offer ON offer.stId = candidate.id AND offer.status = 1
        LEFT JOIN positionMaster AS position ON position.code = request.code
            AND position.centerId = request.centerId AND position.empTypeCode = request.empTypeCode
            AND position.createdBy = ?
        WHERE candidate.id = ? LIMIT 1', [PAYFACTOR_POSITION_SOURCE, $id])[0] ?? null;
    if ($scope === null) {
        return [];
    }
    $department = (string) $scope['departmentCode'];
    $checklists = selectRows("SELECT name, centerCodes, levelCodes, workModes, empTypes, jsonContents
        FROM onboardingChecklistMaster WHERE status = 1 AND deptCode IN (?, '0')
        ORDER BY (deptCode = ?) DESC, id", [$department, $department]);
    $codes = static function (mixed $value): array {
        $decoded = json_decode((string) $value, true);
        return is_array($decoded) ? array_map('strval', array_filter($decoded, 'is_scalar')) : [];
    };
    $centers = array_filter([(string) $scope['centerId'], (string) $scope['centerCode']], 'strlen');
    $level = $scope['payfactorLevel'] === null
        ? (string) $scope['jobcategoryCode']
        : 'PF:' . $scope['payfactorLevel'];
    foreach ($checklists as $checklist) {
        // Legacy levels prefix the full category code with a numeric mapping ID.
        $levels = preg_replace('/^\d+-/', '', $codes($checklist['levelCodes']));
        if (array_intersect($centers, $codes($checklist['centerCodes'])) === []
            || !in_array($level, $levels, true)
            || !in_array((string) $scope['wmCode'], $codes($checklist['empTypes']), true)
            || !in_array((string) $scope['empTypeCode'], $codes($checklist['workModes']), true)) {
            continue;
        }
        $tasks = selectRows("SELECT COALESCE(f_rbp_onboardingTaskLibraryDeptRow(?, ?), '[]') AS jsonContents",
            [$checklist['jsonContents'], $scope['offerId']])[0];
        return ['name' => $checklist['name'], 'jsonContents' => $tasks['jsonContents']];
    }
    return [];
}

function onboardingHandover(string $route, string $method, array $query, array $input, array $user): array
{
    $actor = $user['id'];
    $preOnboarding = $route === 'finalselectionofferhandOver';
    $candidates = [];
    foreach (handoverOffers($preOnboarding ? 10 : 13, $actor) as $id => $row) {
        $candidates[$id] = ['canEdit' => ($preOnboarding && isRecordAuthor($user, $row['createdBy'] ?? null))
            || canEditDepartment($user, candidateDepartment($row, $actor))] + array_intersect_key($row,
            array_flip(['stId', 'fullname', 'jobTitle', 'source', 'recruiter', 'offPckgResponseCode']));
    }
    if ($method === 'GET' && !isset($query['id'])) {
        $hired = $preOnboarding ? [] : procedureRows('sp_offerPackageMaster', [15, ...array_fill(0, 13, 0), $actor]);
        $hiredByCandidate = [];
        foreach ($hired as $row) {
            if ($row['aprvrRspnsCount'] == $row['aprvrCount'] && (string) $row['offPckgResponseCode'] === '1') {
                $hiredByCandidate[$row['stId']] ??= array_intersect_key($row,
                    array_flip(['fullname', 'jobTitle', 'source', 'recruiter', 'offPckgResponseCode']));
            }
        }
        return ['candidates' => array_values($candidates), 'hired' => array_values($hiredByCandidate)];
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    if (!is_string($id) || !isset($candidates[$id])) {
        throw new ApiError('This candidate is no longer in the handover queue.', 404);
    }
    if (!$candidates[$id]['canEdit']) {
        throw new ApiError('Only members of this department can make changes.', 403);
    }
    $checklist = onboardingChecklistForCandidate($id);
    $groups = json_decode($checklist['jsonContents'] ?? '[]', true, 32, JSON_THROW_ON_ERROR);
    $readyBlockedReason = null;
    $requestGroup = $preOnboarding ? null : (selectRows('SELECT request.system_date
        FROM sourcingTrackerMaster AS candidate JOIN jobRequestMaster AS request ON request.id = candidate.jobReqId
        WHERE candidate.id = ?', [$id])[0]['system_date'] ?? null);
    $filledReason = 'All openings for this requisition are filled. Reopen it from the Done tab to hire another candidate.';
    if (!$preOnboarding && selectRows('SELECT 1 FROM startDateAndOrientation
        WHERE stId = ? AND isStarted = 1 AND status = 1 LIMIT 1', [$id]) === []) {
        $readyBlockedReason = 'Complete orientation and confirm the start date before marking this candidate ready for Day 1.';
    }
    if ($method === 'GET') {
        if ($readyBlockedReason === null && $requestGroup !== null
            && requisitionIsFilled(requisitionHiringCounts([$requestGroup])[$requestGroup] ?? null)) {
            $readyBlockedReason = $filledReason;
        }
        return ['candidate' => $candidates[$id], 'name' => $checklist['name'] ?? '', 'groups' => $groups,
            'editable' => $preOnboarding, 'readyBlockedReason' => $readyBlockedReason];
    }
    if ($groups === []) {
        throw new ApiError('Configure the onboarding checklist for this position first.', 422);
    }
    $operation = $input['operation'] ?? '';
    if (!$preOnboarding && $operation === 'ready') {
        if ($readyBlockedReason !== null) {
            throw new ApiError($readyBlockedReason, 409);
        }
        if ($requestGroup === null) {
            throw new ApiError('The candidate’s requisition is unavailable.', 409);
        }
        return withRequisitionStateLock($requestGroup, false, static function () use ($requestGroup, $filledReason, $id, $actor): array {
            if (selectRows("SELECT 1 FROM candidateMovement WHERE stId = ? AND decisionCode = 'HIRED' AND status = 1 LIMIT 1", [$id]) !== []) {
                return ['saved' => true];
            }
            if (requisitionIsFilled(requisitionHiringCounts([$requestGroup])[$requestGroup] ?? null)) {
                throw new ApiError($filledReason, 409);
            }
            procedureRows('sp_candidateMovement', [10, 0, $id, 0, 0, 0, 0, 0, $actor], true);
            return ['saved' => true];
        });
    }
    if (!$preOnboarding) {
        throw new ApiError('This checklist is read-only.', 403);
    }
    if ($operation === 'ready') {
        procedureRows('sp_candidateMovement', [1, 0, $id, 'ONBRD', 'N/A', 0, 0, 0, $actor], true);
        return ['saved' => true];
    }
    $code = $input['code'] ?? null;
    $name = $input['name'] ?? null;
    $status = $input['status'] ?? null;
    if ($operation === 'status' && is_string($code) && is_string($name) && in_array($status, [0, 1, 2], true)) {
        foreach ($groups as $group) {
            if ((string) $group['code'] !== $code) {
                continue;
            }
            foreach ($group['items'] as $item) {
                if ($item['name'] === $name && $item['owner'] === 'Owner' && (int) $item['isReq'] === 1) {
                    procedureRows('sp_onboardingTaskResponse', [1, 0, $id, $code, $name, $status, '', 1, $actor], true);
                    return ['saved' => true];
                }
            }
        }
    }
    throw new ApiError('Select an available onboarding checklist action.', 422);
}
