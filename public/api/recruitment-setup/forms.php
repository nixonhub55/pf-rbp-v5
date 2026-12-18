<?php

declare(strict_types=1);

function recruitmentSetupForms(string $route, string $mode): array
{
    $field = static fn (string $key, string $label, string $kind = 'text', ?string $source = null, array $children = []): array =>
        compact('key', 'label', 'kind', 'source', 'children');
    $code = $field('code', 'Code');
    $name = $field('name', 'Name');
    $description = $field('description', 'Description', 'textarea');
    $department = $field('department', 'Department', 'department', 'deptCode');
    $status = $field('status', 'Status', 'status');
    $centers = $field('centers', 'Cost centers', 'centers', 'centerCodes');
    $levels = $field('levels', 'Levels', 'levels', 'levelCodes');
    $workModes = $field('workModes', 'Work modes', 'workModes');
    $employment = $field('employment', 'Employment types', 'employment', 'empTypes');
    $group = static fn (string $title, string $procedure, int $count, array $fields, array $arguments,
        array $options = []): array => compact('title', 'procedure', 'count', 'fields', 'arguments') + $options;
    return match ($route) {
        'setupApprovalRouting', 'setupApprovalRouting2' => [
            'rules' => $group('Approval rules', $route === 'setupApprovalRouting' ? 'sp_approvalMatrix' : 'sp_approvalMatrixOffer', 10,
                [$code, $field('rule', 'Rule'), $department, $field('center', 'Cost center', 'center', 'centerCode'),
                    $field('mode', 'Routing mode', 'approvalMode', 'modeCode'),
                    $field('approvers', 'Approvers', 'items', 'approvers', [$field('orderNum', 'Order', 'number'),
                        $field('approveCode', 'Approver', 'approver')]), $status],
                ['code', 'rule', 'department', 'center', 'mode', 'approvers', 'status']),
        ],
        'setupScreeningQuestionsSetMapping' => [
            'questions' => $group('Question sets', 'sp_screeningQAMaster', 9,
                [$code, $name, $description, $field('mode', 'Question type for new questions', 'screenMode', 'modeCode'),
                    $field('questions', 'Questions', 'items', 'qAndAns', [
                        $field('question', 'Question'), $field('mode', 'Answer mode', 'screenAnswer'), $field('ans', 'Choices', 'lines'),
                        $field('isReq', 'Required', 'flag'), $field('isNum', 'Numeric', 'flag')])],
                ['code', 'mode', 'name', 'description', 'questions', 1]),
            'questionMapping' => $group('Mappings', 'sp_screeningQAMapping', 9,
                [$department, $centers, $levels, $employment], [], ['mapping' => 'screening']),
        ],
        'setupOnboardingChecklist' => [
            // The legacy checklist view reads work mode codes from empTypes and employment codes from workModes.
            'checklists' => $group('Checklist', 'sp_onboardingChecklistMaster', 13,
                [$code, $department, $name, $centers, $levels,
                    $field('workModes', 'Work modes', 'workModes', 'empTypes'),
                    $field('employment', 'Employment types', 'employment', 'workModes'), $description,
                    $field('groups', 'Task groups', 'items', 'jsonContents', [
                        $field('code', 'Task group', 'taskGroup'), $field('items', 'Tasks', 'taskItems')])],
                ['code', 'department', 'name', 'centers', 'levels', 'workModes', 'employment', 'description', 'groups', 1], ['readActor' => true]),
            'tasks' => $group('Task library', 'sp_onboardingTaskLibraryDept', 9,
                [$field('task', 'Task category', 'taskCategory'), $code, $field('name', 'Name', 'text', 'taskName'), $description,
                    $field('items', 'Tasks', 'items', 'jsonContent', [$field('_name', 'Task name'), $field('_isReq', 'Required', 'flag'),
                        $field('_isPrio', 'Priority', 'flag'), $field('_DueDays', 'Due in days', 'number'), $field('_Owner', 'Owner', 'owner')])],
                ['task', 'code', 'name', 'description', 'items', 1], ['readActor' => true]),
        ],
        'documentsList' => [
            'documents' => $group('Templates', 'sp_documentsMaster', 9,
                [$name, $department, $field('positions', 'Positions', 'positions'), $field('html', 'Document content', 'html', 'htmlContent')],
                [], ['document' => $mode, 'readActor' => true]),
        ],
        'interviewTracksTemplates' => [
            'tracks' => $group('Interview templates', 'sp_interviewTrackMaster', 13,
                [$code, $name, $description, $department, $field('centers', 'Cost centers', 'centers', 'jsonCenters'),
                    $field('workModes', 'Work mode / employment type', 'workModes', 'jsonWorkMode'), $field('levels', 'Levels', 'levels', 'jsonLevels'),
                    $field('stages', 'Interview stages', 'stages', 'jsonStages')],
                [0, 'code', 'name', 'description', 'department', 'centers', 'workModes', 'levels', 'stages', 1], ['readMode' => 10]),
        ],
        'assessmentToolsAndForms' => [
            'forms' => $group('Assessment tools & forms', 'sp_interviewAssissments', 8,
                [$code, $name, $field('questions', 'Questions', 'items', 'jsonAssissments', [
                    $field('type', 'Answer type', 'questionType'), $field('question', 'Question'), $field('choices', 'Choices', 'lines')]),
                    $field('description', 'Description', 'textarea', 'descriptions')],
                ['code', 'name', 'questions', 'description', 1]),
        ],
        'interviewStages' => [
            'stages' => $group('Interview stages', 'sp_interviewStages', 12,
                [$code, $department, $name, $field('type', 'Interview type', 'interviewType'), $field('duration', 'Duration (minutes)', 'number'),
                    $field('mode', 'Interview mode', 'interviewMode'), $field('role', 'Interviewer role', 'interviewRole', 'jsonRoles'),
                    $field('scorecards', 'Scorecards', 'scorecards', 'jsonScoreCard'), $status],
                ['code', 'department', 'name', 'type', 'duration', 'mode', 'role', 'scorecards', 'status'],
                ['detailMode' => -1, 'readActor' => true]),
            'scorecards' => $group('Scorecards', 'sp_scoreCardMaster', 7,
                [$code, $name, $field('description', 'Description', 'textarea', 'descriptions')],
                ['code', 'name', 'description', 1], ['readActor' => true]),
        ],
        'setupInterviewtracksAndtemplates' => [
            'scopeTracks' => $group('Tracks', 'sp_interviewTrackTempMaster', 7, [$code, $name, $description, $status],
                ['code', 'name', 'description', 'status']),
            'scopeMapping' => $group('Scooping management', 'sp_interviewTrackTempMasterDep', 5,
                [$department, $centers, $levels], [], ['mapping' => 'track']),
        ],
        default => throw new ApiError('Setup page not found.', 404),
    };
}
