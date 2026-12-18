<?php

declare(strict_types=1);

$apiEndpoint = 'mailer-test';
$manualMailerTest = [
    'recipient' => 'nixonisomail@gmail.com',
    'message' => 'Hello Wrold',
];
$localMailerTest = PHP_SAPI === 'cli-server'
    && ($_SERVER['SERVER_NAME'] ?? '') === '127.0.0.1'
    && ($_SERVER['REMOTE_ADDR'] ?? '') === '127.0.0.1'
    && ($_SERVER['HTTP_HOST'] ?? '') === '127.0.0.1:8090';
require dirname(__DIR__) . '/index.php';
