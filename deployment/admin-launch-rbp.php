<?php

declare(strict_types=1);

// Install at /api/rbp-launch/index.php on the Payfactor Admin server.
require __DIR__ . '/../addon-management/session.php';

header('Cache-Control: no-store');
addon_session_start();
$identity = $_SESSION['addon_identity'] ?? [];
session_write_close();

$username = $identity['username'] ?? null;
$database = $identity['database'] ?? null;
if (!is_string($username) || $username === '' || !is_string($database) || ($identity['expires'] ?? 0) <= time()) {
    http_response_code(401);
    exit('Sign in to Payfactor Admin and open Recruitment again.');
}

$secret = getenv('RBP_KIOSK_SECRET');
if (!is_string($secret) || strlen($secret) < 32) {
    http_response_code(503);
    exit('The Payfactor Admin handoff is unavailable.');
}

$expires = time() + 60;
$claims = json_encode(['identity' => $username, 'database' => $database, 'exp' => $expires], JSON_THROW_ON_ERROR);
$encoded = rtrim(strtr(base64_encode($claims), '+/', '-_'), '=');
$signature = hash_hmac('sha256', 'payfactor-rbp:' . $encoded, $secret);
$cookie = [
    'expires' => $expires,
    'path' => '/rbp/',
    'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Lax',
];
setcookie('rbp_kiosk_handoff', $encoded . '.' . $signature, $cookie);
header('Location: /rbp/', true, 303);
