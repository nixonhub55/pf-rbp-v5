<?php

declare(strict_types=1);

require_once __DIR__ . '/../onboarding-handover/data.php';

function syncedEmployeeProfileIds(array $ids): array
{
    if ($ids === []) {
        return [];
    }
    $placeholders = implode(', ', array_fill(0, count($ids), '?'));
    return array_column(selectRows("
        SELECT DISTINCT profile.stId FROM rpbIdentity AS profile
        JOIN identity AS employee ON employee.identityId = JSON_UNQUOTE(JSON_EXTRACT(
            CASE WHEN JSON_VALID(profile.jsonFields) THEN profile.jsonFields ELSE '{}' END, '$.identityId'))
        JOIN identityValidator AS validation ON validation.code = employee.code AND validation.identityId = employee.identityId
        WHERE profile.stId IN ($placeholders) AND employee.identityId <> ''", $ids), 'stId');
}

function pendingEmployeeProfileOffers(array $user): array
{
    $candidates = [];
    // Ready for Day 1 moves the candidate from onboarding (13) to hired (15).
    foreach ([13, 15] as $mode) {
        foreach (onboardingOfferRows($mode, $user) as $row) {
            if ($row['aprvrRspnsCount'] == $row['aprvrCount'] && (string) $row['offPckgResponseCode'] === '1') {
                $candidates[$row['stId']] ??= $row;
            }
        }
    }
    return array_diff_key($candidates, array_flip(syncedEmployeeProfileIds(array_keys($candidates))));
}

function employeeProfileSync(string $method, array $query, array $input, array $user): array
{
    $actor = $user['id'];
    $candidates = array_map(static fn (array $row): array => [
        'canEdit' => !empty($row['isAssignedDocumentSpecialist']) || canEditDepartment($user, candidateDepartment($row, $actor)),
    ] + array_intersect_key($row, array_flip(['stId', 'fullname', 'jobTitle', 'isStarted'])), pendingEmployeeProfileOffers($user));
    if ($method === 'GET' && !isset($query['id'])) {
        return ['candidates' => array_values($candidates)];
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    if (!is_string($id) || !isset($candidates[$id])) {
        throw new ApiError('This candidate is no longer available for profile sync.', 404);
    }
    if (!$candidates[$id]['canEdit']) {
        if ($method === 'GET') {
            return ['candidate' => $candidates[$id], 'fields' => [], 'division' => (object) []];
        }
        throw new ApiError('Only members of this department can make changes.', 403);
    }
    $rows = procedureRows('sp_rpbIdentity', [0, 0, $id, 0, 0, $actor]);
    $labels = ['firstName' => 'First name', 'lastName' => 'Last name', 'identityId' => 'Identity ID',
        'paymentType' => 'Payment type', 'tinNo' => 'TIN', 'philhealthNo' => 'PhilHealth number', 'sssNo' => 'SSS number',
        'pagibigNo' => 'Pag-IBIG number', 'hmoNo' => 'HMO number', 'batchId' => 'Payroll group'];
    $fields = array_map(static fn (array $row): array =>
        array_intersect_key($row, ['fieldName' => true, 'val' => true, 'type' => true, 'xmpl' => true])
        + ['label' => $labels[$row['fieldName']] ?? $row['fieldName']], $rows);
    if ($method === 'GET') {
        $division = procedureRows('sp_vw_rbp_employmentDivision', [0, $id, 0, 0, 0, 0, 0, 0])[0] ?? [];
        return ['candidate' => $candidates[$id], 'fields' => $fields, 'division' => array_intersect_key($division,
            array_flip(['departmentCode', 'jobCategoryCode', 'workMode', 'empTypeCode', 'locationCode']))];
    }
    if (($input['operation'] ?? '') === 'save') {
        $values = $input['values'] ?? null;
        if (!is_array($values) || $values === [] || array_diff(array_keys($values), array_column($fields, 'fieldName'))
            || array_filter($values, static fn ($value): bool => !is_string($value) || strlen($value) > 4096)) {
            throw new ApiError('Review the employee profile fields.', 422);
        }
        $saved = json_decode($rows[0]['jsonFields'] ?? '{}', true);
        procedureRows('sp_rpbIdentity', [1, 0, $id, json_encode(array_replace(is_array($saved) ? $saved : [], $values),
            JSON_THROW_ON_ERROR), 1, $actor], true);
        return ['saved' => true];
    }
    if (($input['operation'] ?? '') !== 'sync') {
        throw new ApiError('Choose a profile action.', 422);
    }
    try {
        procedureRows('sp_rpbIdentity', [5, 0, $id, '[]', 0, $actor], true);
    } catch (ApiError $error) {
        if ($error->getCode() !== 422) {
            throw $error;
        }
        throw new ApiError(employeeProfileValidationMessage($error->getMessage(), $labels), 422, $error);
    }
    return ['synced' => true];
}

function employeeProfileValidationMessage(string $message, array $labels): string
{
    $blocks = preg_replace('~</(?:div|p|li)>|<br\s*/?>~i', "\n", $message);
    $plain = html_entity_decode(strip_tags($blocks), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = array_filter(array_map('trim', explode("\n", $plain)), 'strlen');
    $messages = array_map(static function (string $line) use ($labels): string {
        $line = preg_replace_callback('/\b[A-Za-z][A-Za-z0-9]*\b/',
            static fn (array $word): string => $labels[$word[0]] ?? $word[0], $line);
        return preg_replace('/ cannot be blank!?$/i', ' is required.', $line);
    }, $lines);
    return $messages === [] ? 'The employee profile could not be synced.' : implode("\n", $messages);
}
