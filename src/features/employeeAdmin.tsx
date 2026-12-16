import { SearchableSelect } from '../shared/SearchableSelect';
import { useRef, useState, type FormEvent, type ReactNode } from 'react';
import { api, errorMessage, useApi, type Row } from '../app/api';
import { Action, Confirm, CsvDownload, FormActions, Icon, Notice, RecordCards, Table, Tabs } from '../shared/components';

const endpoint = 'employee-admin';
const fieldClass = 'rbp-field w-full px-3! py-2!';
const catalogs = [
    ['employment-types', 'Employment Types'], ['work-modes', 'Work Mode'], ['locations', 'Locations'],
    ['cost-centers', 'Cost Centers'], ['departments', 'Departments'], ['job-categories', 'Job Category'],
];
type Values = Record<string, FormDataEntryValue>;
type Choice = { code: string; name: string };
type EmployeeDetail = {
    identity: { identityId: string; firstName: string; lastName: string; emailAddress: string; location: string };
    movement: Record<string, string | number> | null;
    accounts: { username: string }[];
    role: string;
    roles: Choice[];
    choices: Record<string, Choice[]>;
};

function Field({ label, children }: { label: string; children: ReactNode }) {
    return <label className="grid min-w-0 gap-1.5 text-sm font-medium text-slate-700">{label}{children}</label>;
}

function EditRecords({ csrf, query, headers, filename, title, base, headerAction, onSaved, children }: {
    csrf: string; query: Record<string, string>; headers: string[]; filename: string; base?: object;
    title: string; headerAction?: ReactNode; onSaved: (count: number) => void; children: ReactNode;
}) {
    const [action, setAction] = useState<'add' | 'upload'>();
    const [pending, setPending] = useState<{ values?: Values; file?: File }>();
    const [saving, setSaving] = useState(false);
    const [failure, setFailure] = useState('');
    function prepare(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        setFailure('');
        if (action === 'upload') {
            const file = form.get('csv');
            if (!(file instanceof File) || !file.size || file.size > 262144) {
                setFailure('Choose a UTF-8 CSV or tab-delimited file up to 256 KB.');
                return;
            }
            setPending({ file });
        } else {
            setPending({ values: Object.fromEntries(form) });
        }
    }
    async function save() {
        if (!pending || saving) return;
        setSaving(true);
        setFailure('');
        try {
            const values = pending.file ? { csv: await pending.file.text() } : pending.values;
            const result = await api<{ added: number }>(endpoint, query, { csrf, body: { ...base, ...values } });
            setPending(undefined);
            setAction(undefined);
            onSaved(result.added);
        } catch (error) {
            setFailure(errorMessage(error));
        } finally {
            setSaving(false);
        }
    }
    return <section className="mb-4! space-y-3!">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">{title}</h2>
            <div className="ml-auto! flex flex-wrap items-center gap-2">
                {headerAction}
                <CsvDownload headers={headers} filename={filename} />
                <button type="button" onClick={() => { setFailure(''); setAction('upload'); }}
                    className="rbp-action inline-flex items-center gap-2 rounded-md border border-slate-300 px-3! py-2! text-sm font-semibold text-pfcolor">
                    Upload CSV <Icon name="bi-upload" />
                </button>
                <Action action="add" onClick={() => { setFailure(''); setAction('add'); }} />
            </div>
        </div>
        {action && <form key={action} onSubmit={prepare} className="space-y-3! rounded-xl border border-slate-200 p-4!">
            {action === 'add' ? <div className="grid gap-3 sm:grid-cols-2">{children}</div> :
                <Field label="CSV or tab-delimited file"><input type="file" className={fieldClass} name="csv" accept=".csv,.tsv,.txt,text/csv,text/tab-separated-values,text/plain" required /></Field>}
            {failure && !pending && <Notice error>{failure}</Notice>}
            <FormActions><Action action="cancel" onClick={() => setAction(undefined)} /><Action action="save" submit /></FormActions>
        </form>}
        {pending && <Confirm title={action === 'upload' ? 'Import these records?' : 'Save this record?'}
            busy={saving} error={failure} onCancel={() => setPending(undefined)} onSave={save} />}
    </section>;
}

export function EmployeeSetup({ csrf }: { csrf: string }) {
    const [selected, setSelected] = useState(0);
    return <Tabs label="Employee reference tables" labels={catalogs.map(([, label]) => label)} selected={selected} onSelect={setSelected}>
        <ReferenceCatalog key={selected} csrf={csrf} catalog={catalogs[selected][0]} label={catalogs[selected][1]} />
    </Tabs>;
}

function ReferenceCatalog({ csrf, catalog, label }: { csrf: string; catalog: string; label: string }) {
    const [revision, setRevision] = useState(0);
    const [message, setMessage] = useState('');
    const query = { view: 'references', catalog };
    const { data, error } = useApi<{ headers: string[]; rows: Row[] }>(endpoint, query, revision);
    return <>
        <EditRecords csrf={csrf} query={query} title={label} filename={`${catalog}-template.csv`} headers={data?.headers ?? ['code', 'name']}
            onSaved={count => { setMessage(count ? `${count} added.` : 'These records already exist.'); setRevision(value => value + 1); }}>
            <Field label="Code"><input name="code" className={fieldClass} required /></Field>
            <Field label="Name"><input name="name" className={fieldClass} required /></Field>
        </EditRecords>
        {message && <Notice>{message}</Notice>}
        {error && <Notice error>{error}</Notice>}
        {!data && !error && <Notice>Loading records…</Notice>}
        {data && <RecordCards columns={{ code: 'Code', name: 'Name' }} rows={data.rows} />}
    </>;
}

export function IdentityAccess({ csrf }: { csrf: string }) {
    const [selected, setSelected] = useState('');
    const [resetOpen, setResetOpen] = useState(false);
    const [revision, setRevision] = useState(0);
    const [message, setMessage] = useState('');
    const query = { view: 'identity' };
    const { data, error } = useApi<{ headers: string[]; rows: Row[] }>(endpoint, query, revision);
    if (resetOpen) return <ResetEmployeePassword csrf={csrf} onBack={() => setResetOpen(false)} />;
    if (selected) {
        return <IdentityDetail key={selected} id={selected} csrf={csrf} onBack={() => {
            setSelected('');
            setRevision(value => value + 1);
        }} />;
    }
    return <>
        <EditRecords csrf={csrf} query={query} base={{ operation: 'identity' }} title="Employee identities" filename="employee-identity-template.csv"
            headerAction={<Action action="edit" label="Reset password" onClick={() => setResetOpen(true)} />}
            headers={data?.headers ?? ['identityId', 'firstName', 'lastName', 'email']}
            onSaved={count => { setMessage(`${count} added to Identity.`); setRevision(value => value + 1); }}>
            <Field label="Identity ID"><input name="identityId" maxLength={20} className={fieldClass} required /></Field>
            <Field label="Email"><input name="email" type="email" maxLength={50} className={fieldClass} required /></Field>
            <Field label="First name"><input name="firstName" maxLength={50} className={fieldClass} required /></Field>
            <Field label="Last name"><input name="lastName" maxLength={50} className={fieldClass} required /></Field>
        </EditRecords>
        {message && <Notice>{message}</Notice>}
        {error && <Notice error>{error}</Notice>}
        {!data && !error && <Notice>Loading identities…</Notice>}
        {data && <Table columns={{ identityId: 'Identity ID', firstName: 'First name', lastName: 'Last name', email: 'Email',
            departmentCode: 'Department', positionCode: 'Position' }} rows={data.rows} summary="Select an identity to set movement and access."
            rowAction={row => <button type="button" className="text-sm font-semibold text-pfcolor hover:underline"
                aria-label={`Configure identity ${row.identityId}`} onClick={() => setSelected(String(row.identityId))}>Configure</button>} />}
    </>;
}

function ResetEmployeePassword({ csrf, onBack }: { csrf: string; onBack: () => void }) {
    const [pending, setPending] = useState<{ username: string; currentPassword: string }>();
    const [credentials, setCredentials] = useState<{ username: string; password: string }>();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const form = useRef<HTMLFormElement>(null);
    async function save() {
        if (!pending || busy) return;
        setBusy(true);
        setFailure('');
        try {
            const result = await api<{ username: string; password: string }>(endpoint, { view: 'identity' }, {
                csrf, body: { operation: 'reset-password', ...pending },
            });
            form.current?.reset();
            setCredentials(result);
            setPending(undefined);
        } catch (error) {
            setFailure(errorMessage(error));
        } finally {
            setBusy(false);
        }
    }
    return <section className="space-y-4!">
        <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">Reset Payfactor password</h2>
            <Action action="back" disabled={busy} onClick={onBack} />
        </div>
        {credentials ? <InitialCredentials {...credentials} label="New password" onDismiss={onBack} /> :
            <form ref={form} className="grid max-w-xl gap-4" onSubmit={event => {
                event.preventDefault();
                const values = new FormData(event.currentTarget);
                setFailure('');
                setPending({ username: String(values.get('username')).trim(), currentPassword: String(values.get('currentPassword')) });
            }}>
                <Field label="Payfactor username"><input className={fieldClass} name="username" maxLength={20} required autoComplete="off" /></Field>
                <Field label="Your current admin password"><input className={fieldClass} name="currentPassword" type="password"
                    maxLength={1024} required autoComplete="current-password" /></Field>
                <FormActions><Action action="cancel" onClick={onBack} /><Action action="save" label="Reset password" submit /></FormActions>
            </form>}
        {pending && <Confirm title={`Reset the password for ${pending.username}?`}
            warning="This replaces the account’s current Payfactor password."
            busy={busy} error={failure} onCancel={() => setPending(undefined)} onSave={save} />}
    </section>;
}

const movementFields = [
    ['departmentCode', 'Department'], ['positionCode', 'Position'], ['jobCategoryCode', 'Job category'],
    ['laborCode', 'Employment type'], ['costCode', 'Cost center'], ['locationCode', 'Location'],
] as const;

function IdentityDetail({ id, csrf, onBack }: { id: string; csrf: string; onBack: () => void }) {
    const [revision, setRevision] = useState(0);
    const [tab, setTab] = useState(0);
    const [pending, setPending] = useState<{ operation: string; values: Values }>();
    const [saving, setSaving] = useState(false);
    const [failure, setFailure] = useState('');
    const [message, setMessage] = useState('');
    const [initial, setInitial] = useState<{ username: string; password: string }>();
    const { data, error } = useApi<EmployeeDetail>(endpoint, { view: 'identity', identityId: id }, revision);
    function prepare(event: FormEvent<HTMLFormElement>, operation: string) {
        event.preventDefault();
        setFailure('');
        setMessage('');
        setInitial(undefined);
        setPending({ operation, values: Object.fromEntries(new FormData(event.currentTarget)) });
    }
    async function save() {
        if (!pending || saving) return;
        setSaving(true);
        setFailure('');
        try {
            const result = await api<{ lineId?: number; created?: boolean; username?: string; initialPassword?: string }>(endpoint, { view: 'identity' }, {
                csrf, body: { operation: pending.operation, identityId: id, ...pending.values },
            });
            setMessage(pending.operation === 'movement' ? 'Employee movement saved.' :
                result.created ? 'Account created and recruitment access saved.' : 'Recruitment access updated for the existing account.');
            if (result.username && result.initialPassword) {
                setInitial({ username: result.username, password: result.initialPassword });
            }
            if (pending.operation === 'movement') setTab(1);
            setPending(undefined);
            setRevision(value => value + 1);
        } catch (error) {
            setFailure(errorMessage(error));
        } finally {
            setSaving(false);
        }
    }
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <h2 className="min-w-0 font-semibold text-pfcolor">{data ? `${data.identity.firstName} ${data.identity.lastName} (${id})` : id}</h2>
            <Action action="back" onClick={onBack} disabled={saving} />
        </div>
        {message && <Notice>{message}</Notice>}
        {initial && <InitialCredentials {...initial} onDismiss={() => setInitial(undefined)} />}
        {error && <Notice error>{error}</Notice>}
        {!error && !data && <Notice>Loading identity…</Notice>}
        {data && <Tabs label="Employee setup steps" labels={['Employee Movement', 'User Access']} selected={tab} onSelect={setTab}>
            {tab === 0 ? <form onSubmit={event => prepare(event, 'movement')} className="max-w-3xl space-y-4!">
                <div className="grid gap-3 sm:grid-cols-2">
                    {movementFields.map(([name, label]) => <Field key={name} label={label}>
                        <SearchableSelect name={name} className={fieldClass} required defaultValue={name === 'locationCode' ? data.identity.location ?? '' : data.movement?.[name] ?? ''}>
                            <option value="" disabled>Select {label.toLowerCase()}</option>
                            {data.choices[name].map((item, index) => <option key={`${item.code}-${index}`} value={item.code}>{item.name} ({item.code})</option>)}
                        </SearchableSelect>
                    </Field>)}
                    <Field label="Effective date"><input name="dateEffective" className={fieldClass} type="date" required /></Field>
                </div>
                <FormActions><Action action="cancel" onClick={onBack} /><Action action="save" label="Save movement" submit /></FormActions>
            </form> : !data.movement?.departmentCode || !data.movement?.positionCode ? <Notice>Save an employee movement with a department and position first.</Notice> :
                <form onSubmit={event => prepare(event, 'access')} className="max-w-3xl space-y-4!">
                    <Notice>{data.accounts.length ? 'Recruitment access will be set on the existing Payfactor account.' :
                        'Copy the generated password after saving. It will only be shown once.'}</Notice>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="Username"><input name="username" maxLength={20} className={fieldClass} required
                            defaultValue={data.accounts[0]?.username ?? id} readOnly={data.accounts.length > 0} /></Field>
                        <Field label="Recruitment role"><SearchableSelect name="role" className={fieldClass} required defaultValue={data.role}>
                            <option value="" disabled>Select role</option>
                            {data.roles.map(role => <option key={role.code} value={role.code}>{role.name}</option>)}
                        </SearchableSelect></Field>
                    </div>
                    <FormActions><Action action="cancel" onClick={onBack} /><Action action="save" label="Save access" submit /></FormActions>
                </form>}
        </Tabs>}
        {pending && <Confirm title={pending.operation === 'movement' ? 'Save this employee movement?' :
            data?.accounts.length ? 'Save recruitment access?' : 'Create this account and show the initial password?'}
            error={failure} busy={saving} onCancel={() => setPending(undefined)} onSave={save} />}
    </>;
}

function InitialCredentials({ username, password, label = 'Initial password', onDismiss }: {
    username: string; password: string; label?: string; onDismiss: () => void;
}) {
    const input = useRef<HTMLInputElement>(null);
    const [status, setStatus] = useState('');
    async function copy() {
        try {
            if (navigator.clipboard && window.isSecureContext) {
                await navigator.clipboard.writeText(password);
            } else {
                input.current?.focus();
                input.current?.select();
                if (!document.execCommand('copy')) throw new Error('Clipboard unavailable');
            }
            setStatus('Password copied.');
        } catch {
            input.current?.focus();
            input.current?.select();
            setStatus('Press Ctrl+C to copy the selected password.');
        }
    }
    return <section aria-label="Account credentials" className="mb-4! max-w-xl space-y-3! rounded-xl border border-slate-200 p-4!">
        <p className="text-sm">Username <strong>{username}</strong></p>
        <Field label={label}><input ref={input} className={fieldClass} value={password} readOnly
            autoComplete="off" spellCheck={false} onFocus={event => event.currentTarget.select()} /></Field>
        <p className="text-sm text-slate-600">Copy the password before leaving this page.</p>
        {status && <Notice>{status}</Notice>}
        <FormActions>
            <Action action="cancel" label="Done" onClick={onDismiss} />
            <button type="button" className="rbp-action inline-flex items-center gap-2 rounded-md bg-pfcolor px-3! py-2! text-sm font-semibold text-white"
                onClick={copy}>Copy password <Icon name="bi-clipboard" /></button>
        </FormActions>
    </section>;
}
