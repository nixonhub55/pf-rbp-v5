<?php

declare(strict_types=1);

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;

function decodeRbpSmtpPassword(string $password, string $ivSecret): string|false
{
    $encrypted = base64_decode($password, true);
    return $encrypted === false ? false : openssl_decrypt($encrypted, 'AES-256-CBC',
        hash('sha256', 'ftsi'), 0, substr(hash('sha256', $ivSecret), 0, 16));
}

function sendRbpSmtp(?array $defaults, string $recipient, string $subject, string $message, string $failure): void
{
    if (!$defaults || strtolower((string) $defaults['protocol']) !== 'smtp'
        || !filter_var($defaults['smtp_user'], FILTER_VALIDATE_EMAIL) || empty($defaults['smtp_host'])) {
        throw new ApiError('Configure the Payfactor SMTP host and sender address first.', 503);
    }
    $autoload = dirname(__DIR__, 4) . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new ApiError('The Payfactor mailer dependencies are unavailable.', 503);
    }
    require_once $autoload;
    $secret = null;
    if ($defaults['smtp_auth'] ?? true) {
        $secret = decodeRbpSmtpPassword((string) $defaults['smtp_pass'], $defaults['iv_secret'] ?? 'p@yf@ct0rt34m2018');
        if ($secret === false) {
            throw new ApiError('The Payfactor SMTP credential could not be read.', 503);
        }
    }
    try {
        $port = (int) $defaults['smtp_port'];
        $implicitTls = in_array(strtolower((string) $defaults['authType']), ['ssl', 'smtps'], true) || $port === 465;
        $transport = new EsmtpTransport($defaults['smtp_host'], $port, $implicitTls ? true : null);
        $transport->getStream()->setTimeout(10);
        if ($secret !== null) {
            $transport->setUsername($defaults['smtp_user'])->setPassword($secret);
        }
        $mailer = new Mailer($transport);
        $sender = new \Symfony\Component\Mime\Address($defaults['smtp_user'], (string) ($defaults['sender_name'] ?? ''));
        $mailer->send((new Email())->from($sender)->to($recipient)->subject($subject)->text($message));
    } catch (Throwable $exception) {
        $smtpCode = $exception instanceof \Symfony\Component\Mailer\Exception\UnexpectedResponseException
            ? (int) $exception->getCode() : 0;
        $status = $smtpCode >= 400 && $smtpCode <= 599 ? " SMTP status: $smtpCode." : '';
        error_log('RBP SMTP delivery failed: ' . get_class($exception) . $status);
        throw new ApiError($failure . $status, 502);
    }
}
