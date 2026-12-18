import { SearchableSelect } from '../shared/SearchableSelect';
import { useState } from 'react';
import { api, errorMessage, type EmailResult, type Row, useApi, withEmailWarning } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, Table, Tabs } from '../shared/components';

type Choice = { code: string | number; name: string };
type Orientation = { candidate: Row; details: Row; times: { val: string; txt: string }[]; contacts: Choice[]; checklist: Choice[] };
const endpoint = 'onboarding-orientation';
const inputClass = 'rbp-field w-full px-3! py-2!';

export function OnboardingOrientation({ csrf }: { csrf: string }) {
    const [id, setId] = useState('');
    const [tab, setTab] = useState(0);
    const [revision, setRevision] = useState(0);
    const [notice, setNotice] = useState('');
    const { data, error } = useApi<{ candidates: Row[] }>(endpoint, {}, revision);
    if (id) return <OrientationDetail key={id} csrf={csrf} id={id} onBack={() => setId('')} onSave={message => {
        setId('');
        setNotice(message);
        setRevision(current => current + 1);
    }} />;
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading orientation queue…</Notice>;
    return <>
        {notice && <Notice>{notice}</Notice>}
        <Tabs labels={['Pending', 'Started']} selected={tab} onSelect={setTab}>
            <Table key={tab} columns={{ fullname: 'Candidate', jobTitle: 'Position' }}
                rows={data.candidates.filter(row => Number(row.isStarted ?? 0) === tab)}
                rowAction={row => <Action disabled={row.canEdit !== true} action="save" label="Review orientation" onClick={() => { setNotice(''); setId(String(row.stId)); }} />} />
        </Tabs>
    </>;
}

type DetailProps = { csrf: string; id: string; onBack: () => void; onSave: (message: string) => void };

function OrientationDetail(props: DetailProps) {
    const { data, error } = useApi<Orientation>(endpoint, { id: props.id });
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <div><h2 className="font-semibold text-pfcolor">Start Date &amp; Orientation</h2>
                {data && <p>{display(data.candidate.fullname)}</p>}</div>
            <Action action="back" onClick={props.onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : data ? <OrientationForm {...props} data={data} /> : <Notice>Loading orientation…</Notice>}
    </>;
}

function storedChoices(value: Row[string] | undefined): string[] {
    try {
        const parsed: unknown = JSON.parse(String(value ?? '[]'));
        return Array.isArray(parsed) ? parsed.map(String) : [];
    } catch {
        return [];
    }
}

function OrientationForm({ csrf, id, onSave, data }: DetailProps & { data: Orientation }) {
    const { details } = data;
    const [fields, setFields] = useState({ startDate: String(details.startDate ?? '').slice(0, 10),
        startTime: String(details.startTime ?? ''), probationPeriod: String(details.probationPeriod ?? '').slice(0, 10),
        orType: String(details.orType ?? ''), contacts: storedChoices(details.contacts), checklist: storedChoices(details.checkList) });
    const [operation, setOperation] = useState<'save' | 'confirm'>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const started = Number(details.isStarted ?? data.candidate.isStarted ?? 0) !== 0;
    const text = (key: 'startDate' | 'startTime' | 'probationPeriod' | 'orType') =>
        (value: string) => setFields(current => ({ ...current, [key]: value }));
    const toggle = (key: 'contacts' | 'checklist', code: string, checked: boolean) =>
        setFields(current => ({ ...current, [key]: checked ? [...current[key], code] : current[key].filter(value => value !== code) }));
    async function save(sendApplicantEmail: boolean) {
        setBusy(true);
        try {
            const result = await api<EmailResult>(endpoint, {}, { csrf, body: { id, operation, ...fields, sendApplicantEmail } });
            onSave(withEmailWarning(operation === 'confirm' ? 'Start date confirmed.' : 'Orientation details saved.', result));
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <form onSubmit={event => { event.preventDefault(); setError(''); setOperation('save'); }} className="grid gap-4">
        <fieldset disabled={started} className="grid gap-4 sm:grid-cols-2">
            <label className="grid gap-1.5">Start date<input type="date" required className={inputClass}
                value={fields.startDate} onChange={event => text('startDate')(event.target.value)} /></label>
            <label className="grid gap-1.5">Start time<SearchableSelect required className={inputClass} value={fields.startTime}
                onChange={event => text('startTime')(event.target.value)}>
                <option value="">Select start time</option>{data.times.map(time => <option key={time.val} value={time.val}>{time.txt}</option>)}
            </SearchableSelect></label>
            <label className="grid gap-1.5">Probation period ends<input type="date" min={fields.startDate} className={inputClass}
                value={fields.probationPeriod} onChange={event => text('probationPeriod')(event.target.value)} /></label>
            <label className="grid gap-1.5">Orientation type<SearchableSelect required className={inputClass} value={fields.orType}
                onChange={event => text('orType')(event.target.value)}>
                <option value="">Select orientation type</option><option>In-person</option><option>Virtual</option>
            </SearchableSelect></label>
            {(['contacts', 'checklist'] as const).map(key => <fieldset key={key} className="grid gap-2">
                <legend className="mb-2! font-semibold">{key === 'contacts' ? 'Orientation contacts' : 'Orientation checklist'}</legend>
                {data[key].map(choice => <label key={choice.code} className="flex items-center gap-2">
                    <input type="checkbox" checked={fields[key].includes(String(choice.code))}
                        onChange={event => toggle(key, String(choice.code), event.target.checked)} />{choice.name}
                </label>)}
            </fieldset>)}
        </fieldset>
        <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
            <div><dt className="text-sm text-slate-600">Position</dt><dd>{display(data.candidate.jobTitle)}</dd></div>
            {Object.entries({ departmentName: 'Department', workMode: 'Work mode', location: 'Work location', hmName: 'Manager' })
                .map(([key, label]) => <div key={key}><dt className="text-sm text-slate-600">{label}</dt><dd>{display(details[key])}</dd></div>)}
        </dl>
        {!started && <FormActions>
            {Boolean(details.startDate) && <Action action="save" label="Confirm start date" onClick={() => {
                setError('');
                setOperation('confirm');
            }} />}
            <Action action="save" submit />
        </FormActions>}
        {operation && <Confirm title={operation === 'confirm' ? 'Confirm this start date?' : 'Save orientation details?'}
            email={operation === 'confirm' ? 'Confirming will email the start date and orientation details to the applicant.' : undefined}
            onCancel={() => setOperation(undefined)} onSave={save} busy={busy} error={error} />}
    </form>;
}
