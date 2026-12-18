<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'position-mapping-upload';
    require dirname(__DIR__) . '/index.php';
    return;
}

if ($session['mode'] !== 'standalone') {
    throw new ApiError('Position mapping uploads are available in Standalone mode.', 403);
}
$mapping = $_GET['mapping'] ?? '';
$route = match ($mapping) {
    'tracks' => 'setupPositionAndLevels',
    'titles' => 'setupJobTitlesAndPositionMaster',
    default => throw new ApiError('Select a position mapping type.', 400),
};
requireRoute($user, $route);
if ((int) $user['role'] !== 999999) {
    throw new ApiError('Only System Admins can use position mapping uploads.', 403);
}
require __DIR__ . '/data.php';

if ($method === 'POST') {
    respond(importPositionMappings($mapping, $input['csv'] ?? null, $user));
}
session_write_close();
respond(['headers' => positionMappingHeaders($mapping), 'references' => positionMappingReferences($mapping)]);
