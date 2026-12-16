<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'position-validation';
    require dirname(__DIR__) . '/index.php';
    return;
}

require __DIR__ . '/data.php';
requireRoute($user, 'jobRequisition');
session_write_close();

if (!array_key_exists('code', $_GET)) {
    respond(['positions' => requisitionPositions($session['mode'])]);
}
$code = $_GET['code'];
if (!is_string($code) || trim($code) === '' || strlen($code) > 30) {
    throw new ApiError('Select a valid position code.', 422);
}
validateRequisitionPosition($session['mode'], trim($code));
respond(['configured' => true]);
