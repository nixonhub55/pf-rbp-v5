<?php

declare(strict_types=1);

require_once __DIR__ . '/../onboarding-handover/data.php';
require_once __DIR__ . '/../candidate-dashboard/data.php';
require_once __DIR__ . '/../employee-profile-sync/data.php';
require_once __DIR__ . '/../candidate-engagement/data.php';
require_once __DIR__ . '/../sourcing-tracker/data.php';

function workspace(string $route, array $user, array $query): array
{
    if (in_array($route, PLANNED_WORKSPACE_ROUTES, true)) {
        return ['forUpgrade' => true];
    }
    $actor = $user['id'];
    $withActor = static fn (int $count, int $mode = 0): array => [$mode, ...array_fill(0, $count - 2, 0), $actor];
    $requisitions = static fn (int $mode): array => procedureRows('sp_jobRequestMaster', $withActor(16, $mode));
    $table = static function (string $label, array $columns, array $rows): array {
        $keys = array_fill_keys(array_keys($columns), true);
        return [
            'label' => $label,
            'columns' => array_diff_key($columns, ['canEdit' => true]),
            'rows' => array_values(array_map(static fn (array $row): array =>
                array_intersect_key($row, $keys), $rows)),
        ];
    };
    $queryTable = static fn (string $label, array $columns, string $procedure, array $params): array =>
        $table($label, $columns, procedureRows($procedure, $params));
    $offerRows = static function (int $mode) use ($withActor): array {
        $offers = [];
        foreach (procedureRows('sp_offerPackageMaster', $withActor(15, $mode)) as $row) {
            $offers[$row['stId']] ??= $row;
        }
        return array_values($offers);
    };

    $candidateColumns = ['fullname' => 'Candidate', 'roleInterest' => 'Role interest', 'source' => 'Source',
        'appliedDate' => 'Applied date', 'decisionName' => 'Decision'];
    $interviewColumns = ['fullname' => 'Candidate', 'jobTitle' => 'Position', 'intDate' => 'Interview date',
        'intTime' => 'Interview time'];
    $requisitionColumns = ['position' => 'Position', 'departmentName' => 'Department',
        'hiringManager' => 'Hiring manager', 'requestDate' => 'Request date', 'status' => 'Status'];
    $templateColumns = ['code' => 'Code', 'name' => 'Name', 'description' => 'Description', 'status' => 'Status'];
    $offerColumns = ['fullname' => 'Candidate', 'jobTitle' => 'Position', 'source' => 'Source',
        'recruiter' => 'Recruiter', 'approverFullname' => 'Approver', 'offPckgResponseCode' => 'Response'];
    $responded = static fn (array $row): bool => $row['aprvrRspnsCount'] == $row['aprvrCount']
        && !empty($row['offPckgResponseCode']);
    $interviewRows = static fn (int $mode): array => procedureRows('sp_interviewMaster', $withActor(8, $mode));

    $tabs = match ($route) {
        'candidateDashboard' => [
            $table('Applicants (2025)', ['fullName' => 'Candidate', 'DeptName' => 'Department', 'title' => 'Position', 'decName' => 'Stage'],
                (int) $user['role'] === 100004 ? candidateDashboard('GET', [], $user)['rows']
                    : procedureRows('sp_candidate_dashboard', [0, 0, 2025, $actor])),
        ],
        'candidateEngagement' => [
            $table('Candidate Engagement', ['fullname' => 'Candidate', 'channelName' => 'Channel', 'jobFamilyName' => 'Family',
                'title' => 'Position', 'aging' => 'Aging', 'status' => 'Status'], openCandidateEngagementQueue($actor)),
        ],
        'applicantList' => [$queryTable('Applications', $candidateColumns, 'sp_candidateMovement',
            [0, 0, 0, '["NW","CE_APPROVE","SS_APPROVE"]', 0, 0, 0, 0, $actor])],
        'jobRequisition' => [
            $table('Requests', $requisitionColumns, $requisitions(13)),
            $table('For Approval', $requisitionColumns, $requisitions(10)),
        ],
        'jobRequisitionDashboard' => [
            $queryTable('Posted Positions', ['title' => 'Position', 'departmentName' => 'Department',
                'location' => 'Location', 'workMode' => 'Work mode'], 'sp_vw_rbp_postedPositions', [0, 0, $actor]),
            $table('Posting History', $requisitionColumns + ['location' => 'Location', 'workMode' => 'Work mode'],
                postingHistoryLocationsAndWorkModes($requisitions(12))),
        ],
        'forPosting', 'draftPosting', 'postedPosting' => [
            $table('Job Postings', $requisitionColumns + ['title' => 'Job title'], array_filter($requisitions(11),
                static fn (array $row): bool => (int) $row['statusCode'] === ['forPosting' => 1, 'draftPosting' => 2, 'postedPosting' => 3][$route])),
        ],
        'sourcingTracker' => [$table('Sourcing Tracker', ['code' => 'Code', 'title' => 'Position', 'departmentName' => 'Department',
            'costName' => 'Cost center', 'location' => 'Location', 'workMode' => 'Work mode'],
            openSourcingRequisitions($actor))],
        'interviewDashboard' => [$table('Interviews', $interviewColumns, $interviewRows(0))],
        'myInterviews' => [$table('My Interviews', $interviewColumns, array_filter($interviewRows(0),
            static fn (array $row): bool => $row['lineId'] == $row['currentLine'] && $row['decisionCode'] !== 'INT_HOLD'))],
        'interviewSchedulingAndCoordination' => [$table('Upcoming Interviews', $interviewColumns, $interviewRows(2))],
        'interviewOutcomeAndStageTransition' => [$table('Interview Outcomes', $interviewColumns + ['decisionName' => 'Decision'],
            array_filter($interviewRows(10), static fn (array $row): bool => $row['decisionCode'] !== 'INT_HOLD'))],
        'finalselectionofferofferPackageBulider' => [$table('Offers to Prepare', $candidateColumns + ['totalScore' => 'Score'],
            array_filter(procedureRows('sp_candidateMovement', [0, 0, 0, '["IA_APPROVE"]', 0, 0, 0, 0, $actor]),
                static fn (array $row): bool => (string) $row['offerId'] === '0'))],
        'finalselectionofferaApproval' => [$table('Offers for Approval', $offerColumns,
            array_filter($offerRows(0), static fn (array $row): bool => (bool) $row['isReady']))],
        'finalselectionofferLogAndOutcome' => [$table('Offers Awaiting a Response', $offerColumns, array_filter($offerRows(10),
            static fn (array $row): bool => $row['aprvrRspnsCount'] == $row['aprvrCount'] && !$row['offPckgResponseCode']))],
        'finalselectionofferhandOver' => [$table('Pre-Onboarding', $offerColumns, handoverOffers(10, $user))],
        'handoverDashaboard' => [
            $table('Onboarding', $offerColumns, array_filter($offerRows(13), $responded)),
            $table('Hired Applicants', $offerColumns, array_filter($offerRows(15), $responded)),
        ],
        'handoverstartDateAndOrientation' => [
            $table('Onboarding', $offerColumns + ['isStarted' => 'Started'], array_filter($offerRows(13), $responded)),
        ],
        'handoverEmployeeProfileSync' => [
            $table('Employee Profile Sync', $offerColumns + ['isStarted' => 'Started'], pendingEmployeeProfileOffers($user)),
        ],
        'setupJobTitlesAndPositionMaster' => configuredRbpMode() === 'integrated'
            ? [$table('Job Titles', ['title' => 'Job title', 'code' => 'Code', 'departmentName' => 'Department',
                'level' => 'Level', 'costCenters' => 'Cost centers', 'empTypes' => 'Employment types',
                'locations' => 'Locations'], integratedJobTitleRows($user))]
            : [$table('Job Titles', ['title' => 'Job title', 'code' => 'Code',
            'departmentName' => 'Department', 'level' => 'Level', 'empTypes' => 'Employment types', 'locations' => 'Locations',
            'canEdit' => ''], jobTitleRowsWithAccess($user))],
        'setupApprovalRouting', 'setupApprovalRouting2' => [$queryTable('Approval Rules',
            ['code' => 'Code', 'rule' => 'Rule', 'appliesTo' => 'Applies to', 'aprvrs' => 'Approvers', 'type' => 'Type'],
            $route === 'setupApprovalRouting' ? 'sp_approvalMatrix' : 'sp_approvalMatrixOffer', array_fill(0, 10, 0))],
        'setupBandReference' => [$queryTable('Band Reference', ['code' => 'Code', 'band' => 'Band', 'description' => 'Description',
            'min' => 'Minimum', 'mid' => 'Midpoint', 'max' => 'Maximum'], 'sp_bandMaster', array_fill(0, 9, 0))],
        'setupPostingChannelsList' => [$queryTable('External Channels', ['code' => 'Code', 'chanel' => 'Channel',
            'postType' => 'Posting type', 'defaultExpiry' => 'Default expiry', 'applyMethod' => 'Application method', 'status' => 'Status'],
            'sp_postChanelMaster', array_fill(0, 10, 0))],
        'setupScreeningQuestionsSetMapping' => [
            $queryTable('Question Sets', $templateColumns, 'sp_screeningQAMaster', array_fill(0, 9, 0)),
            $queryTable('Mappings', $templateColumns + ['departments' => 'Departments', 'centers' => 'Cost centers',
                'levels' => 'Levels', 'emptypes' => 'Employment types'], 'sp_screeningQAMapping', array_fill(0, 9, 0)),
        ],
        'setupOnboardingChecklist' => [
            $queryTable('Checklist', $templateColumns, 'sp_onboardingChecklistMaster', $withActor(13)),
            $queryTable('Task Library', ['code' => 'Code', 'task' => 'Task', 'taskName' => 'Task name', 'description' => 'Description'],
                'sp_onboardingTaskLibraryDept', $withActor(9)),
        ],
        'interviewTracksTemplates' => [$queryTable('Interview Templates', $templateColumns, 'sp_interviewTrackMaster',
            [10, ...array_fill(0, 12, 0)])],
        'assessmentToolsAndForms' => [$queryTable('Assessment Tools & Forms', ['code' => 'Code', 'name' => 'Name',
            'descriptions' => 'Description', 'counts' => 'Items', 'status' => 'Status'], 'sp_interviewAssissments', [0, 0, 0, 0, 0, 0, 0, ''])],
        'interviewStages' => [
            $queryTable('Interview Stages', ['code' => 'Code', 'name' => 'Name', 'departmentName' => 'Department',
                'type' => 'Type', 'duration' => 'Duration', 'mode' => 'Mode'], 'sp_interviewStages', $withActor(12)),
            $queryTable('Scorecards', ['code' => 'Code', 'name' => 'Name', 'descriptions' => 'Description'],
                'sp_scoreCardMaster', $withActor(7)),
        ],
        'setupInterviewtracksAndtemplates' => [
            $queryTable('Templates', $templateColumns, 'sp_interviewTrackTempMaster', array_fill(0, 7, 0)),
            $queryTable('Mappings', $templateColumns + ['departments' => 'Departments', 'centers' => 'Cost centers',
                'levels' => 'Levels'], 'sp_interviewTrackTempMasterDep', array_fill(0, 5, 0)),
        ],
        'documentsList' => [$queryTable('Templates', ['name' => 'Name', 'departmentName' => 'Department',
            'positions' => 'Positions', 'IsDefault' => 'Default', 'createdBy' => 'Created by'], 'sp_documentsMaster',
            [0, 0, documentMode($query), $user['department'], 0, 0, 0, 0, $actor])],
        'setupJobUserRoles' => [$queryTable('User Roles', ['fullName' => 'Name', 'departmentName' => 'Department',
            'roleName' => 'Role'], 'sp_rbpUserRoles', array_fill(0, 7, 0))],
        default => throw new ApiError('Page not found.', 404),
    };
    return ['tabs' => $tabs];
}

function postingHistoryLocationsAndWorkModes(array $rows): array
{
    $missing = array_filter($rows, static fn (array $row): bool =>
        ($row['location'] ?? '') === '' || ($row['workMode'] ?? '') === '');
    $ids = array_values(array_unique(array_column($missing, 'id')));
    if ($ids === []) {
        return $rows;
    }

    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    $details = array_column(selectRows("SELECT request.id, location.location,
        COALESCE(by_id.type, by_code.type) AS workMode
        FROM jobRequestMaster AS request
        LEFT JOIN costCenterMaster AS center ON center.id = request.centerId
        LEFT JOIN locationMaster AS location ON location.code = center.locationCode
        LEFT JOIN workmodeMaster AS by_id ON CAST(by_id.id AS CHAR) = request.workCode
        LEFT JOIN workmodeMaster AS by_code ON by_code.code = request.workCode
        WHERE request.id IN ($placeholders)", $ids), null, 'id');

    foreach ($missing as $index => $row) {
        $detail = $details[$row['id'] ?? ''] ?? [];
        foreach (['location', 'workMode'] as $field) {
            if (($row[$field] ?? '') === '') {
                $rows[$index][$field] = $detail[$field] ?? null;
            }
        }
    }
    return $rows;
}

function documentMode(array $query): string
{
    $mode = $query['mode'] ?? '';
    if (!in_array($mode, ['WLCMPCK', 'CNTOFFR', 'JBPSTNG'], true)) {
        throw new ApiError('Select a document type.', 422);
    }
    return $mode;
}

function integratedJobTitleRows(array $user): array
{
    $catalog = selectRows("SELECT positionCode AS code,
        MIN(positionName) AS title,
        GROUP_CONCAT(DISTINCT departmentName ORDER BY departmentName SEPARATOR ', ') AS departmentName,
        GROUP_CONCAT(DISTINCT positionLevel ORDER BY positionLevel SEPARATOR ', ') AS level,
        GROUP_CONCAT(DISTINCT costName ORDER BY costName SEPARATOR ', ') AS costCenters
        FROM vw_rbp_pf_position_mapping WHERE NULLIF(TRIM(positionCode), '') IS NOT NULL
        GROUP BY positionCode ORDER BY title, code");
    $rows = array_column($catalog, null, 'code');
    foreach (jobTitleRowsWithAccess($user) as $mapping) {
        $code = $mapping['code'];
        $rows[$code] = ($rows[$code] ?? []) + $mapping;
    }
    return array_values($rows);
}

function jobTitleRowsWithAccess(array $user): array
{
    $access = [];
    foreach (selectRows('SELECT DISTINCT code, createdBy FROM positionMaster WHERE status = 1') as $mapping) {
        $access[$mapping['code']] = ($access[$mapping['code']] ?? true) && isRecordAuthor($user, $mapping['createdBy']);
    }
    return array_map(static fn (array $row): array => $row + ['canEdit' => $access[$row['code']] ?? false],
        procedureRows('sp_positionMaster', array_fill(0, 11, 0)));
}
