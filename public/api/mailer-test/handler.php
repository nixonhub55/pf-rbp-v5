<?php

declare(strict_types=1);


if (!defined('RBP_API_DISPATCH')) {
    http_response_code(404);
    exit;
}

if (!$localMailerTest) {
    requireRoute($user, 'mailerTester');
}
$manualTest = $localMailerTest ? $manualMailerTest : null;
$recipient = $input['recipient'] ?? $manualTest['recipient'] ?? '';
if ($method === 'POST' && (!is_string($recipient) || strlen($recipient) > 254 || !filter_var($recipient, FILTER_VALIDATE_EMAIL))) {
    throw new ApiError('Enter a valid recipient email address.', 422);
}
require __DIR__ . '/../employee-admin/credentials.php';
$config = companySmtpSettings();
$auth = $config['smtpAuth'];

if ($method === 'GET') {
    $settings = ['protocol' => $config['protocol'], 'host' => $config['smtpHost'], 'port' => $config['smtpPort'],
        'sender' => $config['kioskEmail'], 'senderName' => $config['defaultSenderName'],
        'authentication' => $auth, 'encryption' => $config['authType']
        ];
    if ($localMailerTest) {
        $settings += ['database' => (string) db()->query('SELECT DATABASE()')->fetchColumn(),
            'recipient' => $manualMailerTest['recipient'], 'message' => $manualMailerTest['message'],
            'instructions' => 'Send a POST with a recipient email or an empty JSON object to use the default.'];
    }
    respond($settings);
}
session_write_close();
sendCompanySmtp($config, $recipient, 'Payfactor RBP SMTP test',
    $manualTest['message'] ?? 'Payfactor RBP sent this test using the company SMTP settings.',
    $localMailerTest
        ? 'The mail server did not accept the test email. SMTP authentication for this attempt is ' . ($auth ? 'enabled.' : 'disabled.')
        : 'The mail server did not accept the test email. Check the company SMTP settings and server logs.');
respond(['sent' => true]);
