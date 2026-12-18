<?php

declare(strict_types=1);

require_once __DIR__ . '/../employee-profile-sync/data.php';

function candidateDashboard(string $method, array $request, array $user): array
{
    $actor = $user['id'];
    if (in_array(trim($actor), ['', '0'], true)) {
        throw new ApiError('Sign in to view candidates.', 403);
    }
    $documentStaffOnly = (int) ($user['role'] ?? 0) === 100004;
    if ($documentStaffOnly && $method !== 'GET') {
        throw new ApiError('Document staff can only view assigned candidates.', 403);
    }
    $department = trim((string) ($user['department'] ?? ''));
    $department = in_array($department, ['', '0'], true) ? null : $department;
    $access = $documentStaffOnly ? 'documentStaff.identityId = ?' : '(
        ? IN (applicant.createdBy, requisition.createdBy, hiringManager.identityId, recruiter.identityId, documentStaff.identityId)
        OR COALESCE(candidate.departmentCode, posting.departmentCode) = ?
        OR EXISTS (
            SELECT 1 FROM vw_rbp_interviewMaster AS assignment
            WHERE assignment.stId = applicant.id AND assignment.identityId = ?
        )
    )';
    $queue = array_column(selectRows("
        SELECT applicant.id AS stId, applicant.fullName, COALESCE(candidate.departmentName, posting.departmentName) AS DeptName,
               COALESCE(candidate.title, posting.title) AS title,
               COALESCE(candidate.decName, 'Application Collection') AS decName,
               COALESCE(candidate.decDesc, 'Pending') AS decDesc, COALESCE(candidate.stageLine, 1) AS stageLine,
               candidate.mode, applicant.createdBy,
               EXISTS (
                   SELECT 1 FROM candidateMovement AS hire
                   WHERE hire.stId = applicant.id AND hire.decisionCode = 'HIRED' AND hire.status = 1
               ) AS isHired,
               COALESCE(candidate.hmName, posting.hmName) AS hmName, hiringManager.identityId AS hmUserId,
               COALESCE(candidate.hrName, posting.hrName) AS hrName, recruiter.identityId AS hrUserId,
               CONCAT_WS(' ', documentStaff.firstName, documentStaff.middleName, documentStaff.lastName) AS docuName,
               documentStaff.identityId AS docuUser, candidate.interViewers, candidate.offerApprovers
        FROM sourcingtrackermaster AS applicant
        LEFT JOIN (
            SELECT stId, MAX(rowNum) AS rowNum
            FROM vw_rbp_candidate_dashboard
            GROUP BY stId
        ) AS latest ON latest.stId = applicant.id
        LEFT JOIN vw_rbp_candidate_dashboard AS candidate ON candidate.stId = latest.stId AND candidate.rowNum = latest.rowNum
        LEFT JOIN vw_rbp_source_tracker AS posting ON posting.jobReqId = applicant.jobReqId
        LEFT JOIN jobRequestMaster AS requisition ON requisition.id = applicant.jobReqId
        LEFT JOIN identity AS hiringManager ON hiringManager.code = requisition.hmCode
        LEFT JOIN identity AS recruiter ON recruiter.code = requisition.hrCode
        LEFT JOIN identity AS documentStaff ON documentStaff.code = requisition.docuCode
        WHERE $access", $documentStaffOnly ? [$actor] : [$actor, $department, $actor]), null, 'stId');
    $id = $request['id'] ?? null;
    $columns = array_flip(['stId', 'fullName', 'DeptName', 'title', 'decName', 'decDesc', 'stageLine', 'mode']);
    if ($method === 'GET' && $id === null) {
        return ['rows' => array_values(array_map(static fn (array $row): array => array_intersect_key($row, $columns)
            + ['isHired' => (bool) $row['isHired'],
                'canResume' => !$documentStaffOnly && (int) ($row['mode'] ?? 0) === 3 && isRecordAuthor($user, $row['createdBy'])], $queue))];
    }
    $candidate = is_string($id) && preg_match('/^[1-9][0-9]{0,9}$/D', $id) ? ($queue[$id] ?? null) : null;
    if ($candidate === null) {
        throw new ApiError('This candidate is unavailable in your dashboard.', 404);
    }
    if ($method === 'POST') {
        if (!isRecordAuthor($user, $candidate['createdBy'])) {
            throw new ApiError('Only the recruiter who added this candidate can resume the stage.', 403);
        }
        if (($request['operation'] ?? '') !== 'resume' || (int) ($candidate['mode'] ?? 0) !== 3) {
            throw new ApiError('This candidate is no longer on hold.', 409);
        }
        procedureRows('sp_candidateMovement', [9, 0, $id, 0, 0, 0, 'Resume Past Stage', 0, $actor], true);
        return ['saved' => true];
    }
    $assignments = selectRows("
        SELECT interviewer.identityId,
            TRIM(CONCAT_WS(' ', NULLIF(TRIM(interviewer.firstName), ''),
                NULLIF(TRIM(interviewer.middleName), ''), NULLIF(TRIM(interviewer.lastName), ''))) AS name
        FROM vw_rbp_interviewMaster AS assignment
        JOIN identity AS interviewer ON interviewer.identityId = assignment.identityId
        WHERE assignment.stId = ?
        GROUP BY interviewer.identityId, name
        ORDER BY MIN(assignment.lineId), interviewer.identityId", [$id]);
    $interviewers = array_values(array_filter(array_column($assignments, 'name'), 'strlen'));
    if ($interviewers === [] && trim(strip_tags((string) ($candidate['interViewers'] ?? ''))) === '') {
        $tracks = procedureRows('sp_interviewTrackMaster', [0, 0, $id, 0, 0, 0, 0, 0, 0, 0, 0, 0, $actor]);
        $interviewers = array_values(array_unique(array_filter(array_column($tracks, 'intrvr_fullname'), 'strlen')));
    }
    $profile = procedureRows('sp_candidateProfileInfo', [0, $id, ...array_fill(0, 14, 0)])[0] ?? [];
    $items = static function (mixed $json, callable $valid): array {
        $decoded = is_string($json) ? json_decode($json, true) : null;
        return is_array($decoded) ? array_values(array_filter($decoded, $valid)) : [];
    };
    return [
        'candidate' => array_intersect_key($candidate, $columns + array_flip(['hmName', 'hmUserId', 'hrName', 'hrUserId',
            'docuName', 'docuUser', 'interViewers', 'offerApprovers'])),
        'interviewers' => $interviewers,
        'profile' => (object) array_intersect_key($profile, array_flip(['email', 'phone', 'currentLocation', 'address',
            'dob', 'gender', 'profileLink', 'remarks'])),
        'experience' => $items($profile['workExp'] ?? null, 'is_array'),
        'credentials' => $items($profile['licensAndCert'] ?? null, 'is_array'),
        'skills' => $items($profile['skills'] ?? null, 'is_string'),
        'progress' => candidateApplicationProgress($id),
        'responsibilities' => candidateStageResponsibilities($id, (string) ($candidate['hrName'] ?? '')),
    ];
}

function candidateStageResponsibilities(string $id, string $assignedHr): array
{
    $staff = selectRows("
        SELECT TRIM(CONCAT_WS(' ', recruiter.firstName, NULLIF(recruiter.middleName, ''), recruiter.lastName)) AS recruiter,
            TRIM(CONCAT_WS(' ', preparer.firstName, NULLIF(preparer.middleName, ''), preparer.lastName)) AS preparer,
            TRIM(CONCAT_WS(' ', approver.firstName, NULLIF(approver.middleName, ''), approver.lastName)) AS approver
        FROM sourcingtrackermaster AS candidate
        LEFT JOIN identity AS recruiter ON recruiter.identityId = candidate.createdBy
        LEFT JOIN offerPackageMaster AS offer ON offer.id = (
            SELECT id FROM offerPackageMaster
            WHERE stId = candidate.id AND status = 1 ORDER BY id DESC LIMIT 1
        )
        LEFT JOIN identity AS preparer ON preparer.identityId = offer.createdBy
        LEFT JOIN approvalApproversOffer AS approval ON approval.approvalCode = offer.approvalCode
        LEFT JOIN identity AS approver ON approver.code = approval.identityCode
        WHERE candidate.id = ?
        ORDER BY approval.orderNo", [$id]);
    $names = static fn (array $values): array => array_values(array_unique(array_filter(array_map('trim', $values), 'strlen')));
    $recruiter = ($staff[0]['recruiter'] ?? '') ?: $assignedHr;
    $preparer = ($staff[0]['preparer'] ?? '') ?: $recruiter;
    $offerApprovers = $names(array_column($staff, 'approver'));
    $hr = $names([$assignedHr]);
    return [
        'application' => $names([$recruiter]),
        'offer' => $offerApprovers ?: $names([$preparer]),
        'preOnboarding' => $names([$preparer]),
        'onboarding' => $hr,
        'orientation' => $hr,
        'profileSync' => $hr,
    ];
}

function candidateApplicationProgress(string $id): array
{
    $decisions = array_column(selectRows('SELECT DISTINCT decisionCode FROM candidateMovement WHERE stId = ?', [$id]), 'decisionCode');
    $milestones = selectRows("
        SELECT EXISTS (
            SELECT 1 FROM offerPackageMaster AS offer
            JOIN offerPackageResponse AS response ON response.opId = offer.id
            WHERE offer.stId = candidate.stId AND offer.status = 1 AND response.responseCode = '1'
        ) AS offerAccepted, EXISTS (
            SELECT 1 FROM startDateAndOrientation AS orientation
            WHERE orientation.stId = candidate.stId AND orientation.isStarted = 1 AND orientation.status = 1
        ) AS orientationConfirmed
        FROM (SELECT ? AS stId) AS candidate", [$id])[0];
    $onboarded = in_array('HIRED', $decisions, true);
    return [
        'application' => array_intersect(['SS_APPROVE', 'INT_APPROVE', 'IA_APPROVE'], $decisions) !== [],
        'interview' => in_array('IA_APPROVE', $decisions, true),
        'offer' => (bool) $milestones['offerAccepted'],
        'preOnboarding' => $onboarded || in_array('ONBRD', $decisions, true),
        'onboarding' => $onboarded,
        'orientation' => (bool) $milestones['orientationConfirmed'],
        'profileSync' => syncedEmployeeProfileIds([$id]) !== [],
    ];
}
