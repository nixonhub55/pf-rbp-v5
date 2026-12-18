<?php

declare(strict_types=1);

require_once __DIR__ . '/employee-admin/credentials.php';

function recruitmentStaffMail(array $ids, string $subject, string $message, bool $byCode = false): array
{
    $jobs = [];
    foreach (array_unique(array_map('strval', $ids)) as $id) {
        if (in_array($id, ['', '0'], true)) {
            continue;
        }
        $field = $byCode ? 'code' : 'identityId';
        $rows = selectRows("SELECT emailAddress FROM `identity` WHERE `$field` = ? LIMIT 2", [$id]);
        $email = count($rows) === 1 ? trim((string) $rows[0]['emailAddress']) : '';
        if ($rows === [] && !$byCode) {
            $accounts = selectRows('SELECT DISTINCT email FROM users WHERE identityid = ? OR username = ? LIMIT 2', [$id, $id]);
            $email = count($accounts) === 1 ? trim((string) $accounts[0]['email']) : '';
        }
        $jobs[] = [$email, $subject, $message];
    }
    return $jobs;
}

function recruitmentApplicantMail(array $input, string $id, string $subject, string $message): array
{
    if (($input['sendApplicantEmail'] ?? false) !== true) {
        return [];
    }
    $profile = selectRows('SELECT email FROM candidateProfileInfo WHERE cmId = ? ORDER BY id DESC LIMIT 1', [$id]);
    return [[trim((string) ($profile[0]['email'] ?? '')), $subject, $message]];
}

function recruitmentApplicationOwnersMail(string $id, string $subject, string $message): array
{
    $request = selectRows('SELECT request.createdBy, request.hrCode FROM sourcingTrackerMaster AS candidate
        JOIN jobRequestMaster AS request ON request.id = candidate.jobReqId WHERE candidate.id = ?', [$id])[0] ?? [];
    return array_merge(recruitmentStaffMail([$request['createdBy'] ?? ''], $subject, $message),
        recruitmentStaffMail([$request['hrCode'] ?? ''], $subject, $message, true));
}

// Call after the workflow action succeeds. A mail failure must not invite a second workflow submission.
function recruitmentMailResult(array $result, callable $prepare): array
{
    try {
        $jobs = [];
        $failed = 0;
        foreach ($prepare() as [$email, $subject, $message]) {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                ++$failed;
                continue;
            }
            $jobs[strtolower($email) . "\n" . $subject] = [$email, $subject, $message];
        }
        if ($jobs !== []) {
            $settings = companySmtpSettings();
            foreach ($jobs as [$email, $subject, $message]) {
                try {
                    sendCompanySmtp($settings, $email, $subject, $message, 'Recruitment notification email failed.');
                } catch (Throwable $error) {
                    ++$failed;
                    error_log('Recruitment email delivery failed: ' . get_class($error));
                }
            }
        }
        if ($failed > 0) {
            $result['emailWarning'] = 'One or more email notifications could not be sent. Check the recipient addresses and company mail settings.';
        }
    } catch (Throwable $error) {
        error_log('Recruitment email preparation failed: ' . get_class($error));
        $result['emailWarning'] = 'Email notifications could not be sent. Check the company mail settings.';
    }
    return $result;
}

function recruitmentApplicantUpdate(array $input, string $id, string $subject, string $body): array
{
    return recruitmentMailResult(['saved' => true], static fn (): array =>
        recruitmentApplicantMail($input, $id, $subject, $body));
}
