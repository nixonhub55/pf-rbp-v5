<?php

declare(strict_types=1);

require_once __DIR__ . '/../requisition/state.php';
require_once __DIR__ . '/../recruitment-mail.php';

function openCandidateEngagementQueue(string $actor): array
{
    $rows = procedureRows('sp_candidate_engagement', [0, 0, 0, 0, 0, $actor]);
    return excludeFilledRequisitions($rows);
}

function candidateEngagement(array $query, string $actor, bool $write = false): array
{
    $id = $query['id'] ?? null;
    if (($write || $id !== null) && (!is_string($id) || !preg_match('/^[1-9][0-9]{0,9}$/D', $id))) {
        throw new ApiError('Select a valid candidate.', 422);
    }
    $columns = array_flip(['stId', 'fullname', 'channelName', 'jobFamilyName', 'title', 'aging', 'status']);
    $queue = openCandidateEngagementQueue($actor);
    if ($id === null) {
        return ['rows' => array_map(static fn (array $row): array => array_intersect_key($row, $columns), $queue)];
    }
    $candidate = array_column($queue, null, 'stId')[$id] ?? null;
    if ($candidate === null) {
        throw new ApiError('This candidate is unavailable in your engagement queue.', 404);
    }
    if ($write) {
        saveCandidateEngagement($id, $actor, $query);
        if (($query['operation'] ?? '') === 'decision') {
            $message = match ($query['decision']) {
                1 => 'Your application has progressed to the next stage. The recruitment team will be in touch about the next steps.',
                2 => 'Thank you for your interest. We will not be moving forward with your application at this time.',
                3 => 'Your application is still under review. The recruitment team will be in touch when there is an update.',
            };
            return recruitmentApplicantUpdate($query, $id, 'Application status update', $message);
        }
        return ['saved' => true];
    }
    $touchPoints = procedureRows('sp_touchPointMaster', [0, 0, $id, 0, 0, 0, 0, 0]);
    $logs = procedureRows('sp_commLogsMaster', [0, 0, $id, 0, 0, 0, 0]);
    $overview = procedureRows('sp_candidateOverView', [0, 0, $id, 0, 0, 0, $actor])[0] ?? [];
    usort($logs, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);
    $pick = static fn (array $rows, array $keys): array => array_map(
        static fn (array $row): array => array_intersect_key($row, array_flip($keys)), $rows);
    return [
        'candidate' => array_intersect_key($candidate, $columns),
        'touchPoints' => $pick($touchPoints, ['code', 'name', 'planDate', 'isSelected', 'disabled']),
        'logs' => array_map(static fn (array $row): array =>
            array_intersect_key($row, array_flip(['id', 'tpCode', 'outcome', 'remarks', 'system_date', 'status']))
            + ['canDelete' => (string) $row['createdBy'] === $actor], $logs),
        'heat' => (int) ($overview['heat'] ?? 0),
        'eligibilityRemarks' => (string) ($overview['remarks'] ?? ''),
    ];
}

function saveCandidateEngagement(string $id, string $actor, array $input): void
{
    $operation = $input['operation'] ?? '';
    if ($operation === 'decision') {
        $decision = $input['decision'] ?? null;
        $heat = $input['heat'] ?? null;
        $remarks = $input['remarks'] ?? null;
        if (!in_array($decision, [1, 2, 3], true) || !is_int($heat) || $heat < 1 || $heat > 5
            || !is_string($remarks) || !preg_match('/\A.{0,300}\z/su', $remarks) || ($decision === 1 && trim($remarks) === '')) {
            throw new ApiError('Choose a heat rating from 1 to 5 and enter eligibility reasons before approving.', 422);
        }
        procedureRows('sp_candidateOverView', [1, $decision, $id, $heat, trim($remarks), 1, $actor], true);
        return;
    }
    if ($operation === 'delete-log') {
        $logId = $input['logId'] ?? null;
        $logs = procedureRows('sp_commLogsMaster', [0, 0, $id, 0, 0, 0, 0]);
        $log = is_string($logId) ? (array_column($logs, null, 'id')[$logId] ?? null) : null;
        if ($log === null || (string) $log['createdBy'] !== $actor) {
            throw new ApiError('This communication log is unavailable for deletion.', 403);
        }
        procedureRows('sp_commLogsMaster', [2, $logId, 0, 0, 0, 0, $actor], true);
        return;
    }
    $points = array_column(procedureRows('sp_touchPointMaster', [0, 0, $id, 0, 0, 0, 0, 0]), null, 'code');
    if ($operation === 'plan') {
        $plan = $input['points'] ?? null;
        if (!is_array($plan) || !array_is_list($plan) || $plan === [] || count($plan) > count($points)) {
            throw new ApiError('Select at least one editable touch point and enter its planned date.', 422);
        }
        $ordered = [];
        foreach ($plan as $item) {
            $code = $item['code'] ?? null;
            $date = $item['date'] ?? null;
            if (!is_string($code) || !isset($points[$code]) || isset($ordered[$code])
                || (int) $points[$code]['disabled'] !== 0 || !is_string($date)
                || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                throw new ApiError('Choose valid, unlocked touch points and planned dates.', 422);
            }
            $ordered[$code] = ['code' => $code, 'date' => $date];
        }
        procedureRows('sp_touchPointMapping', [1, 0, $id, 0, 0, 0, json_encode(array_values($ordered), JSON_THROW_ON_ERROR), $actor], true);
        return;
    }
    if ($operation === 'log') {
        $code = $input['code'] ?? null;
        $point = is_string($code) ? ($points[$code] ?? null) : null;
        $outcome = $input['outcome'] ?? null;
        $remarks = $input['remarks'] ?? null;
        if ($point === null || (int) $point['isSelected'] < 1 || !in_array($outcome, [0, 1, 2], true)
            || !is_string($remarks) || !preg_match('/\A.{0,150}\z/su', $remarks)) {
            throw new ApiError('Choose a saved touch point and an outcome, and keep remarks within 150 characters.', 422);
        }
        procedureRows('sp_commLogsMaster', [1, 0, $point['isSelected'], $code, trim($remarks), $outcome, $actor], true);
        return;
    }
    throw new ApiError('Select a valid engagement action.', 422);
}
