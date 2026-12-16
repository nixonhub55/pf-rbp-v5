<?php

declare(strict_types=1);

require_once __DIR__ . '/../requisition/state.php';

function openSourcingRequisitions(string $actor): array
{
    return excludeFilledRequisitions(procedureRows('sp_sourcingTrackerMaster', [0, 0, 0, 0, 0, 0, 0, 0, 0, $actor]));
}

function sourcingTracker(string $method, array $query, array $input, string $actor): array
{
    $id = $method === 'POST' ? ($input['id'] ?? null) : ($query['id'] ?? '0');
    if (!is_string($id) || !ctype_digit($id) || strlen($id) > 10
        || (($method === 'POST' || isset($query['id'])) && (int) $id === 0)) {
        throw new ApiError('Select a valid requisition.', 422);
    }
    $columns = array_flip(['jobReqId', 'code', 'title', 'departmentName', 'costName', 'location', 'workMode']);
    if ($id === '0') {
        return ['rows' => array_map(static fn (array $row): array => array_intersect_key($row, $columns),
            openSourcingRequisitions($actor))];
    }
    $rows = procedureRows('sp_sourcingTrackerMaster', [0, $id, 0, 0, 0, 0, 0, 0, 0, $actor]);
    $job = $rows[0] ?? null;
    if ($job === null) {
        throw new ApiError('This sourcing requisition is unavailable.', 404);
    }
    $channels = [];
    foreach (procedureRows('sp_postExternalChannerMaster', [0, 0, $id, 0, 0, 0, 0, 0, 0]) as $channel) {
        $code = (string) ($channel['channelCode'] ?? '');
        if ($code !== '') {
            $channels[$code] = ['code' => $code, 'name' => (string) ($channel['channel'] ?? $code)];
        }
    }
    if ($method === 'POST') {
        $code = $input['channelCode'] ?? null;
        $name = is_string($input['fullName'] ?? null) ? trim($input['fullName']) : '';
        $remarks = $input['remarks'] ?? '';
        if (!is_string($code) || !isset($channels[$code])) {
            throw new ApiError('Select an external channel configured for this requisition.', 422);
        }
        if (!preg_match('/\A.{1,100}\z/su', $name)
            || !is_string($remarks) || !preg_match('/\A.{0,300}\z/su', $remarks)) {
            throw new ApiError('Enter a full name of up to 100 characters and remarks of up to 300 characters.', 422);
        }
        procedureRows('sp_sourcingTrackerMaster', [1, 0, $id, $code, null, 'external', $name, trim($remarks), 1, $actor], true);
        return ['saved' => true];
    }
    $enabled = (int) ($job['intEnabled'] ?? 0) === 1;
    $leadColumns = array_flip(['channel', 'fullName', 'remarks', 'system_date', 'status', 'recruiterName']);
    $leads = static fn (string $type): array => array_map(
        static fn (array $row): array => array_intersect_key($row, $leadColumns),
        procedureRows('sp_sourcingTrackerMaster', [2, 0, $id, 0, 0, $type, 0, 0, 0, $actor]));
    $counts = procedureRows('sp_vw_rbp_candidate_counts', [0, $id, 0, 0, $actor])[0] ?? [];
    return [
        'job' => array_intersect_key($job, $columns + array_flip(['jobCategoryName', 'maxCount', 'hmName', 'hrName'])),
        'counts' => array_intersect_key($counts, array_flip(['Leads', 'Contacted', 'NoiInt', 'Interview'])),
        'internalEnabled' => $enabled,
        'internal' => $enabled ? $leads('internal') : [],
        'external' => $leads('external'),
        'externalChannels' => array_values($channels),
    ];
}
