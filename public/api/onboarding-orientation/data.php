<?php

declare(strict_types=1);

require_once __DIR__ . '/../recruitment-mail.php';

function onboardingOrientation(string $method, array $query, array $input, array $user): array
{
    $actor = $user['id'];
    $candidates = [];
    foreach (procedureRows('sp_offerPackageMaster', [13, ...array_fill(0, 13, 0), $actor]) as $row) {
        $candidates[$row['stId']] ??= ['canEdit' => canEditDepartment($user, candidateDepartment($row, $actor))] + array_intersect_key($row, array_flip(['stId', 'fullname', 'jobTitle', 'isStarted']));
    }
    if ($method === 'GET' && !isset($query['id'])) {
        return ['candidates' => array_values($candidates)];
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    if (!is_string($id) || !isset($candidates[$id])) {
        throw new ApiError('This candidate is no longer in the orientation queue.', 404);
    }
    if (!$candidates[$id]['canEdit']) {
        throw new ApiError('Only members of this department can make changes.', 403);
    }
    $details = procedureRows('sp_startDateAndOrientation', [0, 0, $id, 0, 0, 0, 0, 0, 0, 0, 0, $actor])[0] ?? [];
    $times = procedureRows('sp_time_picker', [0]);
    $checklist = procedureRows('sp_orientationCheckList', [0, 0, 0, 0, '[]', 0, $actor]);
    $contacts = procedureRows('sp_orientationContacts', [0, 0, 0, 0, '[]', 0, $actor]);
    if ($method === 'GET') {
        return [
            'candidate' => $candidates[$id],
            'details' => array_intersect_key($details, array_flip(['startDate', 'startTime', 'workMode', 'location',
                'hmName', 'departmentName', 'probationPeriod', 'orType', 'contacts', 'checkList', 'isStarted'])),
            'times' => array_map(static fn (array $row): array => array_intersect_key($row, ['val' => true, 'txt' => true]), $times),
            'contacts' => array_map(static fn (array $row): array => array_intersect_key($row, ['code' => true, 'name' => true]), $contacts),
            'checklist' => array_map(static fn (array $row): array => array_intersect_key($row, ['code' => true, 'name' => true]), $checklist),
        ];
    }
    if (!empty($details['isStarted']) || !empty($candidates[$id]['isStarted'])) {
        throw new ApiError('This start date has already been confirmed.', 409);
    }
    $mode = match ($input['operation'] ?? '') {
        'save' => 1, 'confirm' => 5,
        default => throw new ApiError('Choose an orientation action.', 422),
    };
    if ($mode === 5 && empty($details['startDate'])) {
        throw new ApiError('Save the orientation before confirming the start date.', 422);
    }
    $start = $input['startDate'] ?? '';
    $probation = $input['probationPeriod'] ?? '';
    $time = $input['startTime'] ?? '';
    $type = $input['orType'] ?? '';
    $validDate = static function (mixed $date): bool {
        $value = is_string($date) && !str_contains($date, chr(0)) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
        return $value !== false && $value->format('Y-m-d') === $date;
    };
    if (!$validDate($start) || ($probation !== '' && (!$validDate($probation) || $probation < $start))
        || !in_array($time, array_map('strval', array_column($times, 'val')), true)
        || !in_array($type, ['In-person', 'Virtual'], true)) {
        throw new ApiError('Enter a valid start date, time, probation end date and orientation type.', 422);
    }
    $choices = [];
    foreach (['checklist' => $checklist, 'contacts' => $contacts] as $key => $options) {
        $codes = $input[$key] ?? null;
        if (!is_array($codes) || !array_is_list($codes)
            || array_filter($codes, static fn ($code): bool => !in_array($code, array_map('strval', array_column($options, 'code')), true))) {
            throw new ApiError('Review the orientation contacts and checklist items.', 422);
        }
        $choices[$key] = json_encode(array_values(array_unique($codes)), JSON_THROW_ON_ERROR);
    }
    procedureRows('sp_startDateAndOrientation', [$mode, 0, $id, $start, $time, $probation, $type, $choices['checklist'],
        $choices['contacts'], $mode === 5 ? 1 : 0, 1, $actor], true);
    if ($mode !== 5) {
        return ['saved' => true];
    }
    $label = array_column($times, 'txt', 'val')[$time] ?? $time;
    return recruitmentApplicantUpdate($input, $id, 'Your start date and orientation',
        "Your start date is confirmed for $start at $label. Orientation is $type. Contact your recruitment team for joining instructions.");
}
