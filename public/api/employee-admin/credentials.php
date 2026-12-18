<?php

declare(strict_types=1);

use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mime\Email;
use PHPMailer\PHPMailer\PHPMailer;

const RBP_COMPANY_SMTP_IV_SECRET = 'p@yf@ct0rt34m2018';

function decodeRbpSmtpPassword(string $password, string $ivSecret): string|false
{
    $encrypted = base64_decode($password, true);
    return $encrypted === false ? false : openssl_decrypt($encrypted, 'AES-256-CBC',
        hash('sha256', 'ftsi'), 0, substr(hash('sha256', $ivSecret), 0, 16));
}

function companySmtpSettings(): array
{
    $rows = selectRows('SELECT protocol,smtpHost,smtpPort,kioskEmail,defaultSenderName,`password`,smtpAuth,authType
        FROM companySetting LIMIT 2');
    if (count($rows) !== 1) {
        throw new ApiError('The company mailer needs exactly one companySetting record.', 503);
    }
    $config = $rows[0];
    $config['smtpAuth'] = filter_var($config['smtpAuth'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($config['smtpAuth'] === null) {
        throw new ApiError('Check the SMTP authentication setting in companySetting.', 503);
    }
    return $config;
}

function sendCompanySmtp(array $config, string $recipient, string $subject, string $message, string $failure): void
{
    $decryptedPassword = $config['smtpAuth']
        ? decodeRbpSmtpPassword((string) $config['password'], RBP_COMPANY_SMTP_IV_SECRET) : null;
    if ($decryptedPassword === false || $decryptedPassword === '') {
        throw new ApiError('The Payfactor SMTP credential could not be read.', 503);
    }
    sendRbpSmtp([
        'protocol' => $config['protocol'], 'smtp_host' => $config['smtpHost'], 'smtp_port' => $config['smtpPort'],
        'smtp_user' => $config['kioskEmail'], 'smtp_auth' => $config['smtpAuth'],
        'authType' => $config['authType'], 'sender_name' => $config['defaultSenderName'],
    ], $recipient, $subject, $message, $failure, decryptedPassword: $decryptedPassword);
}

function sendRbpSmtp(?array $defaults, string $recipient, string $subject, string $message, string $failure,
    ?string $decryptedPassword = null): void
{
    if (!$defaults || strtolower((string) $defaults['protocol']) !== 'smtp'
        || !filter_var($defaults['smtp_user'], FILTER_VALIDATE_EMAIL) || empty($defaults['smtp_host'])) {
        throw new ApiError('Configure the Payfactor SMTP host and sender address first.', 503);
    }
    $webRoot = dirname(__DIR__, 2);
    $payfactor = dirname($webRoot, basename($webRoot) === 'public' ? 2 : 1);
    $autoload = $payfactor . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }
    $useSymfony = class_exists(Mailer::class) && class_exists(EsmtpTransport::class) && class_exists(Email::class);
    if (!$useSymfony && !class_exists(PHPMailer::class)) {
        $directory = $payfactor . '/api/third_party/PHPMailer';
        $files = ['Exception.php', 'PHPMailer.php', 'SMTP.php'];
        foreach ($files as $file) {
            if (!is_file("$directory/$file")) {
                throw new ApiError('The Payfactor mailer dependencies are unavailable.', 503);
            }
        }
        foreach ($files as $file) {
            require_once "$directory/$file";
        }
    }
    $secret = null;
    if ($defaults['smtp_auth'] ?? true) {
        $secret = $decryptedPassword
            ?? decodeRbpSmtpPassword((string) $defaults['smtp_pass'], $defaults['iv_secret'] ?? RBP_COMPANY_SMTP_IV_SECRET);
        if ($secret === false) {
            throw new ApiError('The Payfactor SMTP credential could not be read.', 503);
        }
    }
    $lastServerCode = 0;
    $lastServerDetail = '';
    try {
        $port = (int) $defaults['smtp_port'];
        $encryption = strtolower(trim((string) $defaults['authType']));
        $implicitTls = in_array($encryption, ['ssl', 'smtps'], true) || $port === 465;
        if (!$useSymfony) {
            $legacyMailer = new PHPMailer(true);
            $legacyMailer->isSMTP();
            $legacyMailer->Host = $defaults['smtp_host'];
            $legacyMailer->Port = $port;
            $legacyMailer->Timeout = 10;
            $legacyMailer->CharSet = 'UTF-8';
            // PHPMailer can clear the SMTP error when it closes a failed session.
            $legacyMailer->SMTPDebug = \PHPMailer\PHPMailer\SMTP::DEBUG_SERVER;
            $legacyMailer->Debugoutput = static function (string $line) use (&$lastServerCode, &$lastServerDetail): void {
                if (preg_match('/^SERVER -> CLIENT:\s*([45]\d{2})(?=[ -])/', $line, $match)) {
                    $lastServerCode = (int) $match[1];
                    $lastServerDetail = $line;
                }
            };
            $legacyMailer->SMTPSecure = $implicitTls ? 'ssl' : (in_array($encryption, ['tls', 'starttls'], true) ? 'tls' : '');
            $legacyMailer->SMTPAuth = $secret !== null;
            if ($secret !== null) {
                $legacyMailer->Username = $defaults['smtp_user'];
                $legacyMailer->Password = $secret;
            }
            $legacyMailer->setFrom($defaults['smtp_user'], (string) ($defaults['sender_name'] ?? ''));
            $legacyMailer->addAddress($recipient);
            $legacyMailer->Subject = $subject;
            $legacyMailer->Body = $message;
            $legacyMailer->send();
            return;
        }
        $transport = new EsmtpTransport($defaults['smtp_host'], $port, $implicitTls ? true : null);
        $transport->getStream()->setTimeout(10);
        if ($secret !== null) {
            $transport->setUsername($defaults['smtp_user'])->setPassword($secret);
        }
        $mailer = new Mailer($transport);
        $sender = new \Symfony\Component\Mime\Address($defaults['smtp_user'], (string) ($defaults['sender_name'] ?? ''));
        $mailer->send((new Email())->from($sender)->to($recipient)->subject($subject)->text($message));
    } catch (Throwable $exception) {
        $smtpCode = 0;
        $smtpDetail = '';
        if ($exception instanceof \Symfony\Component\Mailer\Exception\UnexpectedResponseException) {
            $smtpCode = (int) $exception->getCode();
            $smtpDetail = $exception->getMessage();
        } elseif (isset($legacyMailer)) {
            $smtpError = $legacyMailer->getSMTPInstance()->getError();
            $smtpCode = (int) ($smtpError['smtp_code'] ?? 0) ?: $lastServerCode;
            $smtpDetail = trim((string) ($smtpError['detail'] ?? '')) ?: $lastServerDetail;
        }
        $status = $smtpCode >= 400 && $smtpCode <= 599 ? " SMTP status: $smtpCode." : '';
        if ($smtpCode === 530) {
            $status .= match (true) {
                stripos($smtpDetail, 'starttls') !== false => ' The server requires STARTTLS. Check the SMTP encryption setting and port.',
                stripos($smtpDetail, 'authenticat') !== false => ' The server requires SMTP authentication. Check that SMTP authentication is enabled and the sender credentials are valid.',
                default => ' Check whether the SMTP server requires authentication or STARTTLS.',
            };
        } elseif ($smtpCode === 535) {
            $status .= ' The server rejected the SMTP username or password.';
        }
        error_log('RBP SMTP delivery failed: ' . get_class($exception) . $status);
        throw new ApiError($failure . $status, 502);
    }
}
