<?php

declare(strict_types=1);

require_once __DIR__ . '/../recruitment-mail.php';

function candidateWorkflow(string $route, string $method, array $query, array $input, array $user): array
{
    $actor = $user['id'];
    if ($route === 'myInterviews') {
        return candidateAssessment($method, $query, $input, $user);
    }
    $interview = $route === 'interviewOutcomeAndStageTransition';
    if (in_array(trim($actor), ['', '0'], true)) {
        throw new ApiError('Sign in to access the candidate queue.', 403);
    }
    if ($route === 'interviewSchedulingAndCoordination') {
        return interviewCoordination($method, $query, $input, $actor);
    }
    $queue = [];
    $rows = $interview
        ? procedureRows('sp_interviewMaster', [10, 0, 0, 0, 0, 0, 0, $actor])
        : procedureRows('sp_candidateMovement', [0, 0, 0, '["NW","CE_APPROVE","SS_APPROVE"]', 0, 0, 0, 0, $actor]);
    foreach ($rows as $row) {
        if (!$interview || $row['decisionCode'] !== 'INT_HOLD') {
            $queue[$row['stId']] ??= $row;
        }
    }
    $safe = array_flip(['stId', 'fullname', 'roleInterest', 'jobTitle', 'source', 'appliedDate', 'decisionCode',
        'decisionName', 'currentStage', 'intDate', 'intTime', 'stageStatus', 'statusCode', 'statusVal', 'hmFullname', 'hmUser']);
    if ($method === 'GET' && !isset($query['id'])) {
        return ['rows' => array_values(array_map(static fn (array $row): array => array_intersect_key($row, $safe)
            + ['canEdit' => true], $queue))];
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    if (!is_string($id) || !isset($queue[$id])) {
        throw new ApiError('This candidate is no longer in the queue.', 404);
    }
    $row = $queue[$id];
    // Both legacy queues scope candidates to the signed-in recruiter.
    $candidate = array_intersect_key($row, $safe);
    $operation = $input['operation'] ?? '';
    if (!$interview && $row['decisionCode'] === 'SS_APPROVE'
        && (($query['panel'] ?? '') === 'interview' || $operation === 'schedule')) {
        return candidateInterviewSchedule($method, $input, $candidate, $id, $actor);
    }
    if (!$interview && in_array($operation, ['screening-save', 'screening-discard'], true)) {
        return saveApplicationScreening($id, $actor, $operation, $input);
    }
    $profile = [];
    if (!$interview && $row['decisionCode'] === 'NW') {
        $profile = procedureRows('sp_candidateProfileInfo', [0, $id, ...array_fill(0, 14, 0)])[0] ?? [];
        if ($operation === 'profile') {
            $values = [];
            foreach (['email', 'phone', 'currentLocation', 'address', 'dob', 'gender', 'profileLink', 'remarks'] as $key) {
                $value = $input[$key] ?? '';
                if (!is_string($value) || strlen($value) > 4000) {
                    throw new ApiError('Review the candidate profile fields.', 422);
                }
                $values[] = $value;
            }
            if ($values[0] !== '' && !filter_var($values[0], FILTER_VALIDATE_EMAIL)) {
                throw new ApiError('Enter a valid candidate email address.', 422);
            }
            $collections = applicationProfileCollections($input, $profile);
            procedureRows('sp_candidateProfileInfo', [1, 0, $id, ...$values, ...$collections,
                (int) (($input['complete'] ?? false) === true), $actor], true);
            return ['saved' => true];
        }
    }
    $available = $interview ? ['INT_REJECT', 'INT_HOLD', 'IA_APPROVE', 'IA_REJECT', 'IA_HOLD']
        : ($row['decisionCode'] === 'CE_APPROVE' ? ['SS_APPROVE', 'SS_REJECT', 'SS_HOLD']
            : ($row['decisionCode'] === 'NW' && (int) $row['statusCode'] === 1 ? ['CE_APPROVE', 'CE_REJECT', 'CE_HOLD'] : []));
    $decisions = $available === [] ? [] : procedureRows('sp_decisionMaster', [0, 0, 0, 0,
        json_encode($available, JSON_THROW_ON_ERROR), 0, 0, 0, 0]);
    $stageComplete = $interview && (string) ($row['stageStatus'] ?? '') === '0';
    $lastStage = $interview && (int) $row['intCount'] > 0 && $row['intCount'] == $row['lineId'];
    $canAdvance = $interview && (int) $row['hasResponse'] === 1 && !($stageComplete && $lastStage);
    $ratings = !$interview && $row['decisionCode'] === 'CE_APPROVE'
        ? procedureRows('sp_candidateRatingsMaster', [0, 0, $id, 0, 0, 0, $actor]) : [];
    if ($method === 'GET') {
        $feedback = $interview ? interviewAssessmentResults((string) $row['id']) : [];
        $overview = $interview ? [] : (procedureRows('sp_candidateOverView', [0, 0, $id, 0, 0, 0, $actor])[0] ?? []);
        $contact = $interview ? [] : procedureRows('sp_commLogsMaster', [0, 0, $id, 0, 0, 0, 0]);
        return ['candidate' => $candidate, 'canAdvance' => $canAdvance,
            'interviewOutcome' => $interview ? [
                'complete' => $stageComplete,
                'lastStage' => $lastStage,
                'interviewerCount' => (int) $row['intCount'],
            ] : null,
            'overview' => $interview ? null : ['heat' => $overview['heat'] ?? null, 'remarks' => $overview['remarks'] ?? null,
                'contact' => in_array(1, array_map('intval', array_column($contact, 'status')), true)],
            'notes' => !$interview && $row['decisionCode'] === 'NW' ? array_map(static fn (array $note): array =>
                array_intersect_key($note, array_flip(['num', 'decisionCode', 'remarks', 'sentBy', 'system_date'])),
                procedureRows('sp_candidateNotes', [0, $id])) : [],
            'profileCollections' => !$interview && $row['decisionCode'] === 'NW' ? array_map(
                static function (string $key) use ($profile): array {
                    $items = json_decode($profile[$key] ?? '[]', true);
                    return is_array($items) ? array_values(array_filter($items, $key === 'skills' ? 'is_string' : 'is_array')) : [];
                }, ['workExp', 'licensAndCert', 'skills']) : [],
            'decisions' => array_map(static fn (array $option): array => ['code' => $option['code'], 'name' => $option['name'],
                'rationales' => json_decode($option['jsonRational'] ?? '[]', true) ?: []], $decisions),
            'profile' => !$interview && $row['decisionCode'] === 'NW' ? (object) array_intersect_key($profile,
                array_flip(['email', 'phone', 'currentLocation', 'address', 'dob', 'gender', 'profileLink', 'remarks', 'status'])) : null,
            'ratings' => array_map(static fn (array $item): array => array_intersect_key($item, ['code' => true, 'name' => true, 'rate' => true]), $ratings),
            'feedback' => array_map(static fn (array $entry): array => array_intersect_key($entry,
                array_flip(['type', 'code', 'name', 'val', 'interviewer', 'system_date'])), $feedback)]
            + ($interview ? [] : applicationScreeningState($id));
    }
    if ($operation === 'advance' && $canAdvance) {
        procedureRows('sp_interviewerResultMaster', [5, $id, 0, 0, 1, $actor], true);
        return ['saved' => true];
    }
    if ($operation === 'rating') {
        $code = $input['code'] ?? null;
        $rating = $input['rating'] ?? null;
        if (!in_array($code, array_map('strval', array_column($ratings, 'code')), true) || !is_int($rating) || $rating < 0 || $rating > 5) {
            throw new ApiError('Select a valid screening rating.', 422);
        }
        procedureRows('sp_candidateRatingsMaster', [1, 0, $id, $code, $rating, 1, $actor], true);
        return ['saved' => true];
    }
    $code = $input['decision'] ?? '';
    $rationale = $input['rationale'] ?? '';
    $remarks = $input['remarks'] ?? '';
    if ($operation !== 'decision' || !is_string($remarks) || strlen($remarks) > 4000) {
        throw new ApiError('Review the candidate decision.', 422);
    }
    foreach ($decisions as $item) {
        if ($item['code'] === $code) {
            $options = json_decode($item['jsonRational'] ?? '[]', true) ?: [];
            if ($options !== [] && !in_array($rationale, array_map('strval', array_column($options, 'id')), true)) {
                throw new ApiError('Select a rationale for this decision.', 422);
            }
            procedureRows('sp_candidateMovement', [1, 0, $id, $code, $options === [] ? 0 : $rationale, 0, $remarks, 0, $actor], true);
            return ['saved' => true];
        }
    }
    throw new ApiError('This decision is unavailable at the current stage.', 422);
}

function interviewAssessmentResults(string $interviewId): array
{
    $feedback = procedureRows('sp_interviewerResultMaster', [10, 0, $interviewId, 0, 0, 0]);
    $criteria = array_column(array_filter($feedback, static fn (array $row): bool => $row['type'] === 'score'), 'name', 'code');
    $audit = array_values(array_filter($feedback, static fn (array $row): bool => $row['type'] !== 'score'));
    $submissions = selectRows("SELECT result.createdBy, result.system_date, result.jsonResult,
        (SELECT CONCAT_WS(' ', firstName, middleName, lastName) FROM identity
         WHERE identityId = result.createdBy ORDER BY code LIMIT 1) AS interviewer
        FROM interviewerResultMaster result WHERE result.imId = ? ORDER BY result.id DESC", [$interviewId]);
    $scores = [];
    foreach ($submissions as $submission) {
        $assessment = json_decode((string) $submission['jsonResult'], true);
        $scorecard = $assessment[0]['scoreCard'] ?? [];
        foreach (is_array($scorecard) ? $scorecard : [] as $criterion) {
            $code = $criterion['code'] ?? null;
            $value = $criterion['score'] ?? null;
            if ((!is_string($code) && !is_int($code)) || (string) $code === '' || !is_numeric($value)) {
                continue;
            }
            $key = json_encode([(string) $submission['createdBy'], (string) $code], JSON_THROW_ON_ERROR);
            $scores[$key] ??= ['type' => 'score', 'code' => (string) $code,
                'name' => ($criteria[$code] ?? '') ?: (string) $code, 'val' => $value,
                'interviewer' => $submission['interviewer'], 'system_date' => $submission['system_date']];
        }
    }
    $scores = array_values($scores);
    usort($scores, static fn (array $left, array $right): int => strcmp($left['code'], $right['code']));
    return [...$audit, ...$scores];
}

function screeningResponses(string $html): array
{
    if ($html === '' || !class_exists(DOMDocument::class)) {
        return [];
    }
    $document = new DOMDocument();
    $document->loadHTML('<meta charset="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    $xpath = new DOMXPath($document);
    $text = static function (DOMNode $node) use ($xpath): string {
        $lines = [];
        foreach ($xpath->query('.//text() | .//br', $node) as $child) {
            $lines[] = $child->nodeName === 'br' ? "\n" : $child->nodeValue;
        }
        return trim(implode('', $lines));
    };
    $body = $document->getElementsByTagName('body')->item(0);
    if (!$body) {
        return [];
    }
    $records = array_values(array_filter(iterator_to_array($body->childNodes), static fn (DOMNode $node): bool => $node instanceof DOMElement));
    $responses = [];
    for ($i = 0; $i + 2 < count($records); $i += 3) {
        [$group, $question, $answer] = array_slice($records, $i, 3);
        if ($group->tagName !== 'p' || !$group->getElementsByTagName('strong')->length
            || $question->tagName !== 'p' || $answer->tagName !== 'p') {
            $responses = [];
            break;
        }
        $responses[] = ['group' => $text($group), 'question' => $text($question), 'answer' => $text($answer)];
    }
    if ($responses !== [] && count($responses) * 3 === count($records)) {
        return $responses;
    }
    $responses = [];
    foreach ($xpath->query('./div[hr and b]', $body) as $heading) {
        $questions = $xpath->query('following-sibling::*[1]/div[p]', $heading);
        foreach ($questions as $block) {
            $question = $xpath->query('./p', $block)->item(0);
            $answerNodes = $xpath->query('./p/following-sibling::*[not(self::script or self::select or self::input)]', $block);
            $parts = [];
            foreach ($answerNodes as $node) {
                $selected = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " dropdown-selected ")]', $node)->item(0);
                $value = $text($selected ?? $node);
                if ($value !== '' && !in_array($value, ['-- Select --', 'Answer here', 'Answer here (Number only)'], true)) {
                    $parts[] = $value;
                }
            }
            $responses[] = ['group' => $text($xpath->query('./b', $heading)->item(0)), 'question' => $text($question),
                'answer' => implode("\n", $parts)];
        }
    }
    return $responses;
}

function applicationQuestions(string $id): array
{
    $questions = [];
    // Each position source uses its own level codes. Departments, cost centers, and employment codes are shared.
    $groups = selectRows("
        SELECT DISTINCT questions.id, questions.name, questions.description, questions.qAndAns, questions.modeCode
        FROM sourcingTrackerMaster AS candidate
        JOIN jobRequestMaster AS request ON request.id = candidate.jobReqId
        JOIN positionMaster AS position
          ON position.code = request.jobCode
         AND position.centerId = request.centerId
         AND position.empTypeCode = request.empTypeCode
        LEFT JOIN costCenterMaster AS center ON center.id = request.centerId
        JOIN screeningQAMaster AS questions ON questions.status = 1
        WHERE candidate.id = ?
          AND EXISTS (
              SELECT 1
              FROM screeningQA_Mapping AS mapping
              WHERE mapping.qAndACode = questions.code
                AND mapping.deptCode = position.familyCode
                AND mapping.status = 1
                AND (mapping.mapType IN ('center', 'emptype')
                     OR mapping.mapType = CASE WHEN position.createdBy = ? THEN 'pflevel' ELSE 'level' END)
              HAVING COUNT(*) > 0
                 AND (COUNT(CASE WHEN mapping.mapType = 'center' THEN 1 END) = 0
                      OR MAX(mapping.mapType = 'center' AND mapping.val = center.code) = 1)
                 AND (COUNT(CASE WHEN mapping.mapType IN ('level', 'pflevel') THEN 1 END) = 0
                      OR MAX(mapping.mapType IN ('level', 'pflevel') AND mapping.val = position.levelCode) = 1)
                 AND (COUNT(CASE WHEN mapping.mapType = 'emptype' THEN 1 END) = 0
                      OR MAX(mapping.mapType = 'emptype' AND mapping.val = request.empTypeCode) = 1)
          )
        ORDER BY questions.id", [$id, PAYFACTOR_POSITION_SOURCE]);
    foreach ($groups as $group) {
        foreach ((json_decode($group['qAndAns'] ?? '[]', true) ?: []) as $question) {
            $plain = static fn ($value): string => trim(html_entity_decode(strip_tags((string) $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $choices = array_map($plain, $question['ans'] ?? []);
            $mode = screeningQuestionMode((string) ($question['mode'] ?? ''),
                (string) ($group['modeCode'] ?? $group['mode'] ?? ''), $choices !== []);
            $questions[] = ['group' => $plain($group['name']), 'description' => $plain($group['description']),
                'question' => $plain($question['question']), 'choices' => $choices, 'mode' => $mode,
                'multiple' => $mode === 'MLPLC2', 'numeric' => $mode === 'FIDB' && (int) ($question['isNum'] ?? 0) === 1];
        }
    }
    return $questions;
}

function activeApplicationScreening(string $id): array
{
    return selectRows('SELECT htmlContent FROM candidateQandA WHERE stmId = ? AND status = 1 ORDER BY id', [$id]);
}

function applicationScreeningState(string $id): array
{
    $saved = activeApplicationScreening($id);
    $documents = array_column($saved, 'htmlContent');
    $answers = array_map(static fn (string $html): string => trim(html_entity_decode(strip_tags(
        preg_replace('~<br\s*/?>|</(?:p|div|li|tr)>~i', "\n", $html)))), $documents);
    return ['screeningSaved' => $saved !== [], 'answers' => implode("\n", $answers),
        'screeningResponses' => array_merge([], ...array_map('screeningResponses', $documents)),
        'questions' => $saved === [] ? applicationQuestions($id) : []];
}

function saveApplicationScreening(string $id, string $actor, string $operation, array $input): array
{
    $db = db();
    $db->beginTransaction();
    try {
        if (selectRows('SELECT id FROM sourcingTrackerMaster WHERE id = ? FOR UPDATE', [$id]) === []) {
            throw new ApiError('This candidate is no longer available.', 404);
        }
        $saved = activeApplicationScreening($id);
        if ($operation === 'screening-discard') {
            $db->prepare('UPDATE candidateQandA SET status = 0 WHERE stmId = ? AND status = 1')->execute([$id]);
        } else {
            if ($saved !== []) {
                throw new ApiError('These screening answers are already saved. Reopen the candidate to review or discard them.', 409);
            }
            $html = applicationScreeningHtml($id, $input['screeningAnswers'] ?? null);
            $db->prepare('DELETE FROM candidateQandA WHERE stmId = ? AND status = 0')->execute([$id]);
            $db->prepare('INSERT INTO candidateQandA (stmId, htmlContent, status, createdBy) VALUES (?, ?, 1, ?)')
                ->execute([$id, $html, $actor]);
        }
        $state = applicationScreeningState($id);
        $db->commit();
        return ['saved' => true, 'screening' => $state];
    } finally {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
    }
}

function applicationScreeningHtml(string $id, mixed $answers): string
{
    $questions = applicationQuestions($id);
    if ($questions === [] || !is_array($answers) || !array_is_list($answers)
        || count($answers) !== count($questions)) {
        throw new ApiError('The screening questions have changed. Reload the candidate and try again.', 422);
    }
    $html = '';
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    foreach ($questions as $index => $question) {
        $answer = $answers[$index];
        if ($question['choices'] !== []) {
            if (!is_array($answer) || !array_is_list($answer) || (!$question['multiple'] && count($answer) > 1)
                || array_filter($answer, static fn ($choice): bool => !in_array($choice, $question['choices'], true))) {
                throw new ApiError('Select a valid screening answer.', 422);
            }
            $answer = implode(', ', $answer);
        }
        if (!is_string($answer) || strlen($answer) > 4000
            || ($question['numeric'] && $answer !== '' && !ctype_digit($answer))) {
            throw new ApiError('Review the screening answers.', 422);
        }
        $html .= '<p><strong>' . $escape($question['group']) . '</strong></p><p>' . $escape($question['question'])
            . '</p><p>' . nl2br($escape($answer)) . '</p>';
    }
    return $html;
}

function applicationProfileCollections(array $input, array $profile): array
{
    $fields = [['company', 'position', 'responsibilities', 'from', 'to'], ['title', 'org', 'dateEarned', 'dateExpiry'], []];
    return array_map(static function (string $key, array $columns) use ($input, $profile): string {
        if (!array_key_exists($key, $input)) {
            return $profile[$key] ?? '[]';
        }
        $items = $input[$key];
        if (!is_array($items) || !array_is_list($items) || count($items) > 100) {
            throw new ApiError('Review the candidate profile entries.', 422);
        }
        foreach ($items as $index => $item) {
            $values = $columns === [] ? [$item] : (is_array($item) ? array_intersect_key($item, array_flip($columns)) : []);
            if ($values === [] || array_filter($values, static fn ($value): bool => !is_string($value) || strlen($value) > 4000)) {
                throw new ApiError('Review the candidate profile entries.', 422);
            }
            $items[$index] = $columns === [] ? trim($item) : ['no' => $index + 1] + $values;
        }
        return json_encode($items, JSON_THROW_ON_ERROR);
    }, ['workExp', 'licensAndCert', 'skills'], $fields);
}

function interviewCoordination(string $method, array $query, array $input, string $actor): array
{
    $safe = array_flip(['stId', 'fullname', 'roleInterest', 'jobTitle', 'intDate', 'intTime']);
    $upcoming = array_column(procedureRows('sp_interviewMaster', [2, 0, 0, 0, 0, 0, 0, $actor]), null, 'stId');
    $ready = array_diff_key(array_column(procedureRows('sp_candidateMovement',
        [0, 0, 0, '["SS_APPROVE"]', 0, 0, 0, 0, $actor]), null, 'stId'), $upcoming);
    if ($method === 'GET' && !isset($query['id'])) {
        $project = static fn (array $rows): array => array_values(array_map(
            static fn (array $row): array => array_intersect_key($row, $safe), $rows));
        return ['rows' => $project($upcoming), 'ready' => $project($ready)];
    }

    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    if (!is_string($id) || (!isset($upcoming[$id]) && !isset($ready[$id]))) {
        throw new ApiError('This candidate is no longer in the scheduling queue.', 404);
    }
    if (isset($ready[$id])) {
        return candidateInterviewSchedule($method, $input, array_intersect_key($ready[$id], $safe), $id, $actor);
    }

    $details = array_column(procedureRows('sp_interviewMaster', [3, 0, $id, 0, 0, 0, 0, $actor]), null, 'stId');
    if (!isset($details[$id])) {
        throw new ApiError('This interview is no longer available to reschedule.', 409);
    }
    return candidateInterviewSchedule($method, $input, array_intersect_key($details[$id], $safe), $id, $actor, true);
}

function candidateInterviewSchedule(string $method, array $input, array $candidate, string $id, string $actor, bool $reschedule = false): array
{
    $tracks = $reschedule ? [] : procedureRows('sp_interviewTrackMaster', [0, 0, $id, 0, 0, 0, 0, 0, 0, 0, 0, 0, $actor]);
    $times = procedureRows('sp_time_picker', [0]);
    if ($method === 'GET') {
        return ['candidate' => $candidate, 'reschedule' => $reschedule,
            'tracks' => array_map(static fn (array $row): array => array_intersect_key($row,
                array_flip(['code', 'trackName', 'stageName', 'type', 'intrvr_fullname', 'duration'])), $tracks),
            'times' => array_map(static fn (array $row): array => array_intersect_key($row, ['val' => true, 'txt' => true]), $times)];
    }
    $track = $input['track'] ?? '';
    $time = $input['time'] ?? '';
    $date = $input['date'] ?? '';
    $day = is_string($date) && !str_contains($date, chr(0)) ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
    if (($input['operation'] ?? '') !== ($reschedule ? 'reschedule' : 'schedule')) {
        throw new ApiError('The scheduling status changed. Reopen the candidate to try again.', 409);
    }
    if ($day === false || $day->format('Y-m-d') !== $date || !in_array($time, array_map('strval', array_column($times, 'val')), true)) {
        throw new ApiError('Choose a valid interview date and time.', 422);
    }
    if (!$reschedule && !in_array($track, array_map('strval', array_column($tracks, 'code')), true)) {
        throw new ApiError('Choose a configured interview track.', 422);
    }
    $params = $reschedule ? [4, 0, $id, 0, $date, $time, 0, $actor] : [1, $id, $id, $track, $date, $time, 1, $actor];
    procedureRows('sp_interviewMaster', $params, true);
    $label = array_column($times, 'txt', 'val')[$time] ?? $time;
    $subject = $reschedule ? 'Your interview has been rescheduled' : 'Your interview has been scheduled';
    $message = "$subject for $date at $label. Contact the recruitment team if you need additional details or cannot attend.";
    return recruitmentMailResult(['saved' => true], static function () use ($input, $id, $date, $time, $label, $subject, $message): array {
        $saved = selectRows('SELECT intDate, intTime FROM interviewMaster WHERE stId = ? AND status = 1 ORDER BY id DESC LIMIT 1', [$id])[0] ?? [];
        if (substr((string) ($saved['intDate'] ?? ''), 0, 10) !== $date
            || substr((string) ($saved['intTime'] ?? ''), 0, 5) !== substr($time, 0, 5)) {
            throw new RuntimeException('Scheduled interview did not match the persisted date and time.');
        }
        return array_merge(recruitmentPendingInterviewMail($id, "An interview is scheduled for $date at $label."),
            recruitmentApplicantMail($input, $id, $subject, $message));
    });
}

function recruitmentPendingInterviewMail(string $id, string $message): array
{
    $interview = selectRows('SELECT id FROM interviewMaster WHERE stId = ? AND status = 1 ORDER BY id DESC LIMIT 1', [$id])[0] ?? null;
    if ($interview === null) {
        return [];
    }
    $rows = selectRows('SELECT identityId, lineId FROM vw_rbp_interviewMaster
        WHERE id = ? AND COALESCE(hasResult, 0) = 0 ORDER BY lineId', [$interview['id']]);
    $first = $rows[0]['lineId'] ?? null;
    $assigned = array_filter($rows, static fn (array $row): bool => $row['lineId'] === $first);
    return recruitmentStaffMail(array_column($assigned, 'identityId'), 'Interview awaiting your response',
        "$message Open My Interviews in Payfactor to review application $id.");
}

function candidateAssessment(string $method, array $query, array $input, array $user): array
{
    $actor = $user['id'];
    if (in_array(trim($actor), ['', '0'], true)) {
        throw new ApiError('Sign in to access My Interviews.', 403);
    }
    $queue = [];
    $safe = array_flip(['stId', 'fullname', 'jobTitle', 'currentStage', 'intDate', 'intTime']);
    foreach (procedureRows('sp_interviewMaster', [0, 0, 0, 0, 0, 0, 0, $actor]) as $row) {
        if ($row['lineId'] == $row['currentLine'] && $row['decisionCode'] !== 'INT_HOLD') {
            $queue[$row['stId']] ??= $row;
        }
    }
    if ($method === 'GET' && !isset($query['id'])) {
        return ['rows' => array_values(array_map(static fn (array $row): array => array_intersect_key($row, $safe) + ['canEdit' => true], $queue))];
    }
    $id = ($method === 'GET' ? $query : $input)['id'] ?? null;
    if (!is_string($id) || !isset($queue[$id])) {
        throw new ApiError('This assessment is no longer assigned to you.', 404);
    }
    $row = $queue[$id];
    // Mode 0 scopes access to the assigned interviewer, including those from other departments.
    $detail = [];
    foreach (procedureRows('sp_interviewMaster', [0, 0, $id, 0, 0, 0, 0, $actor]) as $entry) {
        if ($entry['id'] == $row['id'] && $entry['lineId'] == $row['lineId']) {
            $detail = $entry;
            break;
        }
    }
    if ($detail === []) {
        throw new ApiError('The assessment details are unavailable.', 409);
    }
    $scorecard = json_decode($detail['scArray'] ?? '[]', true) ?: [];
    if ($method === 'GET') {
        $profile = procedureRows('sp_candidateProfileInfo', [0, $id, ...array_fill(0, 14, 0)])[0] ?? [];
        return ['candidate' => array_intersect_key($row, $safe), 'scorecard' => array_map(static fn (array $item): array =>
            array_intersect_key($item, ['code' => true, 'name' => true]), $scorecard),
            'hasResult' => (bool) ($detail['hasResult'] ?? false),
            'profile' => (object) array_intersect_key($profile, array_flip(['email', 'phone', 'currentLocation',
                'address', 'dob', 'gender', 'profileLink', 'remarks'])),
            'profileCollections' => array_map(static function (string $key) use ($profile): array {
                $items = json_decode($profile[$key] ?? '[]', true);
                return is_array($items) ? array_values(array_filter($items, $key === 'skills' ? 'is_string' : 'is_array')) : [];
            }, ['workExp', 'licensAndCert', 'skills']),
            'previousResponses' => previousInterviewResponses($id, (string) $detail['id'])];
    }
    $scores = $input['scores'] ?? null;
    $recommend = $input['recommend'] ?? null;
    $note = $input['note'] ?? '';
    $strength = $input['strength'] ?? '';
    $improve = $input['improve'] ?? '';
    if (($input['operation'] ?? '') !== 'assessment' || !is_array($scores) || $scores === []
        || array_diff(array_keys($scores), array_column($scorecard, 'code'))
        || array_filter($scores, static fn ($value): bool => !is_int($value) || $value < 1 || $value > 5)
        || !in_array($recommend, [0, 1], true)
        || array_filter([$note, $strength, $improve], static fn ($value): bool => !is_string($value) || strlen($value) > 4000)) {
        throw new ApiError('Review the interview scores, feedback and recommendation.', 422);
    }
    $scoreRows = [];
    foreach ($scores as $code => $score) {
        $scoreRows[] = ['code' => (string) $code, 'score' => $score];
    }
    $result = [['note' => $note, 'feedback' => ['strength' => $strength, 'forImprove' => $improve],
        'scoreCard' => $scoreRows, 'foreHire' => $recommend]];
    procedureRows('sp_interviewerResultMaster', [1, $id, $detail['id'], json_encode($result, JSON_THROW_ON_ERROR), 1, $actor], true);
    return ['saved' => true];
}

function previousInterviewResponses(string $candidate, string $interview): array
{
    $rows = selectRows("SELECT result.id, result.system_date, result.jsonResult,
        COALESCE((SELECT CONCAT_WS(' ', firstName, NULLIF(middleName, ''), lastName) FROM identity
         WHERE identityId = result.createdBy ORDER BY code LIMIT 1), result.createdBy) AS interviewer
        FROM interviewerResultMaster result JOIN interviewMaster interview ON interview.id = result.imId
        WHERE interview.stId = ? AND (result.imId < ? OR (result.imId = ? AND result.status = 1))
        ORDER BY result.id DESC", [$candidate, $interview, $interview]);
    $criteria = array_column(selectRows('SELECT code, MIN(name) AS name FROM scoreCardMaster GROUP BY code'), 'name', 'code');
    $responses = [];
    foreach ($rows as $row) {
        $saved = json_decode((string) $row['jsonResult'], true)[0] ?? null;
        if (!is_array($saved)) {
            continue;
        }
        $scores = [];
        $scorecard = $saved['scoreCard'] ?? [];
        foreach (is_array($scorecard) ? $scorecard : [] as $score) {
            $code = $score['code'] ?? null;
            if ((is_string($code) || is_int($code)) && (string) $code !== '' && is_numeric($score['score'] ?? null)) {
                $scores[$code] = ['code' => (string) $code, 'criterion' => ($criteria[$code] ?? '') ?: (string) $code,
                    'score' => (int) $score['score']];
            }
        }
        $responses[] = ['id' => (string) $row['id'], 'date' => $row['system_date'], 'interviewer' => $row['interviewer'],
            'note' => (string) ($saved['note'] ?? ''), 'strength' => (string) ($saved['feedback']['strength'] ?? ''),
            'improve' => (string) ($saved['feedback']['forImprove'] ?? ''), 'scores' => array_values($scores),
            'recommendation' => match ((string) ($saved['foreHire'] ?? '')) { '1' => 'Yes', '0' => 'No', default => '' }];
    }
    return $responses;
}
