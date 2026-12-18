<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server'
    || ($_SERVER['SERVER_NAME'] ?? '') !== '127.0.0.1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:8090') {
    http_response_code(404);
    exit;
}
$method = $_SERVER['REQUEST_METHOD'] ?? '';
if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    http_response_code(405);
    exit;
}
if ($method === 'POST' && ($_SERVER['HTTP_ORIGIN'] ?? '') !== 'http://127.0.0.1:8090') {
    http_response_code(403);
    exit;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header("Content-Security-Policy: frame-ancestors 'none'");

require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/employee-admin/credentials.php';

try {
    $rows = selectRows('SELECT `password` FROM companySetting LIMIT 2');
    if (count($rows) !== 1) {
        throw new ApiError('The decryptor needs exactly one companySetting record.', 503);
    }
    $password = decodeRbpSmtpPassword((string) $rows[0]['password'], RBP_COMPANY_SMTP_IV_SECRET);
    if ($password === false || $password === '') {
        throw new ApiError('The saved SMTP password could not be decrypted.', 503);
    }
} catch (ApiError $error) {
    http_response_code($error->getCode());
    echo htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8');
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Payfactor SMTP password</title>
</head>
<body>
    <h1>Payfactor SMTP password</h1>
    <p>The saved company SMTP password decrypted successfully.</p>
    <?php if ($method === 'POST'): ?>
        <pre><?= htmlspecialchars($password, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></pre>
        <p><a href="./decryptor.php">Hide password</a></p>
    <?php else: ?>
        <form method="post">
            <button type="submit">Reveal password</button>
        </form>
    <?php endif; ?>
</body>
</html>
