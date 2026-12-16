<?php

declare(strict_types=1);

function recruitmentPosting(string $route, string $method, array $query, array $input, array $user): array
{
    $actor = $user['id'];
    $draft = $route === 'draftPosting';
    $queue = array_filter(procedureRows('sp_jobRequestMaster', [11, ...array_fill(0, 14, 0), $actor]),
        static fn (array $row): bool => (int) $row['statusCode'] === ($draft ? 2 : 1));
    $columns = ['id', 'position', 'departmentName', 'hiringManager', 'location', 'maxCount', 'requestDate', 'salaryOffer'];
    if ($method === 'GET' && !isset($query['id'])) {
        return ['rows' => array_values(array_map(static fn (array $row): array =>
            array_intersect_key($row, array_flip($columns)), $queue))];
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    if (!is_string($id) || ($posting = array_filter($queue, static fn (array $row): bool => (string) $row['id'] === $id)) === []) {
        throw new ApiError('This requisition is no longer in the posting queue.', 404);
    }
    $row = reset($posting);
    $templates = $draft ? [] : procedureRows('sp_documentsMaster',
        [0, 0, 'JBPSTNG', $row['departmentCode'], 0, 0, 0, 0, $actor]);
    if ($method === 'GET' || !$draft) {
        $detail = (procedureRows('sp_jobRequestMaster', [0, $id, ...array_fill(0, 13, 0), $actor])[0] ?? []) + $row;
        $fields = [
            '$position' => (string) ($detail['position'] ?? $row['position'] ?? '[Job title]'),
            '$deptName' => (string) ($detail['departmentName'] ?? $row['departmentName'] ?? '[Department]'),
            '$location' => (string) ($detail['location'] ?? $row['location'] ?? '[Location]'),
            '$today' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d'),
        ];
    }
    if ($method === 'GET') {
        $formats = array_map(static fn (array $template): array => ['id' => (string) $template['id'],
            'name' => $template['name'], 'html' => safeSetupDocument((string) ($template['htmlContent'] ?? ''), $fields)], $templates);
        $draftHtml = $draft ? (selectRows('SELECT htmlContent FROM jobPostedMaster WHERE jobReqId = ? LIMIT 1',
            [$id])[0]['htmlContent'] ?? '') : '';
        return ['posting' => array_intersect_key($detail, array_flip($columns)), 'templates' => $formats,
            'draftHtml' => $draftHtml === '' ? '' : safeSetupDocument($draftHtml, $fields)];
    }
    $html = '';
    if (!$draft) {
        $templateId = $input['templateId'] ?? '';
        foreach ($templates as $template) {
            if ((string) $template['id'] === $templateId) {
                $document = $input['documentHtml'] ?? (string) ($template['htmlContent'] ?? '');
                if (!is_string($document) || strlen($document) > 200000) {
                    throw new ApiError('The posting document exceeds the maximum size or is invalid.', 422);
                }
                $html = safeSetupDocument($document, isset($input['documentHtml']) ? [] : $fields);
                break;
            }
        }
        if (trim($html) === '') {
            throw new ApiError('Select an available posting template with document content.', 422);
        }
    }
    return withRequisitionStateLock($id, true, static function (array $rows) use ($draft, $id, $html, $actor): array {
        $current = array_column($rows, null, 'id')[$id] ?? null;
        if ($current === null || (int) $current['status'] !== ($draft ? 2 : 1)) {
            throw new ApiError('This requisition is no longer in the posting queue.', 409);
        }
        procedureRows('sp_jobPostedMaster', [$draft ? 2 : 1, 0, $id, $html, 0, $actor], true);
        return ['saved' => true];
    });
}
