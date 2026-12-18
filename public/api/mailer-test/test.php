<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli-server'
    || ($_SERVER['SERVER_NAME'] ?? '') !== '127.0.0.1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1'
    || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:8090') {
    http_response_code(404);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
    require __DIR__ . '/index.php';
    return;
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Payfactor SMTP test</title>
</head>
<body>
    <h1>Payfactor SMTP test</h1>
    <p>Send the test message using the SMTP settings in <code>companySetting</code>.</p>
    <pre id="settings" role="status">Loading mail settings…</pre>
    <form id="test-form">
        <label>Recipient email <input id="recipient" type="email" required maxlength="254"></label>
        <button id="send" type="submit" disabled>Send test email</button>
    </form>
    <pre id="result" role="status"></pre>
    <script>
        const settings = document.getElementById('settings');
        const recipient = document.getElementById('recipient');
        const send = document.getElementById('send');
        const result = document.getElementById('result');

        async function request(url, options) {
            const response = await fetch(url, options);
            const data = await response.json();
            if (!response.ok) {
                throw new Error(data.message || 'HTTP ' + response.status);
            }
            return data;
        }

        request('./index.php').then(data => {
            const { recipient: defaultRecipient, instructions, ...mailSettings } = data;
            settings.textContent = JSON.stringify(mailSettings, null, 2);
            recipient.value = defaultRecipient;
            send.disabled = false;
        }).catch(error => {
            settings.textContent = error.message;
        });

        document.getElementById('test-form').addEventListener('submit', async event => {
            event.preventDefault();
            send.disabled = true;
            result.textContent = 'Sending…';
            try {
                await request('./test.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ recipient: recipient.value.trim() }),
                });
                result.textContent = 'The SMTP server accepted the test email.';
            } catch (error) {
                result.textContent = error.message;
            } finally {
                send.disabled = false;
            }
        });
    </script>
</body>
</html>
