import { useState, type FormEvent } from 'react';
import { api, errorMessage, useApi } from '../app/api';
import { Action, Confirm, FormActions, Notice } from '../shared/components';

export function MailerTester({ csrf }: { csrf: string }) {
    const { data, error } = useApi<{ protocol: string; host: string; port: string | number; sender: string;
        senderName: string; authentication: boolean; encryption: string }>('mailer-test', {});
    const [recipient, setRecipient] = useState('');
    const [pending, setPending] = useState('');
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const [sent, setSent] = useState('');
    function prepare(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setFailure('');
        setSent('');
        setPending(recipient.trim());
    }
    async function send() {
        if (busy || !pending) return;
        setBusy(true);
        setFailure('');
        try {
            await api('mailer-test', {}, { csrf, body: { recipient: pending } });
            setSent(pending);
            setPending('');
        } catch (failure) {
            setFailure(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <section className="max-w-xl space-y-4!">
        {error && <Notice error>{error}</Notice>}
        {!data && !error && <Notice>Loading company mail settings…</Notice>}
        {data && <>
            <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 rounded-lg border border-slate-200 p-4! text-sm">
                <dt>Server</dt><dd>{data.protocol} · {data.host}:{data.port}</dd>
                <dt>Sender</dt><dd>{data.senderName} {data.sender}</dd>
                <dt>Encryption</dt><dd>{data.encryption || 'Unspecified'}</dd>
                <dt>SMTP authentication</dt><dd>{data.authentication ? 'Enabled' : 'Disabled'}</dd>
            </dl>
            <form onSubmit={prepare}>
                <label className="grid gap-2 text-sm font-medium">Recipient email
                    <input type="email" required maxLength={254} value={recipient} onChange={event => setRecipient(event.target.value)}
                        className="rbp-field w-full px-3! py-2!" />
                </label>
                <FormActions><Action action="save" label="Send test email" submit /></FormActions>
            </form>
        </>}
        {sent && <Notice>The SMTP server accepted the test email for {sent}. Check the inbox to confirm delivery.</Notice>}
        {pending && <Confirm title={`Send a test email to ${pending}?`} busy={busy} error={failure}
            onCancel={() => setPending('')} onSave={send} />}
    </section>;
}
