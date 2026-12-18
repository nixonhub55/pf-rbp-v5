<?php

declare(strict_types=1);

function postedChannels(string $method, array $query, array $input, string $actor): array
{
    $queue = array_values(array_filter(procedureRows('sp_jobRequestMaster', [11, ...array_fill(0, 14, 0), $actor]),
        static fn (array $row): bool => (int) $row['statusCode'] === 3));
    $columns = array_flip(['id', 'position', 'departmentName', 'location', 'maxCount', 'requestDate']);
    if ($method === 'GET' && !isset($query['id'])) {
        return ['rows' => array_map(static fn (array $row): array => array_intersect_key($row, $columns), $queue)];
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    $job = is_string($id) && $id !== '0' && $id !== '' ? (array_column($queue, null, 'id')[$id] ?? null) : null;
    if ($job === null) {
        throw new ApiError('This posted requisition is unavailable.', 404);
    }
    $operation = $input['operation'] ?? '';
    $centers = $method === 'GET' || $operation === 'internal'
        ? procedureRows('sp_costCenterMaster', [0, 0, 0, $job['departmentCode'], 0, 0, 0, 0]) : [];
    $channels = $method === 'GET' || $operation === 'external'
        ? selectRows('SELECT code, chanel, postType, applyMethod, postingKits AS postingKitsArray
            FROM postChanelMaster WHERE status = 1 ORDER BY id') : [];
    if ($method === 'GET') {
        $today = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
        $internal = procedureRows('sp_postInternalChannerMaster', [0, 0, $id, 0, 0, 0, 0, 0, 0, 0])[0] ?? [];
        return [
            'job' => array_intersect_key($job, $columns),
            'internal' => [
                'enabled' => (int) ($internal['status'] ?? 0) === 1,
                'audience' => (string) ($internal['audienceMode'] ?? '0') === '1' ? '1' : '0',
                'centers' => array_map('strval', channelList($internal['centers'] ?? null)),
                'start' => substr(($internal['startDate'] ?? '') ?: $today->format('Y-m-d'), 0, 10),
                'end' => substr(($internal['endDate'] ?? '') ?: $today->modify('+30 days')->format('Y-m-d'), 0, 10),
            ],
            'centers' => array_map(static fn (array $center): array => [
                'code' => (string) $center['code'], 'name' => $center['costName'],
            ], $centers),
            'channels' => array_map(static fn (array $channel): array => [
                'code' => (string) $channel['code'], 'name' => $channel['chanel'],
                'postType' => $channel['postType'], 'applyMethod' => $channel['applyMethod'],
                'kits' => array_values(array_intersect(channelList($channel['postingKitsArray'] ?? null), ['PDF', 'Snippet', 'UTM'])),
            ], $channels),
            'external' => procedureRows('sp_postExternalChannerMaster', [0, 0, $id, 0, 0, 0, 0, 0, 0]),
            'activity' => procedureRows('sp_postingActivityLogs', [0, $id, $actor]),
        ];
    }
    if ($operation === 'internal') {
        $enabled = $input['enabled'] ?? null;
        $audience = $input['audience'] ?? null;
        $chosen = $input['centers'] ?? null;
        $allowed = array_map('strval', array_column($centers, 'code'));
        if (!is_bool($enabled) || !in_array($audience, ['0', '1'], true) || !is_array($chosen)
            || !array_is_list($chosen) || $chosen !== array_values(array_filter($chosen,
                static fn ($code): bool => is_string($code) && (!$enabled || in_array($code, $allowed, true))))
            || ($enabled && $audience === '1' && $chosen === [])) {
            throw new ApiError('Select a valid internal audience and cost centers.', 422);
        }
        [$start, $end] = $enabled ? channelDates($input) : ['', ''];
        procedureRows('sp_postInternalChannerMaster', [
            1, 0, $id, (int) $enabled, $audience, json_encode($audience === '1' ? $chosen : [], JSON_THROW_ON_ERROR),
            $start, $end, 1, $actor,
        ], true);
    } elseif ($operation === 'external') {
        $code = $input['code'] ?? null;
        $channel = is_string($code) ? (array_column($channels, null, 'code')[$code] ?? null) : null;
        $proof = $input['proof'] ?? [];
        if ($channel === null || !is_array($proof)) {
            throw new ApiError('Select a valid external channel.', 422);
        }
        $kits = [];
        foreach (array_intersect(channelList($channel['postingKitsArray'] ?? null), ['PDF', 'Snippet', 'UTM']) as $type) {
            $value = $proof[$type] ?? '';
            if (!is_string($value) || !validChannelProof($type, $value)) {
                throw new ApiError('Supply valid posting proof. Attachments must be at most 1 MB each.', 422);
            }
            $kits[] = ['type' => $type, 'value' => $value];
        }
        [$start, $end] = channelDates($input);
        procedureRows('sp_postExternalChannerMaster', [
            1, 0, $id, $code, json_encode($kits, JSON_THROW_ON_ERROR), $start, $end, 1, $actor,
        ], true);
    } else {
        throw new ApiError('Select a channel action.', 422);
    }
    return ['saved' => true];
}

function channelList(?string $value): array
{
    $decoded = json_decode($value ?? '[]', true);
    return is_array($decoded) ? array_values(array_filter($decoded, 'is_scalar')) : [];
}

function channelDates(array $input): array
{
    $start = $input['start'] ?? null;
    $end = $input['end'] ?? null;
    foreach ([$start, $end] as $date) {
        if (!is_string($date) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new ApiError('Enter valid posting dates.', 422);
        }
    }
    if ($start > $end) {
        throw new ApiError('The end date must be on or after the start date.', 422);
    }
    return [$start, $end];
}

function validChannelProof(string $type, string $value): bool
{
    if ($value === '') {
        return true;
    }
    if ($type === 'UTM') {
        return strlen($value) <= 2048 && preg_match('~^https?://~i', $value)
            && filter_var($value, FILTER_VALIDATE_URL) !== false;
    }
    $mime = $type === 'PDF' ? 'application/pdf' : 'image/(?:png|jpeg|webp|gif)';
    return strlen($value) <= 1398150 && preg_match('~^data:' . $mime . ';base64,[A-Za-z0-9+/]+={0,2}$~D', $value);
}
