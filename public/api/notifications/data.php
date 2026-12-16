<?php

declare(strict_types=1);

function workflowNotifications(array $user): array
{
    $routes = [];
    foreach ($user['menu'] as $group) {
        foreach ($group['items'] as $item) {
            $routes[$item['route']] = $group['label'];
        }
    }
    $items = [];
    $outcomes = [];
    $partial = false;
    if (isset($routes['jobRequisition'])) {
        try {
            $requisitions = requisitionNotifications($user);
            $items[] = ['route' => 'jobRequisition?tab=approval', 'label' => 'Requisitions for approval',
                'group' => $routes['jobRequisition'], 'icon' => 'bi-clipboard-check', 'count' => $requisitions['pendingApprovals']];
            $outcomes = $requisitions['recentOutcomes'];
        } catch (Throwable $error) {
            error_log('RBP notification count unavailable for jobRequisition: ' . $error->getCode());
            $partial = true;
        }
    }
    $categories = [
        'candidateEngagement' => ['Candidate engagement', 'bi-people'],
        'applicantList' => ['Applications', 'bi-person-vcard'],
        'forPosting' => ['Pending job postings', 'bi-hourglass-split'],
        'draftPosting' => ['Draft job postings', 'bi-file-earmark'],
        'jobRequisitionDashboard' => ['Available posted positions', 'bi-briefcase'],
        'postedPosting' => ['Posted jobs', 'bi-megaphone'],
        'sourcingTracker' => ['Sourcing Tracker', 'bi-graph-up-arrow'],
        'myInterviews' => ['Interview tasks', 'bi-calendar-check'],
        'interviewSchedulingAndCoordination' => ['Upcoming interviews', 'bi-calendar-event'],
        'interviewOutcomeAndStageTransition' => ['Interview outcomes', 'bi-clipboard-data'],
        'finalselectionofferofferPackageBulider' => ['Offers to prepare', 'bi-file-earmark-plus'],
        'finalselectionofferaApproval' => ['Offers for approval', 'bi-person-check'],
        'finalselectionofferLogAndOutcome' => ['Offers awaiting a response', 'bi-chat-square-text'],
        'finalselectionofferhandOver' => ['Pre-onboarding', 'bi-person-workspace'],
        'handoverDashaboard' => ['Onboarding', 'bi-list-check'],
        'handoverstartDateAndOrientation' => ['Pending orientation', 'bi-calendar-event'],
        'handoverEmployeeProfileSync' => ['Employee profile sync', 'bi-arrow-repeat'],
    ];
    $postingStatuses = ['forPosting' => 1, 'draftPosting' => 2, 'postedPosting' => 3];
    $activePostings = null;
    foreach ($categories as $route => [$label, $icon]) {
        if (!isset($routes[$route])) {
            continue;
        }
        try {
            if (isset($postingStatuses[$route])) {
                if ($activePostings === null) {
                    $postings = procedureRows('sp_jobRequestMaster', [11, ...array_fill(0, 14, 0), $user['id']]);
                    $capacity = requisitionHiringCounts(array_values(array_unique(array_column($postings, 'system_date'))));
                    $activePostings = array_filter($postings, static fn (array $row): bool =>
                        !requisitionIsFilled($capacity[$row['system_date'] ?? ''] ?? null));
                }
                $rows = array_filter($activePostings, static fn (array $row): bool =>
                    (int) $row['statusCode'] === $postingStatuses[$route]);
            } else {
                $rows = workspace($route, $user, [])['tabs'][0]['rows'] ?? [];
            }
            if ($route === 'handoverstartDateAndOrientation') {
                $rows = array_filter($rows, static fn (array $row): bool => (int) ($row['isStarted'] ?? 0) === 0);
            }
            $items[] = ['route' => $route, 'label' => $label, 'group' => $routes[$route], 'icon' => $icon, 'count' => count($rows)];
        } catch (Throwable $error) {
            error_log('RBP notification count unavailable for ' . $route . ': ' . $error->getCode());
            $partial = true;
        }
    }
    return ['items' => $items, 'recentOutcomes' => $outcomes, 'partial' => $partial];
}
