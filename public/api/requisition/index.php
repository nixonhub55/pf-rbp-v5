<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'requisition';
    require dirname(__DIR__) . '/index.php';
    return;
}

requireRoute($user, 'jobRequisition');
$mode = $session['mode'];
require dirname(__DIR__) . '/position-validation/data.php';
require dirname(__DIR__) . '/settings/payfactor-salary-bands.php';
require __DIR__ . '/state.php';
require __DIR__ . '/data.php';
session_write_close();

if ($method === 'POST') {
    if (($input['operation'] ?? '') === 'decision') {
        respond(recordRequisitionDecision($input, $user));
    }
    if (($input['operation'] ?? '') === 'cancel') {
        respond(cancelOwnedRequisition(requisitionValue($input, 'id'), $user['id']));
    }
    if (($input['operation'] ?? '') === 'reopen') {
        respond(reopenFilledRequisition(requisitionValue($input, 'id'), $user['id']));
    }
    respond(submitRecruitmentRequisition($input, $user, $mode));
}
try {
    respond(requisitionForm($_GET, $user, $mode));
} catch (PDOException $error) {
    $missingTable = ($error->errorInfo[0] ?? '') === '42S02';
    $detail = $error->errorInfo[2] ?? '';
    if ($mode === 'integrated' && $missingTable && str_contains($detail, 'vw_rbp_pf_position_mapping')) {
        throw new ApiError('Payfactor position mapping is missing for this database. Ask your administrator to configure position departments, cost centers, and levels.', 503);
    }
    if ($mode === 'integrated' && $missingTable && stripos($detail, 'rbpPayfactorPositionSalaryBand') !== false) {
        throw new ApiError('Payfactor salary band mapping is missing for this database. Ask your administrator to install the salary band mapping table.', 503);
    }
    throw $error;
}
