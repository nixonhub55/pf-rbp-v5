<?php

declare(strict_types=1);

require_once __DIR__ . '/../onboarding-handover/data.php';
require_once __DIR__ . '/../recruitment-mail.php';

function recruitmentOffer(string $phase, string $method, array $query, array $input, array $user): array
{
    $actor = $user['id'];
    if (in_array(trim($actor), ['', '0'], true)) {
        throw new ApiError('Sign in to access offers.', 403);
    }
    $eligible = match ($phase) {
        'build' => array_filter(procedureRows('sp_candidateMovement', [0, 0, 0, '["IA_APPROVE"]', 0, 0, 0, 0, $actor]),
            static fn (array $row): bool => (string) $row['offerId'] === '0'),
        'approval' => array_filter(procedureRows('sp_offerPackageMaster', [0, ...array_fill(0, 13, 0), $actor]),
            static fn (array $row): bool => !empty($row['isReady'])),
        'outcome' => array_filter(procedureRows('sp_offerPackageMaster', [10, ...array_fill(0, 13, 0), $actor]),
            static fn (array $row): bool => $row['aprvrRspnsCount'] == $row['aprvrCount'] && empty($row['offPckgResponseCode'])),
    };
    $queue = [];
    foreach ($eligible as $row) {
        $queue[$row['stId']] ??= $row;
    }
    $listFields = array_flip(['stId', 'fullname', 'roleInterest', 'jobTitle', 'source', 'recruiter',
        'departmentName', 'salaryOffer', 'totalScore', 'scoreCard']);
    if ($method === 'GET' && !isset($query['id'])) {
        return ['rows' => array_values(array_map(static fn (array $row): array => array_intersect_key($row, $listFields)
            + ['canReview' => true], $queue))];
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    if (!is_string($id) || !isset($queue[$id])) {
        throw new ApiError('This candidate is no longer in the offer queue.', 404);
    }
    $row = $queue[$id];
    $candidate = array_intersect_key($row, $listFields);
    if ($phase === 'build') {
        return recruitmentOfferBuild($method, $input, $candidate, $id, $actor);
    }
    $canRecordOutcome = $phase === 'outcome' && (isRecordAuthor($user, $row['createdBy'] ?? null)
        || canEditDepartment($user, candidateDepartment($row, $actor)));
    if ($phase === 'outcome' && $method === 'POST' && !$canRecordOutcome) {
        throw new ApiError('Only the offer creator or members of the hiring department can record an outcome.', 403);
    }
    $details = procedureRows('sp_offerPackageMaster', [0, 0, $id, ...array_fill(0, 11, 0), $actor]);
    if ($details === []) {
        throw new ApiError('The offer details are unavailable.', 409);
    }
    $offer = array_intersect_key($details[0], array_flip(['versionCode', 'basicPay', 'allowance', 'vrblCommsn',
        'startDate', 'payFreq', 'currency', 'remarks']));
    if ($phase === 'approval') {
        $awaitsDecision = static fn (array $row): bool => (string) $row['identityId'] === $actor
            && in_array($row['responseCode'] ?? null, [null, ''], true);
        $canRespond = array_filter($details, $awaitsDecision) !== [];
        if ($method === 'GET') {
            $templates = [];
            if ($canRespond && ($query['counter'] ?? '') === '1') {
                $templates = offerCounterTemplates($id, $actor);
            }
            $benefitCodes = json_decode((string) ($details[0]['benifits2'] ?? ''), true);
            $benefits = is_array($benefitCodes) && $benefitCodes !== []
                ? array_values(array_filter(procedureRows('sp_rbp_earnings', [0, 0, '']),
                    static fn (array $earning): bool => in_array($earning['earningCode'], $benefitCodes)))
                : [];
            return ['candidate' => $candidate, 'offer' => $offer, 'canRespond' => $canRespond,
                'benefits' => array_column($benefits, 'earningName'), 'templates' => $templates,
                'history' => offerVersionHistory($id, $actor, $offer['versionCode'] ?? null),
                'approvers' => array_map(static fn (array $row): array => array_intersect_key($row,
                    array_flip(['approverFullname', 'apprvrPosition', 'responseCode'])) + ['canRespond' => $awaitsDecision($row)], $details)];
        }
        $response = $input['response'] ?? null;
        if (!$canRespond || !in_array($response, [0, 1, 2], true)) {
            throw new ApiError('This offer is no longer awaiting your decision.', 409);
        }
        if ($response === 2) {
            $templateId = $input['templateId'] ?? '';
            $remarks = $input['remarks'] ?? '';
            if (!is_string($templateId) || $templateId === '' || !is_string($remarks) || strlen($remarks) > 4000) {
                throw new ApiError('Choose a counteroffer template and review the remarks.', 422);
            }
            foreach (offerCounterTemplates($id, $actor) as $template) {
                if ($template['id'] === $templateId) {
                    $document = $input['documentHtml'] ?? $template['html'];
                    if (!is_string($document) || strlen($document) > 200000) {
                        throw new ApiError('The counteroffer document exceeds the maximum size or is invalid.', 422);
                    }
                    $html = safeSetupDocument($document);
                    if (trim(html_entity_decode(strip_tags($html))) === '') {
                        throw new ApiError('Enter the counteroffer document content.', 422);
                    }
                    procedureRows('sp_counterOfferMaster', [1, 0, $id, $html, $remarks, 1, $actor], true);
                    return recruitmentMailResult(['saved' => true], static fn (): array =>
                        recruitmentStaffMail([$details[0]['createdBy'] ?? ''], 'Offer counteroffer submitted',
                            "An approver submitted a counteroffer for application $id. Open Offer Log & Outcome in Payfactor to review it."));
                }
            }
            throw new ApiError('This counteroffer template is unavailable.', 422);
        }
        procedureRows('sp_approvalApproversOfferResponse', [1, 0, $id, $response, '', 1, $actor], true);
        $readyForOutcome = $response === 1 && array_filter($details, static fn (array $row): bool =>
            (string) ($row['responseCode'] ?? '') !== '1' && !$awaitsDecision($row)) === [];
        $decision = $response === 1 ? 'approved' : 'rejected';
        $message = $readyForOutcome
            ? "Approval is complete for application $id. Open Offer Log & Outcome in Payfactor to record the applicant’s response when available."
            : "An approver $decision the offer for application $id. Open Payfactor to review its current status.";
        return recruitmentMailResult(['saved' => true, 'readyForOutcome' => $readyForOutcome], static fn (): array =>
            recruitmentStaffMail([$details[0]['createdBy'] ?? ''], 'Offer approval response', $message));
    }
    if ($method === 'POST' && ($input['operation'] ?? '') === 'decline-counteroffers') {
        $readyForOutcome = declinePendingCounteroffers($id, $details);
        return ['saved' => true, 'readyForOutcome' => $readyForOutcome];
    }
    $counters = selectRows('SELECT DISTINCT counter.id, counter.remarks, counter.fullName, counter.timeAgo,
        counter.status, counter.statusName, package.versionCode, package.status AS packageStatus
        FROM vw_rbp_counterOfferMaster AS counter
        JOIN offerPackageMaster AS package ON package.id = counter.opId
        WHERE package.stId = ?
        ORDER BY counter.id DESC', [$id]);
    $counterId = ($method === 'GET' ? $query : $input)['counterId'] ?? null;
    if ($counterId !== null) {
        if (!is_string($counterId) || !in_array($counterId, array_map('strval', array_column($counters, 'id')), true)) {
            throw new ApiError('This counteroffer is unavailable for the selected offer.', 404);
        }
        if ($method === 'GET') {
            require_once __DIR__ . '/../recruitment-setup/data.php';
            $counter = procedureRows('sp_counterOfferMaster', [0, $counterId, 0, 0, 0, 0, $actor])[0] ?? [];
            return ['html' => safeSetupDocument((string) ($counter['htmlContent'] ?? ''))];
        }
        $activeCounters = array_filter($counters, static fn (array $counter): bool => (string) $counter['packageStatus'] === '1');
        if (($input['operation'] ?? '') !== 'return-for-revision' || !in_array($counterId, array_map('strval', array_column($activeCounters, 'id')), true)) {
            throw new ApiError('Choose an available counteroffer action.', 422);
        }
        procedureRows('sp_offerPackageMaster', [2, 0, $id, ...array_fill(0, 11, 0), $actor], true);
        return ['saved' => true];
    }
    $pendingCounter = in_array('1', array_map('strval', array_column($counters, 'status')), true);
    $approvalsResolved = offerApprovalsResolved($details);
    if ($method === 'GET') {
        return ['candidate' => $candidate, 'offer' => $offer,
            'canRecordOutcome' => $canRecordOutcome, 'hasPendingCounter' => $pendingCounter, 'approvalsResolved' => $approvalsResolved,
            'canAccept' => !$pendingCounter && $approvalsResolved,
            'history' => offerVersionHistory($id, $actor, $offer['versionCode'] ?? null),
            'approvers' => array_map(static fn (array $row): array => array_intersect_key($row,
                array_flip(['approverFullname', 'apprvrPosition', 'responseCode'])), $details),
            'counters' => $counters];
    }
    $response = $input['response'] ?? null;
    $remarks = $input['remarks'] ?? '';
    $terms = ($input['terms'] ?? false) === true;
    $attachment = $input['file'] ?? '';
    if (!in_array($response, [1, 2], true) || !is_string($remarks) || strlen($remarks) > 4000
        || !is_string($attachment) || strlen($attachment) > 2100000) {
        throw new ApiError('Review the offer response and attachment.', 422);
    }
    if ($response === 1) {
        if ($pendingCounter) {
            throw new ApiError('Resolve every pending counteroffer before recording acceptance.', 422);
        }
        if (!$approvalsResolved) {
            throw new ApiError('Resolve the current offer’s approval decisions before recording acceptance.', 422);
        }
        if (!$terms) {
            throw new ApiError('Confirm that the candidate accepted the terms.', 422);
        }
    }
    if ($attachment !== '') {
        $prefix = 'data:application/pdf;base64,';
        $pdf = str_starts_with($attachment, $prefix) ? base64_decode(substr($attachment, strlen($prefix)), true) : false;
        if ($pdf === false || !str_starts_with($pdf, '%PDF-')) {
            throw new ApiError('Choose a PDF attachment.', 422);
        }
    }
    $attachments = ['confTermsOfAccpt' => (int) ($response === 1 && $terms),
        'attachSignedCopy' => (int) ($response === 1 && $attachment !== ''), 'file' => $attachment];
    procedureRows('sp_offerPackageResponse', [1, 0, $id, $response, $remarks,
        json_encode($attachments, JSON_THROW_ON_ERROR), 1, $actor], true);
    $outcome = $response === 1 ? 'accepted' : 'declined';
    return recruitmentMailResult(['saved' => true], static fn (): array => array_merge(
        recruitmentStaffMail([$details[0]['createdBy'] ?? ''], 'Offer response recorded',
            "The offer for application $id was recorded as $outcome. Open Payfactor for details."),
        recruitmentApplicantMail($input, $id, 'Your response to the job offer',
            "Thank you for your response. We recorded the offer for your application as $outcome. Contact your recruitment team if you have any questions.")));
}

function declinePendingCounteroffers(string $id, array $details): bool
{
    $packageId = (string) $details[0]['id'];
    $db = db();
    $db->beginTransaction();
    try {
        $active = selectRows('SELECT id FROM offerPackageMaster WHERE id = ? AND stId = ? AND status = 1 FOR UPDATE', [$packageId, $id]);
        $outcome = selectRows('SELECT id FROM offerPackageResponse WHERE opId = ? FOR UPDATE', [$packageId]);
        if ($active === [] || $outcome !== []) {
            throw new ApiError('This offer is no longer awaiting an outcome.', 409);
        }
        $statement = $db->prepare('UPDATE counterOfferMaster AS counter
            JOIN offerPackageMaster AS package ON package.id = counter.opId
            SET counter.status = 0 WHERE package.stId = ? AND counter.status = 1');
        $statement->execute([$id]);
        if ($statement->rowCount() === 0) {
            throw new ApiError('There are no pending counteroffers to decline.', 409);
        }
        $readyForOutcome = offerApprovalsResolved($details);
        $db->commit();
        return $readyForOutcome;
    } catch (Throwable $error) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $error;
    }
}

function offerCounterTemplates(string $id, string $actor): array
{
    require_once __DIR__ . '/../recruitment-setup/data.php';
    $candidate = procedureRows('sp_candidateMovement', [0, 0, $id, 0, 0, 0, 0, 0, 0])[0] ?? [];
    $department = $candidate['deptCode'] ?? '';
    if (in_array(trim((string) $department), ['', '0'], true)) {
        return [];
    }
    $fields = [
        '$today' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('M j, Y'),
        '$appFullname' => (string) ($candidate['fullname'] ?? ''),
        '$position' => (string) ($candidate['roleInterest'] ?? ''),
        '$deptName' => (string) ($candidate['departmentName'] ?? ''),
        '$location' => (string) ($candidate['location'] ?? ''),
        '$jobType' => (string) ($candidate['workm'] ?? ''),
        '$hmName' => (string) ($candidate['hmFullname'] ?? ''),
    ];
    $templates = procedureRows('sp_documentsMaster', [0, 0, 'CNTOFFR', $department, 0, 0, 0, 0, $actor]);
    return array_map(static fn (array $template): array => ['id' => (string) $template['id'],
        'name' => $template['name'], 'html' => safeSetupDocument((string) ($template['htmlContent'] ?? ''), $fields)], $templates);
}

function offerVersionHistory(string $id, string $actor, ?string $currentVersion = null): array
{
    $versions = procedureRows('sp_offerPackageMaster', [4, 0, $id, ...array_fill(0, 11, 0), $actor]);
    $history = [];
    foreach (array_unique(array_filter(array_column($versions, 'versionCode'), 'strlen')) as $versionCode) {
        if ($versionCode === $currentVersion) {
            continue;
        }
        foreach (procedureRows('sp_offerPackageMaster', [14, 0, 0, $versionCode, ...array_fill(0, 10, 0), $actor]) as $version) {
            if ((string) $version['stId'] === $id) {
                $history[] = array_intersect_key($version, array_flip(['versionCode', 'basicPay', 'allowance',
                    'vrblCommsn', 'startDate', 'payFreq', 'currency', 'remarks']));
                break;
            }
        }
    }
    return $history;
}

function recruitmentOfferBuild(string $method, array $input, array $candidate, string $id, string $actor): array
{
    $detail = procedureRows('sp_candidateMovement', [0, 0, $id, 0, 0, 0, 0, 0, 0])[0] ?? null;
    if ($detail === null) {
        throw new ApiError('The candidate details are unavailable.', 409);
    }
    $earnings = procedureRows('sp_rbp_earnings', [0, 0, '']);
    $frequency = array_column(procedureRows('sp_rbp_pay_frequency', [0]), 'payrollType');
    $routes = procedureRows('sp_approvalMatrixOffer', [0, 0, 0, 0, $detail['deptCode'], 0, 0, 0, 0, $actor]);
    if ($method === 'GET') {
        $series = procedureRows('sp_offerPackageSeries', [2, 0, 0, 0, 0])[0]['maxId'] ?? '';
        return ['candidate' => $candidate, 'version' => 'STID' . $id . ' - ' . $series,
            'basePay' => $candidate['salaryOffer'] ?? $detail['salaryOffer'] ?? 0,
            'history' => offerVersionHistory($id, $actor),
            'frequency' => $frequency, 'earnings' => array_map(static fn (array $row): array =>
                array_intersect_key($row, ['earningCode' => true, 'earningName' => true]), $earnings),
            'routes' => array_map(static fn (array $row): array =>
                array_intersect_key($row, ['code' => true, 'rule' => true, 'aprvrs' => true]), $routes)];
    }
    foreach (['basePay', 'allowance', 'commission'] as $name) {
        if (!is_string($input[$name] ?? null) || !preg_match('/^\d{1,12}(?:\.\d{1,2})?$/D', $input[$name])) {
            throw new ApiError('Enter valid compensation amounts.', 422);
        }
    }
    $benefits = $input['benefits'] ?? null;
    $route = $input['rule'] ?? null;
    $version = $input['version'] ?? '';
    $pay = $input['frequency'] ?? '';
    $remarks = $input['remarks'] ?? '';
    $start = $input['startDate'] ?? '';
    $day = is_string($start) && !str_contains($start, chr(0)) ? DateTimeImmutable::createFromFormat('!Y-m-d', $start) : false;
    if (!is_array($benefits) || !array_is_list($benefits)
        || array_filter($benefits, static fn ($code): bool => !in_array($code, array_map('strval', array_column($earnings, 'earningCode')), true))
        || !in_array($route, array_map('strval', array_column($routes, 'code')), true)
        || !is_string($version) || trim($version) === '' || strlen($version) > 100
        || ($pay !== '' && !in_array($pay, $frequency, true)) || $day === false || $day->format('Y-m-d') !== $start
        || !is_string($remarks) || strlen($remarks) > 4000) {
        throw new ApiError('Review the offer version, start date, benefits, pay frequency and approval rule.', 422);
    }
    procedureRows('sp_offerPackageMaster', [1, 0, $id, $version, $input['basePay'], $input['allowance'], $input['commission'],
        json_encode(array_values(array_unique($benefits)), JSON_THROW_ON_ERROR), $start, $pay, 'php', $route, $remarks, 1, $actor], true);
    return recruitmentMailResult(['saved' => true], static function () use ($route, $id): array {
        $approvers = selectRows('SELECT DISTINCT identityCode FROM approvalApproversOffer WHERE approvalCode = ?', [$route]);
        return recruitmentStaffMail(array_column($approvers, 'identityCode'), 'Offer approval requested',
            "An offer for application $id was submitted for approval. Open Offer Approval in Payfactor to review it.", true);
    });
}
