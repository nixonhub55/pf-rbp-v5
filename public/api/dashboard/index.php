<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'dashboard';
    require dirname(__DIR__) . '/index.php';
    return;
}

require __DIR__ . '/../workspace/data.php';

$dashboard = static function (array $user): array {
    $routes = [];
    foreach ($user['menu'] as $group) {
        foreach ($group['items'] as $item) {
            $routes[$item['route']] = true;
        }
    }
    $activity = [];
    foreach ([
        'jobRequisition' => ['Requisitions for approval', 1, 'bi-clipboard-check'],
        'finalselectionofferaApproval' => ['Offers for approval', 0, 'bi-person-check'],
        'forPosting' => ['Jobs ready to post', 0, 'bi-hourglass-split'],
        'draftPosting' => ['Draft job postings', 0, 'bi-file-earmark'],
        'postedPosting' => ['Posted jobs', 0, 'bi-megaphone'],
        'finalselectionofferofferPackageBulider' => ['Offers to prepare', 0, 'bi-file-earmark-plus'],
        'finalselectionofferLogAndOutcome' => ['Offers awaiting a response', 0, 'bi-chat-square-text'],
    ] as $route => [$label, $tab, $icon]) {
        if (isset($routes[$route])) {
            $result = workspace($route, $user, []);
            $activity[] = ['route' => $route, 'label' => $label, 'icon' => $icon, 'count' => count($result['tabs'][$tab]['rows'])];
        }
    }
    $stages = null;
    if (isset($routes['candidateDashboard'])) {
        $stages = [];
        foreach (workspace('candidateDashboard', $user, [])['tabs'][0]['rows'] as $row) {
            $stage = trim((string) ($row['decName'] ?? '')) ?: 'Unassigned';
            $stages[$stage] = ($stages[$stage] ?? 0) + 1;
        }
        arsort($stages);
    }
    $onboarding = null;
    if (isset($routes['handoverstartDateAndOrientation'])) {
        $onboarding = ['Started' => 0, 'Not started' => 0];
        foreach (workspace('handoverstartDateAndOrientation', $user, [])['tabs'][0]['rows'] as $row) {
            $key = (string) ($row['isStarted'] ?? '') === '1' ? 'Started' : 'Not started';
            $onboarding[$key]++;
        }
    }
    return ['activity' => $activity, 'stages' => $stages === null ? null : (object) $stages, 'onboarding' => $onboarding];
};

session_write_close();
respond($dashboard($user));
