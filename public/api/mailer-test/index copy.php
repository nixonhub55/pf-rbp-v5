<?php

declare(strict_types=1);

if (!defined('RBP_API_DISPATCH')) {
    $apiEndpoint = 'mailer-test';
    require dirname(__DIR__) . '/index.php';
    return;
}

requireRoute($user, 'mailerTester');
$recipient = $input['recipient'] ?? '';
if ($method === 'POST' && (!is_string($recipient) || strlen($recipient) > 254 || !filter_var($recipient, FILTER_VALIDATE_EMAIL))) {
    throw new ApiError('Enter a valid recipient email address.', 422);
}
$settings = selectRows('SELECT protocol,smtpHost,smtpPort,kioskEmail,defaultSenderName,`password`,smtpAuth,authType
    FROM companySetting LIMIT 2');
if (count($settings) !== 1) {
    throw new ApiError('The mailer tester needs exactly one companySetting record.', 503);
}
$config = $settings[0];
$auth = filter_var($config['smtpAuth'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
if ($auth === null) {
    throw new ApiError('Check the SMTP authentication setting in companySetting.', 503);
}
if ($method === 'GET') {
    respond(['protocol' => $config['protocol'], 'host' => $config['smtpHost'], 'port' => $config['smtpPort'],
        'sender' => $config['kioskEmail'], 'senderName' => $config['defaultSenderName'],
        'authentication' => $auth, 'encryption' => $config['authType']]);
}
require __DIR__ . '/../employee-admin/credentials.php';
session_write_close();
sendRbpSmtp([
    'protocol' => $config['protocol'], 'smtp_host' => $config['smtpHost'], 'smtp_port' => $config['smtpPort'],
    'smtp_user' => $config['kioskEmail'], 'smtp_pass' => $config['password'], 'smtp_auth' => $auth,
    'authType' => $config['authType'], 'sender_name' => $config['defaultSenderName'], 'iv_secret' => 'p@yf@axWW34m2018',
], $recipient, 'Payfactor RBP SMTP test', 'Payfactor RBP sent this test using the company SMTP settings.',
    'The mail server did not accept the test email. Check the company SMTP settings and server logs.');
respond(['sent' => true]);
