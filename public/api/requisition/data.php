<?php

declare(strict_types=1);

require_once __DIR__ . '/../recruitment-mail.php';

function requisitionValue(array $input, string $key, int $max = 80): string
{
    $value = $input[$key] ?? '';
    if (!is_string($value) || trim($value) === '' || strlen($value) > $max) {
        throw new ApiError('Complete the requisition fields and try again.', 422);
    }
    return trim($value);
}

function requisitionOptions(array $rows, string $value, string $label): array
{
    return array_map(static fn (array $row): array => [
        'value' => (string) $row[$value], 'label' => (string) $row[$label],
    ], $rows);
}

function requisitionPositionOptions(string $position, string $mode): array
{
    validateRequisitionPosition($mode, $position);
    if ($mode === 'integrated') {
        return payfactorRequisitionPositionOptions($position);
    }
    $positions = procedureRows('sp_positionMaster', array_fill(0, 11, 0));
    $rows = array_values(array_filter($positions, static fn (array $row): bool => (string) $row['code'] === $position));
    $row = $rows[0] ?? [];
    if (!requisitionHasInterviewTemplate($position)) {
        throw new ApiError('No active interview template matches this position department, location, employment type, and level.', 422);
    }
    return [
        'family' => $row['familyCode'] ?? '',
        'department' => $row['departmentName'] ?? '',
        'employment' => requisitionOptions(procedureRows('sp_jobPositionRows', [0, 0, $position]), 'code', 'laborName'),
        'locations' => array_map(static fn (array $item): array => [
            'value' => (string) $item['id'], 'label' => $item['location'] . ' - ' . $item['costName'],
        ], procedureRows('sp_jobPositionRows', [1, 0, $position])),
        'managers' => requisitionOptions(procedureRows('sp_rbpUserRoles', [-1, 0, 0, $row['familyCode'], 0, 0, 0]), 'code', 'fullName'),
    ];
}

function payfactorRequisitionPositionOptions(string $position): array
{
    $assignments = selectRows("SELECT DISTINCT positionCode, positionName, departmentCode, departmentName,
        costCode, costName, positionLevel
        FROM vw_rbp_pf_position_mapping
        WHERE positionCode = ?
          AND TRIM(departmentCode) NOT IN ('', '0')
          AND TRIM(costCode) NOT IN ('', '0')
          AND TRIM(positionLevel) NOT IN ('', '0')
        ORDER BY departmentCode, costName, costCode", [$position]);
    if ($assignments === []) {
        throw new ApiError('Complete the department, cost center, and level for this position in Payfactor Admin.', 422);
    }
    if (count(array_unique(array_column($assignments, 'departmentCode'))) !== 1) {
        throw new ApiError('The selected position maps to more than one Payfactor department.', 422);
    }
    $first = $assignments[0];
    $locations = [];
    foreach ($assignments as $assignment) {
        $code = (string) $assignment['costCode'];
        $locations[$code] ??= [
            'value' => $code, 'label' => $assignment['costName'] ?: $code,
            'level' => (string) $assignment['positionLevel'],
        ];
    }
    $employment = selectRows("SELECT e.code, COALESCE(MAX(l.laborName), MAX(e.description), e.code) AS label
        FROM employmentMaster e LEFT JOIN labor l ON l.laborCode = e.code
        WHERE e.status = 1 GROUP BY e.code ORDER BY label, e.code");
    return [
        'family' => $first['departmentCode'],
        'department' => $first['departmentName'],
        'employment' => requisitionOptions($employment, 'code', 'label'),
        'locations' => array_values($locations),
        'managers' => requisitionOptions(procedureRows('sp_rbpUserRoles', [-1, 0, 0, $first['departmentCode'], 0, 0, 0]), 'code', 'fullName'),
        'assignments' => $assignments,
    ];
}

function payfactorRequisitionAssignment(array $assignments, string $center): array
{
    $matches = array_values(array_filter($assignments, static fn (array $row): bool => (string) $row['costCode'] === $center));
    if ($matches === []) {
        throw new ApiError('Select a cost center mapped to this Payfactor position.', 422);
    }
    $assignment = $matches[0];
    foreach ($matches as $match) {
        if (array_intersect_key($match, array_flip(['positionName', 'positionLevel']))
            !== array_intersect_key($assignment, array_flip(['positionName', 'positionLevel']))) {
            throw new ApiError('This cost center has conflicting position details in Payfactor Admin.', 422);
        }
    }
    return $assignment;
}

function requisitionHasInterviewTemplate(string $position, ?string $employment = null, ?string $location = null): bool
{
    // Job title codes are independent of the department codes used by interview templates.
    return selectRows('SELECT 1
        FROM positionMaster p
        JOIN costCenterMaster c ON c.id = p.centerId AND c.status = 1
        JOIN interviewTrackMaster t ON t.deptCode = p.familyCode AND t.status = 1
        WHERE p.code = ? AND p.status = 1
          AND JSON_CONTAINS(t.jsonCenters, JSON_QUOTE(c.locationCode)) = 1
          AND JSON_CONTAINS(t.jsonWorkMode, JSON_QUOTE(p.empTypeCode)) = 1
          AND JSON_CONTAINS(t.jsonLevels, JSON_QUOTE(p.levelCode)) = 1
          AND EXISTS (SELECT 1 FROM interviewStages s
              WHERE s.status = 1 AND JSON_CONTAINS(t.jsonStages, JSON_QUOTE(s.code)) = 1)
          AND (? IS NULL OR p.empTypeCode = ?) AND (? IS NULL OR p.centerId = ?)
        LIMIT 1', [$position, $employment, $employment, $location, $location]) !== [];
}

function requisitionCatalogs(): array
{
    return [
        'workModes' => requisitionOptions(procedureRows('sp_workmodeMaster', array_fill(0, 7, 0)), 'id', 'type'),
        'recruiters' => requisitionOptions(procedureRows('sp_rbpUserRoles', [2, 0, 0, 0, 0, 0, 0]), 'code', 'fullName'),
        'specialists' => requisitionOptions(selectRows("SELECT DISTINCT r.code,
            CONCAT_WS(' ', i.firstName, NULLIF(i.middleName, ''), i.lastName) AS fullName
            FROM rbpUserRoles r JOIN identity i ON i.code = r.code
            WHERE r.roleId = '100001' AND r.status = 1 ORDER BY fullName, r.code"), 'code', 'fullName'),
        'justifications' => array_map(static fn (array $row): array => [
            'value' => (string) $row['id'], 'label' => $row['category'], 'prompt' => $row['reqpromts'],
        ], procedureRows('sp_justificationMaster', array_fill(0, 11, 0))),
    ];
}

function requisitionSpecialManagers(string $actor): array
{
    return requisitionOptions(selectRows("SELECT DISTINCT r.code,
        CONCAT_WS(' ', i.firstName, NULLIF(i.middleName, ''), i.lastName) AS fullName
        FROM rbpUserRoles r JOIN identity i ON i.code = r.code
        WHERE r.roleId = '100002' AND r.status = 1 AND COALESCE(i.identityId, '') <> ?
        ORDER BY fullName, r.code", [$actor]), 'code', 'fullName');
}

function appendRequisitionSpecialApprover(array $approvers, mixed $code, array $managers): array
{
    $routeCodes = array_map('strval', array_column($approvers, 'identityCode'));
    if (!is_string($code) || !in_array($code, array_column($managers, 'value'), true) || in_array($code, $routeCodes, true)) {
        throw new ApiError('Select an active manager who is not already on the approval route.', 422);
    }
    $approvers[] = ['orderNo' => (int) max(array_column($approvers, 'orderNo')) + 1, 'identityCode' => $code];
    return $approvers;
}

function requisitionApproval(array $input, array $positionOptions, bool $submitting = false): array
{
    $position = requisitionValue($input, 'position');
    $employment = requisitionValue($input, 'employment');
    $location = requisitionValue($input, 'location');
    if (!in_array($employment, array_column($positionOptions['employment'], 'value'), true)
        || !in_array($location, array_column($positionOptions['locations'], 'value'), true)) {
        $field = isset($positionOptions['assignments']) ? 'cost center' : 'location';
        throw new ApiError("Select an available employment type and $field.", 422);
    }
    $assignment = null;
    if (isset($positionOptions['assignments'])) {
        $assignment = payfactorRequisitionAssignment($positionOptions['assignments'], $location);
        $band = payfactorRequisitionSalaryBand($assignment['positionCode'], $assignment['departmentCode']);
    } else {
        $band = procedureRows('sp_jobPositionRows', [5, 0, json_encode([[
            'jobCode' => $position, 'empTypeCode' => $employment, 'centerId' => $location,
        ]], JSON_THROW_ON_ERROR)])[0] ?? null;
    }
    $interview = $assignment === null
        ? requisitionHasInterviewTemplate($position, $employment, $location)
        : selectRows("SELECT 1 FROM interviewTrackMaster AS track
            WHERE track.deptCode = ? AND track.status = 1
              AND JSON_CONTAINS(track.jsonCenters, JSON_QUOTE(?)) = 1
              AND JSON_CONTAINS(track.jsonWorkMode, JSON_QUOTE(?)) = 1
              AND JSON_CONTAINS(track.jsonLevels, JSON_QUOTE(?)) = 1
              AND EXISTS (SELECT 1 FROM interviewStages AS stage
                  WHERE stage.status = 1 AND JSON_CONTAINS(track.jsonStages, JSON_QUOTE(stage.code)) = 1)
            LIMIT 1", [$assignment['departmentCode'], 'PF:' . $assignment['costCode'],
                $employment, (string) $assignment['positionLevel']]) !== [];
    $warning = $assignment !== null && $band === null ? 'No salary band. Configure a salary band for this position in Settings.' : '';
    $interviewWarning = $assignment === null
        ? 'No active interview template matches this employment type and location.'
        : 'No active interview template matches this Payfactor cost center, employment type, and level.';
    if (!$interview) {
        $warning = $interviewWarning;
    }
    if ($submitting) {
        if ($assignment !== null && $band === null) {
            throw new ApiError('No salary band. Configure a salary band for this position in Settings.', 422);
        }
        $salary = requisitionValue($input, 'salary', 20);
        if (!preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $salary) || (float) $salary < 1) {
            throw new ApiError('Enter a valid salary offer.', 422);
        }
        if ($band !== null && (float) $salary < (float) $band['min']) {
            throw new ApiError('The salary offer is below the band minimum.', 422);
        }
        if (!$interview) {
            throw new ApiError($interviewWarning, 422);
        }
    }
    $center = $assignment['costCode'] ?? selectRows('SELECT code FROM costCenterMaster WHERE id = ? AND status = 1', [$location])[0]['code'] ?? '';
    $routes = selectRows("SELECT DISTINCT a.code, a.rule, m.type FROM approvalMatrix a
        LEFT JOIN approvalMode m ON m.code = a.modeCode
        WHERE a.status = 1 AND (a.deptCode = ? OR a.deptCode IS NULL OR a.deptCode IN ('', '0'))
          AND (a.centerCode = ? OR a.centerCode IS NULL OR a.centerCode IN ('', '0'))
        ORDER BY a.rule, a.code", [$positionOptions['family'], $center]);
    $options = array_map(static fn (array $row): array => [
        'value' => (string) $row['code'], 'label' => $row['type'] ? $row['rule'] . ' (' . $row['type'] . ')' : $row['rule'],
    ], $routes);
    $approvers = [];
    if (isset($input['route']) && in_array($input['route'], array_column($options, 'value'), true)) {
        $approvers = procedureRows('sp_approvalApprovers', [0, 0, $input['route']]);
    }
    return [
        'routes' => $options, 'warning' => $warning,
        'center' => $center,
        'band' => $band === null ? null : array_intersect_key($band, array_flip(['name', 'min', 'mid', 'max'])),
        'approvers' => array_map(static fn (array $row): array => [
            'orderNo' => $row['orderNo'], 'identityCode' => $row['code'], 'name' => $row['fullName'],
        ], $approvers),
    ];
}

function requisitionForm(array $query, array $user, string $mode): ?array
{
    return match ($query['view'] ?? '') {
        'list' => standaloneRequisitionTables($user),
        'notifications' => requisitionNotifications($user),
        'request' => ownedRequisitionDetails(requisitionValue($query, 'id'), $user['id'], $mode),
        'candidates' => requisitionCandidateDetails(requisitionValue($query, 'id'), $user['id']),
        'decision' => requisitionDecisionDetails(requisitionValue($query, 'id'), $user),
        'position' => array_diff_key(requisitionPositionOptions(requisitionValue($query, 'position'), $mode), ['assignments' => true]),
        'approval' => empty($query['employment']) || empty($query['location']) ? null
            : requisitionApproval($query, requisitionPositionOptions(requisitionValue($query, 'position'), $mode)),
        '' => ['positions' => requisitionOptions(requisitionPositions($mode), 'code', 'title'),
            'specialManagers' => requisitionSpecialManagers($user['id'])] + requisitionCatalogs(),
        default => throw new ApiError('Page not found.', 404),
    };
}

function submitRecruitmentRequisition(array $input, array $user, string $mode): array
{
    $actor = $user['id'];
    $position = requisitionValue($input, 'position');
    $positionOptions = requisitionPositionOptions($position, $mode);
    $approval = requisitionApproval($input, $positionOptions, true);
    if ($approval['approvers'] === []) {
        throw new ApiError('Select an approval route with assigned approvers.', 422);
    }
    $catalog = requisitionCatalogs();
    foreach (['workMode' => $catalog['workModes'], 'manager' => $positionOptions['managers'],
        'specialist' => $catalog['specialists'], 'justification' => $catalog['justifications']] as $field => $options) {
        if (!in_array(requisitionValue($input, $field), array_column($options, 'value'), true)) {
            throw new ApiError('One or more selections are no longer available. Review the form.', 422);
        }
    }
    $recruiters = $input['recruiters'] ?? null;
    if (!is_array($recruiters) || !array_is_list($recruiters) || $recruiters === []
        || array_filter($recruiters, static fn ($code): bool =>
            !in_array($code, array_column($catalog['recruiters'], 'value'), true))) {
        throw new ApiError('Select at least one available recruiter.', 422);
    }
    $count = filter_var($input['count'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $expectation = $input['expectation'] ?? '';
    if ($count === false || !is_string($expectation) || strlen($expectation) > 4000) {
        throw new ApiError('Enter a valid number of openings and approval expectations.', 422);
    }
    foreach ($catalog['justifications'] as $justification) {
        if ($justification['value'] === $input['justification'] && trim((string) $justification['prompt']) !== ''
            && trim($expectation) === '') {
            throw new ApiError('Enter the approval expectations for this justification.', 422);
        }
    }
    $approvers = array_map(static fn (array $row): array =>
        array_intersect_key($row, ['orderNo' => true, 'identityCode' => true]), $approval['approvers']);
    foreach (['mid', 'max'] as $limit) {
        if (isset($approval['band'][$limit]) && (float) $input['salary'] > (float) $approval['band'][$limit]) {
            $approvers = appendRequisitionSpecialApprover($approvers, $input['specialApprover'] ?? null,
                requisitionSpecialManagers($actor));
            break;
        }
    }
    $params = [1, $position, $input['employment'], $input['location'], $input['workMode'],
        $input['manager'], $input['specialist'], $input['salary'], json_encode(array_values(array_unique($recruiters)), JSON_THROW_ON_ERROR),
        $count, $input['justification'], $expectation, $input['route'], json_encode($approvers, JSON_THROW_ON_ERROR), 0, $actor];
    if ($mode === 'integrated') {
        savePayfactorRequisition($params, $positionOptions['assignments']);
    } else {
        procedureRows('sp_jobRequestMaster', $params, true);
    }
    return recruitmentMailResult(['saved' => true], static fn (): array =>
        recruitmentStaffMail(array_column($approvers, 'identityCode'), 'Position requisition approval requested',
            "A position requisition ($position) was submitted for approval. Open Position Requisition in Payfactor to review it when your decision is due.", true));
}

function savePayfactorRequisition(array $params, array $assignments): void
{
    $assignment = payfactorRequisitionAssignment($assignments, $params[3]);
    $db = db();
    // Serialize creation of compatibility keys for concurrent Existing Payfactor requests.
    $lock = 'rbp-payfactor-request-' . substr(hash('sha256', (string) $db->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
    if ((int) selectRows('SELECT GET_LOCK(?, 5) AS acquired', [$lock])[0]['acquired'] !== 1) {
        throw new ApiError('Another requisition is being saved. Try again.', 409);
    }
    try {
        $db->beginTransaction();
        $params[1] = $assignment['positionCode'];
        $params[3] = payfactorLegacyPosition($assignment, $params[2]);
        // The procedure commits the requisition and its compatibility rows together.
        procedureRows('sp_jobRequestMaster', $params, true);
        if ($db->inTransaction()) {
            $db->commit();
        }
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        selectRows('SELECT RELEASE_LOCK(?)', [$lock]);
    }
}

function payfactorLegacyPosition(array $assignment, string $employment): int
{
    $db = db();
    $department = $assignment['departmentCode'];
    $cost = $assignment['costCode'];
    $position = $assignment['positionCode'];
    $level = (string) $assignment['positionLevel'];
    $title = $assignment['positionName'];
    // These rows provide legacy keys. The Payfactor view owns their position values.
    $source = PAYFACTOR_POSITION_SOURCE;
    $center = selectRows('SELECT id FROM costCenterMaster WHERE code = ? AND deptCode = ? AND status = 1
        ORDER BY isDefault DESC, id LIMIT 1', [$cost, $department])[0]['id'] ?? null;
    if ($center === null) {
        $db->prepare("INSERT INTO costCenterMaster (code, deptCode, locationCode, createdBy) VALUES (?, ?, '', ?)")
            ->execute([$cost, $department, $source]);
        $center = (int) $db->lastInsertId();
    }
    $positions = selectRows('SELECT id, familyCode, levelCode, title, createdBy
        FROM positionMaster WHERE code = ? AND centerId = ? AND empTypeCode = ? FOR UPDATE',
        [$position, $center, $employment]);
    if ($positions === []) {
        $db->prepare("INSERT INTO positionMaster (code, familyCode, levelCode, empTypeCode, centerId, bandCode, title, createdBy)
            VALUES (?, ?, ?, ?, ?, '', ?, ?)")
            ->execute([$position, $department, $level, $employment, $center, $title, $source]);
    } elseif (count($positions) === 1 && $positions[0]['createdBy'] === $source) {
        $db->prepare('UPDATE positionMaster SET familyCode = ?, levelCode = ?, title = ?, status = 1 WHERE id = ?')
            ->execute([$department, $level, $title, $positions[0]['id']]);
    } elseif (count($positions) !== 1 || $positions[0]['familyCode'] !== $department
        || (string) $positions[0]['levelCode'] !== $level || $positions[0]['title'] !== $title) {
        throw new ApiError('An existing recruitment record uses this Payfactor position code with different details.', 409);
    }
    return (int) $center;
}


function canCancelRequisitionGroup(array $rows, string $actor): bool
{
    if ($rows === []) {
        return false;
    }
    $owner = selectRows('SELECT code FROM identity WHERE identityId = ?', [$actor]);
    if (count($owner) !== 1) {
        return false;
    }
    $ignored = ['id' => true, 'createdBy' => true, 'status' => true];
    $request = array_diff_key($rows[0], $ignored);
    foreach ($rows as $row) {
        if ((string) $row['hrCode'] !== (string) $owner[0]['code'] || !in_array((int) $row['status'], [0, 1], true)
            || array_diff_key($row, $ignored) !== $request) {
            return false;
        }
    }
    return selectRows('SELECT 1 FROM jobPostedMaster WHERE jobReqId IN ('
        . implode(', ', array_fill(0, count($rows), '?')) . ') LIMIT 1', array_column($rows, 'id')) === [];
}

function cancelOwnedRequisition(string $requestKey, string $actor): array
{
    return withRequisitionStateLock($requestKey, false, static function (array $rows) use ($requestKey, $actor): array {
        if (!canCancelRequisitionGroup($rows, $actor)) {
            throw new ApiError('Only the requester can cancel an unposted requisition that is pending or approved.', 409);
        }
        db()->prepare('UPDATE jobRequestMaster SET status = ? WHERE system_date = ?')
            ->execute([REQUISITION_CANCELLED, $requestKey]);
        return ['saved' => true];
    });
}

function recordRequisitionDecision(array $input, array $user): array
{
    $actor = $user['id'];
    $id = requisitionValue($input, 'id');
    $response = $input['response'] ?? null;
    $comment = $input['comment'] ?? '';
    if (!in_array($response, [1, 2], true) || !is_string($comment) || strlen($comment) > 4000) {
        throw new ApiError('Review the approval decision and comment.', 422);
    }
    $saved = withRequisitionStateLock($id, true, static function (array $rows) use ($id, $response, $comment, $actor, $user): array {
        $current = array_column($rows, null, 'id')[$id] ?? null;
        if ($current === null || (int) $current['status'] !== 0 || !requisitionDecisionDetails($id, $user)['canRespond']) {
            throw new ApiError('This requisition is no longer awaiting your decision.', 409);
        }
        procedureRows('sp_rbp_approvel_response', [0, json_encode([[
            'id' => $id, 'responseId' => $response, 'userMsg' => $comment, 'userId' => $actor,
        ]], JSON_THROW_ON_ERROR)], true);
        return ['recipients' => array_column($rows, 'createdBy'), 'requester' => $current['hrCode'] ?? ''];
    });
    $decision = $response === 1 ? 'approved' : 'rejected';
    $message = "An approver $decision position requisition $id. Open Position Requisition in Payfactor to view its current status.";
    return recruitmentMailResult(['saved' => true], static fn (): array => array_merge(
        recruitmentStaffMail($saved['recipients'], 'Position requisition approval response', $message),
        recruitmentStaffMail([$saved['requester']], 'Position requisition approval response', $message, true)));
}

function requisitionDecisionDetails(string $id, array $user): array
{
    $actor = $user['id'];
    $queue = procedureRows('sp_jobRequestMaster', [10, ...array_fill(0, 14, 0), $actor]);
    foreach ($queue as $row) {
        if ((string) $row['id'] !== $id) {
            continue;
        }
        $request = procedureRows('sp_jobRequestMaster', [0, $id, ...array_fill(0, 13, 0), $actor])[0] ?? null;
        if ($request === null) {
            break;
        }
        $approvers = procedureRows('sp_rbp_approval_wizard', [0, $id, $actor]);
        $responded = array_filter($approvers, static fn (array $approver): bool =>
            (string) ($approver['isForMe'] ?? '') === '1' && !empty($approver['dateResponse']));
        return ['id' => $row['id'], 'canRespond' => requisitionApprovalReady($row)
            && (int) ($request['statusCode'] ?? 0) === 0 && $responded === [],
            'approvals' => requisitionApprovalHistory($approvers),
            'request' => array_intersect_key($request, array_flip(['position', 'departmentName', 'hiringManager',
                'requestDate', 'status', 'salaryOffer', 'maxCount', 'createdBy']))];
    }
    throw new ApiError('This requisition is no longer available for review.', 404);
}

function requisitionNotifications(array $user): array
{
    $actor = $user['id'];
    $approvalIds = [];
    foreach (procedureRows('sp_jobRequestMaster', [10, ...array_fill(0, 14, 0), $actor]) as $row) {
        // The queue includes assigned requests waiting for their turn in a sequential route.
        if (!empty($row['id']) && (int) ($row['statusCode'] ?? 0) === 0) {
            $approvalIds[$row['id']] = true;
        }
    }
    $outcomes = [];
    $requests = procedureRows('sp_jobRequestMaster', [13, ...array_fill(0, 14, 0), $actor]);
    $capacity = requisitionHiringCounts(array_values(array_unique(array_column($requests, 'system_date'))));
    foreach ($requests as $row) {
        $date = (string) ($row['system_date'] ?? '');
        $status = (int) ($row['statusCode'] ?? 0);
        if ($date !== '' && in_array($status, [1, 2], true) && !requisitionIsFilled($capacity[$date] ?? null)) {
            $outcomes[$date] = ['id' => $date, 'position' => $row['position'] ?? 'Requisition',
                'status' => $status === 1 ? 'Approved' : 'Rejected'];
        }
    }
    krsort($outcomes);
    return ['pendingApprovals' => count($approvalIds), 'recentOutcomes' => array_slice(array_values($outcomes), 0, 5)];
}

function ownedRequisitionDetails(string $requestKey, string $actor, string $mode): array
{
    $rows = procedureRows('sp_jobRequestMaster', [13, ...array_fill(0, 14, 0), $actor]);
    foreach ($rows as $row) {
        if ((string) ($row['system_date'] ?? '') !== $requestKey) {
            continue;
        }
        // One requisition may have a row per recruiter. The request fields are shared across those rows.
        $matches = selectRows('SELECT DISTINCT jobCode, empTypeCode, centerId, workCode, hmCode, approvalCode,
            docuCode, expectation, salaryOffer, maxCount FROM jobRequestMaster WHERE system_date = ?', [$requestKey]);
        if (count($matches) !== 1) {
            throw new ApiError('This requisition cannot be uniquely identified.', 409);
        }
        $details = array_intersect_key($row, array_flip(['position', 'departmentName', 'hiringManager', 'requestDate',
            'status', 'salaryOffer', 'maxCount', 'postedName', 'location', 'owners', 'approvers']));
        if ((int) $row['statusCode'] === REQUISITION_CANCELLED) {
            $details['status'] = 'Cancelled';
        }
        $request = $matches[0];
        if ($mode === 'integrated') {
            $mapping = selectRows('SELECT DISTINCT mapping.costName, mapping.positionLevel
                FROM costCenterMaster AS center
                JOIN vw_rbp_pf_position_mapping AS mapping
                  ON mapping.costCode = center.code AND mapping.departmentCode = center.deptCode
                WHERE center.id = ? AND mapping.positionCode = ?', [$request['centerId'], $request['jobCode']]);
            unset($details['location']);
            if (count($mapping) === 1) {
                $details += $mapping[0];
            }
        }
        // The save procedure stores each assigned recruiter's identity ID in createdBy and the submitter's code in hrCode.
        $recruiters = selectRows("SELECT DISTINCT r.createdBy, COALESCE(NULLIF(CONCAT_WS(' ', i.firstName,
            NULLIF(i.middleName, ''), i.lastName), ''), r.createdBy) AS name
            FROM jobRequestMaster r LEFT JOIN identity i ON i.identityId = r.createdBy
            WHERE r.system_date = ? AND NULLIF(r.createdBy, '') IS NOT NULL ORDER BY name, r.createdBy", [$requestKey]);
        if ($recruiters !== []) {
            $details['owners'] = implode(', ', array_column($recruiters, 'name'));
        }
        $details += ['approvalCode' => $request['approvalCode'], 'expectation' => $request['expectation'],
            'specialist' => selectRows("SELECT CONCAT_WS(' ', firstName, NULLIF(middleName, ''), lastName) AS name
                FROM identity WHERE code = ? LIMIT 1", [$request['docuCode']])[0]['name'] ?? null];
        $approvals = procedureRows('sp_rbp_approval_wizard', [2, $requestKey, 0]);
        $group = in_array((int) $row['statusCode'], [0, 1], true)
            ? selectRows('SELECT * FROM jobRequestMaster WHERE system_date = ?', [$requestKey]) : [];
        return ['request' => $details, 'approvals' => requisitionApprovalHistory($approvals),
            'canCancel' => canCancelRequisitionGroup($group, $actor)];
    }
    throw new ApiError('Requisition not found in your requests.', 404);
}

function requisitionApprovalHistory(array $rows): array
{
    $fields = array_flip(['orderNo', 'fullname', 'decision', 'dateResponse', 'userMsg']);
    return array_map(static fn (array $row): array => array_intersect_key($row, $fields), $rows);
}

function requisitionApprovalReady(array $row): bool
{
    return (int) ($row['isReady'] ?? 0) === 1 && (int) ($row['statusCode'] ?? 0) === 0;
}

function visibleRequisitionRequest(string $group, string $actor): array
{
    $requests = procedureRows('sp_jobRequestMaster', [13, ...array_fill(0, 14, 0), $actor]);
    foreach ($requests as $request) {
        if (($request['system_date'] ?? null) === $group) {
            return $request;
        }
    }
    throw new ApiError('This requisition is unavailable in your requests.', 404);
}

function requisitionCandidateDetails(string $group, string $actor): array
{
    $request = visibleRequisitionRequest($group, $actor);
    $rows = selectRows("SELECT candidate.fullName AS candidate,
        CASE WHEN hire.id IS NOT NULL THEN 'Hired' ELSE (
            SELECT dashboard.decName FROM vw_rbp_candidate_dashboard AS dashboard
            WHERE dashboard.stId = candidate.id ORDER BY dashboard.rowNum DESC LIMIT 1
        ) END AS status, hire.system_date AS hiredAt,
        NULLIF(TRIM(CONCAT_WS(' ', recruiter.firstName, NULLIF(recruiter.middleName, ''), recruiter.lastName)), '') AS hiredBy
        FROM jobRequestMaster AS request
        JOIN sourcingTrackerMaster AS candidate ON candidate.jobReqId = request.id
        LEFT JOIN candidateMovement AS hire ON hire.id = (
            SELECT MIN(movement.id) FROM candidateMovement AS movement
            WHERE movement.stId = candidate.id AND movement.decisionCode = 'HIRED' AND movement.status = 1
        )
        LEFT JOIN identity AS recruiter ON recruiter.identityId = hire.createdBy
        WHERE request.system_date = ?
        ORDER BY (hire.id IS NOT NULL) DESC, hire.system_date, candidate.fullName, candidate.id", [$group]);
    return ['position' => $request['position'], 'rows' => $rows];
}

function reopenFilledRequisition(string $group, string $actor): array
{
    visibleRequisitionRequest($group, $actor);
    return withRequisitionStateLock($group, false, static function () use ($group): array {
        $counts = requisitionHiringCounts([$group])[$group] ?? null;
        if (!requisitionIsFilled($counts)) {
            throw new ApiError('Only filled requisitions can be reopened.', 409);
        }
        db()->prepare('UPDATE jobRequestMaster SET maxCount = ? WHERE system_date = ?')
            ->execute([(int) $counts['hires'] + 1, $group]);
        return ['saved' => true];
    });
}

function standaloneRequisitionTables(array $user): array
{
    $actor = $user['id'];
    $columns = ['position' => 'Position', 'departmentName' => 'Department', 'hiringManager' => 'Hiring manager',
        'requestDate' => 'Request date', 'status' => 'Status'];
    $tabs = [];
    foreach ([13 => 'Requests', 10 => 'For Approval'] as $mode => $label) {
        $fields = $columns + ($mode === 10
            ? ['id' => true, 'isReady' => true, 'statusCode' => true]
            : ['system_date' => true, 'location' => true, 'workMode' => true]);
        $rows = procedureRows('sp_jobRequestMaster', [$mode, ...array_fill(0, 14, 0), $actor]);
        $rows = array_values(array_filter($rows, static fn (array $row): bool =>
            $mode === 13 || (int) $row['statusCode'] !== REQUISITION_CANCELLED));
        $tabs[] = ['label' => $label, 'columns' => $columns,
            'rows' => array_map(static function (array $row) use ($fields, $mode): array {
                if ((int) $row['statusCode'] === REQUISITION_CANCELLED) {
                    $row['status'] = 'Cancelled';
                }
                return array_intersect_key($row, $fields)
                    + ($mode === 10 ? ['canRespond' => requisitionApprovalReady($row)] : []);
            }, $rows)];
    }
    $done = [];
    $counts = requisitionHiringCounts(array_values(array_unique(array_column($tabs[0]['rows'], 'system_date'))));
    $tabs[0]['rows'] = array_values(array_filter($tabs[0]['rows'], static function (array $row) use ($counts, &$done): bool {
        $group = $row['system_date'] ?? '';
        $capacity = $counts[$group] ?? null;
        if (!requisitionIsFilled($capacity)) {
            return true;
        }
        $row['status'] = 'Filled';
        $done[$group] = $row + $capacity;
        return false;
    }));
    $missingWorkModes = array_keys(array_filter($done, static fn (array $row): bool => ($row['workMode'] ?? '') === ''));
    if ($missingWorkModes !== []) {
        $placeholders = implode(', ', array_fill(0, count($missingWorkModes), '?'));
        $workModes = selectRows("SELECT request.system_date, MAX(COALESCE(by_id.type, by_code.type)) AS workMode
            FROM jobRequestMaster AS request
            LEFT JOIN workmodeMaster AS by_id ON CAST(by_id.id AS CHAR) = request.workCode
            LEFT JOIN workmodeMaster AS by_code ON by_code.code = request.workCode
            WHERE request.system_date IN ($placeholders)
            GROUP BY request.system_date", $missingWorkModes);
        foreach ($workModes as $row) {
            $done[$row['system_date']]['workMode'] = $row['workMode'];
        }
    }
    $tabs[] = ['label' => 'Done', 'columns' => $columns + [
        'location' => 'Location', 'workMode' => 'Work mode', 'hires' => 'Hired', 'openings' => 'Openings',
    ],
        'rows' => array_values($done)];
    return ['tabs' => $tabs];
}
