<?php

declare(strict_types=1);

require_once __DIR__ . '/../recruitment-mail.php';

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

function onboardingOfferRows(int $mode, array $user): array
{
    $role = (int) $user['role'];
    $regular = $role === 100004 ? [] : procedureRows('sp_offerPackageMaster', [$mode, ...array_fill(0, 13, 0), $user['id']]);
    if (!in_array($role, [100001, 100004], true)) {
        return $regular;
    }
    // Doc Staff are assigned on the requisition, independently of the recruiter who created the offer.
    $stage = match ($mode) {
        10 => "NOT EXISTS (SELECT 1 FROM candidateMovement m WHERE m.stId = offer.stId AND m.decisionCode = 'ONBRD')",
        13, 15 => 'EXISTS (SELECT 1 FROM vw_rbp_candidatemovementupdates m WHERE m.stId = offer.stId AND m.decisionCode = ?)',
        default => throw new LogicException('Unsupported onboarding queue.'),
    };
    $params = [$user['id']];
    if ($mode !== 10) {
        $params[] = $mode === 13 ? 'ONBRD' : 'HIRED';
    }
    $assigned = selectRows("SELECT offer.*, 1 AS isAssignedDocumentSpecialist FROM vw_rbp_offerPackageMaster AS offer
        JOIN sourcingTrackerMaster AS candidate ON candidate.id = offer.stId
        JOIN jobRequestMaster AS requisition ON requisition.id = candidate.jobReqId
        JOIN identity AS documentStaff ON documentStaff.code = requisition.docuCode
        WHERE documentStaff.identityId = ? AND offer.status = 1 AND $stage ORDER BY offer.id DESC, offer.lineId", $params);
    return [...$assigned, ...$regular];
}

function handoverOffers(int $mode, array $user): array
{
    $offers = [];
    foreach (onboardingOfferRows($mode, $user) as $row) {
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
        return ['name' => $checklist['name'], 'jsonContents' => $tasks['jsonContents'], 'offerId' => $scope['offerId']];
    }
    return [];
}

function canUpdateOnboardingTask(array $item, int $status, bool $assignedSpecialist): bool
{
    return (int) $item['isReq'] === 1 && (
        $item['owner'] === 'Owner' || ($item['owner'] === 'HR' && $assignedSpecialist && $status === 2)
    );
}

function onboardingGroupsWithLatestStatus(array $groups, array $responses): array
{
    $latest = [];
    foreach ($responses as $response) {
        $latest[$response['otlmCode']][$response['itemName']] ??= $response['statusCode'];
    }
    foreach ($groups as &$group) {
        $items = [];
        foreach ($group['items'] as $item) {
            $item['status'] = $latest[$group['code']][$item['name']] ?? $item['status'];
            $items[$item['name']] ??= $item;
        }
        $group['items'] = array_values($items);
    }
    return $groups;
}

function onboardingWelcomeTemplates(string $id, array $candidate, string $department, string $actor): array
{
    require_once __DIR__ . '/../recruitment-setup/data.php';
    $orientation = procedureRows('sp_startDateAndOrientation', [0, 0, $id, 0, 0, 0, 0, 0, 0, 0, 0, $actor])[0] ?? [];
    $startDate = (string) ($orientation['startDate'] ?? '');
    $startTime = (string) ($orientation['startTime'] ?? '');
    if ($startTime !== '') {
        $times = array_column(procedureRows('sp_time_picker', [0]), 'txt', 'val');
        $startTime = (string) ($times[$startTime] ?? $startTime);
    }
    $fields = [
        '$appFullname' => (string) $candidate['fullname'],
        '$position' => (string) $candidate['jobTitle'],
        '$deptName' => (string) ($orientation['departmentName'] ?? ''),
        '$location' => (string) ($orientation['location'] ?? ''),
        '$hmName' => (string) ($orientation['hmName'] ?? ''),
        '$startDate' => $startDate,
        '$startTime' => $startTime,
        '$today' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('M j, Y'),
    ];
    $placeholders = array_filter([
        '[Job Title]' => $fields['$position'],
        '[Start Date]' => $startDate,
        '[Start Time and Time Zone]' => $startTime === '' ? '' : $startTime . ' (Asia/Manila)',
        '[Office Address, Check-in Desk, or Meeting Link]' => $fields['$location'],
        '[Manager or Onboarding Contact]' => $fields['$hmName'],
    ], 'strlen');
    $escaped = array_map(static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
        $placeholders);
    $templates = procedureRows('sp_documentsMaster', [0, 0, 'WLCMPCK', $department, 0, 0, 0, 0, $actor]);
    return array_map(static fn (array $template): array => ['id' => (string) $template['id'], 'name' => $template['name'],
        'html' => safeSetupDocument(strtr((string) ($template['htmlContent'] ?? ''), $escaped), array_filter($fields, 'strlen'))],
        $templates);
}

function onboardingHandover(string $route, string $method, array $query, array $input, array $user): array
{
    $actor = $user['id'];
    $preOnboarding = $route === 'finalselectionofferhandOver';
    $candidates = [];
    $assignedSpecialists = [];
    $offers = handoverOffers($preOnboarding ? 10 : 13, $user);
    foreach ($offers as $id => $row) {
        $assignedSpecialists[$id] = $preOnboarding && !empty($row['isAssignedDocumentSpecialist']);
        $candidates[$id] = ['canEdit' => ($preOnboarding && ($assignedSpecialists[$id]
            || isRecordAuthor($user, $row['createdBy'] ?? null)))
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
    if ($method === 'GET' && ($query['view'] ?? '') === 'welcome-package') {
        if ($preOnboarding) {
            throw new ApiError('Welcome packages are available from the onboarding overview.', 403);
        }
        return ['templates' => onboardingWelcomeTemplates($id, $candidates[$id],
            (string) candidateDepartment($offers[$id], $actor), $actor)];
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
        if ($groups !== []) {
            $groups = onboardingGroupsWithLatestStatus($groups, selectRows(
                'SELECT otlmCode, itemName, statusCode FROM onboardingTaskResponse WHERE opId = ? ORDER BY id DESC',
                [$checklist['offerId']]
            ));
        }
        if ($readyBlockedReason === null && $requestGroup !== null
            && requisitionIsFilled(requisitionHiringCounts([$requestGroup])[$requestGroup] ?? null)) {
            $readyBlockedReason = $filledReason;
        }
        return ['candidate' => $candidates[$id], 'name' => $checklist['name'] ?? '', 'groups' => $groups,
            'editable' => $preOnboarding, 'canCompleteHrTasks' => $assignedSpecialists[$id],
            'readyBlockedReason' => $readyBlockedReason];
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
        $result = withRequisitionStateLock($requestGroup, false, static function () use ($requestGroup, $filledReason, $id, $actor): array {
            if (selectRows("SELECT 1 FROM candidateMovement WHERE stId = ? AND decisionCode = 'HIRED' AND status = 1 LIMIT 1", [$id]) !== []) {
                return ['changed' => false];
            }
            if (requisitionIsFilled(requisitionHiringCounts([$requestGroup])[$requestGroup] ?? null)) {
                throw new ApiError($filledReason, 409);
            }
            procedureRows('sp_candidateMovement', [10, 0, $id, 0, 0, 0, 0, 0, $actor], true);
            return ['changed' => true];
        });
        return $result['changed'] ? recruitmentApplicantUpdate($input, $id, 'You are ready for your first day',
            'Your onboarding preparation is complete. Please follow the start date and orientation instructions from your recruitment team.')
            : ['saved' => true];
    }
    if (!$preOnboarding) {
        throw new ApiError('This checklist is read-only.', 403);
    }
    if ($operation === 'ready') {
        procedureRows('sp_candidateMovement', [1, 0, $id, 'ONBRD', 'N/A', 0, 0, 0, $actor], true);
        return recruitmentApplicantUpdate($input, $id, 'Your onboarding is underway',
            'The recruitment team has started preparing your onboarding. We will be in touch with your start date and orientation details.');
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
                if ($item['name'] === $name && canUpdateOnboardingTask($item, $status, $assignedSpecialists[$id])) {
                    procedureRows('sp_onboardingTaskResponse', [1, 0, $id, $code, $name, $status, '', 1, $actor], true);
                    return ['saved' => true];
                }
            }
        }
    }
    throw new ApiError('Select an available onboarding checklist action.', 422);
}
