import { useEffect, useRef, useState } from 'react';
import { api, errorMessage, type EmailResult, type Row, useApi, withEmailWarning } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, Table, Tabs } from '../shared/components';

const endpoint = 'candidate-engagement';
const route = 'candidateEngagement';
const columns = { fullname: 'Candidate', channelName: 'Channel', jobFamilyName: 'Family',
    title: 'Position', aging: 'Aging', status: 'Status' };
type Detail = { candidate: Row; touchPoints: Row[]; logs: Row[]; heat: number; eligibilityRemarks: string };
type Change = { title: string; body: object; applicantUpdate?: boolean; warning?: string };
const field = 'rbp-field w-full px-3! py-2!';

export function CandidateEngagement({ csrf }: { csrf: string }) {
    const [id, setId] = useState('');
    const [revision, setRevision] = useState(0);
    const [notice, setNotice] = useState('');
    const { data, error } = useApi<{ rows: Row[] }>(endpoint, { route }, revision);
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading candidates…</Notice>;
    const open = (row: Row) => setId(String(row.stId ?? ''));
    return <>
        {notice && <Notice>{notice}</Notice>}
        <Table columns={columns} rows={data.rows} onRowClick={open} rowAction={row =>
            <Action action="view" label="Open candidate" disabled={!row.stId} onClick={() => open(row)} />} />
        {id && <CandidateDetail key={id} id={id} csrf={csrf} onBack={() => setId('')} onDecision={message => {
            setId('');
            setNotice(message);
            setRevision(current => current + 1);
        }} />}
    </>;
}

function CandidateDetail({ id, csrf, onBack, onDecision }: { id: string; csrf: string; onBack: () => void; onDecision: (message: string) => void }) {
    const [tab, setTab] = useState(0);
    const [revision, setRevision] = useState(0);
    const [pending, setPending] = useState<Change>();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const dialog = useRef<HTMLDialogElement>(null);
    useEffect(() => { dialog.current?.showModal(); }, []);
    const { data, error } = useApi<Detail>(endpoint, { route, id }, revision);
    function confirm(change: Change) {
        setFailure('');
        setPending(change);
    }
    async function save(sendApplicantEmail: boolean) {
        if (!pending || busy) return;
        setBusy(true);
        try {
            const result = await api<EmailResult>(endpoint, { route }, { csrf, body: { ...pending.body, id, sendApplicantEmail } });
            setPending(undefined);
            if (pending.applicantUpdate) {
                window.dispatchEvent(new Event('rbp-requisition-changed'));
                onDecision(withEmailWarning('Candidate engagement decision saved.', result));
            } else {
                setRevision(current => current + 1);
            }
        } catch (problem) {
            setFailure(errorMessage(problem));
        } finally {
            setBusy(false);
        }
    }
    return <dialog ref={dialog} aria-labelledby="engagement-title" onCancel={event => {
        event.preventDefault();
        if (!pending) onBack();
    }} className="fixed inset-y-0 right-0 left-auto m-0! h-dvh max-h-none w-[min(100vw,52rem)] max-w-none overflow-y-auto bg-white p-5! shadow-xl backdrop:bg-slate-900/25">
        <section className="grid gap-4">
        <header className="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 id="engagement-title" className="font-semibold text-pfcolor">{data ? display(data.candidate.fullname) : 'Candidate details'}</h2>
                {data && <p className="text-sm text-slate-600">{display(data.candidate.title)}</p>}
            </div>
            <Action action="back" onClick={onBack} />
        </header>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading candidate details…</Notice> :
            <Tabs label="Candidate engagement details" labels={['Overview', 'Touch points', 'Communication logs']} selected={tab} onSelect={setTab}>
                {tab === 0 && <EngagementOverview data={data} onConfirm={confirm} />}
                {tab === 1 && <TouchPoints key={revision} rows={data.touchPoints} onConfirm={confirm} />}
                {tab === 2 && <Table key="communication-logs" columns={{ tpCode: 'Type', system_date: 'Date',
                    outcome: 'Outcome', remarks: 'Remarks' }} rows={data.logs} rowAction={row => row.canDelete === true &&
                        <Action action="delete" label="Delete log" onClick={() => confirm({
                            title: 'Delete this communication log?',
                            warning: 'This entry will be removed from the candidate’s communication history.',
                            body: { operation: 'delete-log', logId: String(row.id) },
                        })} />} />}
            </Tabs>}
            {pending && <Confirm title={pending.title} warning={pending.warning}
                email={pending.applicantUpdate ? 'Confirming will email this decision to the applicant.' : undefined}
                onCancel={() => setPending(undefined)} onSave={save} busy={busy} error={failure} />}
        </section>
    </dialog>;
}

function EngagementOverview({ data, onConfirm }: { data: Detail; onConfirm: (change: Change) => void }) {
    const [heat, setHeat] = useState(data.heat);
    const [remarks, setRemarks] = useState(data.eligibilityRemarks);
    const latest = data.logs[0];
    const response = data.logs.length ? Math.round(100 * data.logs.filter(log => [1, 2].includes(Number(log.status))).length / data.logs.length) : 0;
    return <div className="grid gap-4">
        <dl className="grid gap-4 rounded-lg border border-slate-200 p-4! sm:grid-cols-2">
            {Object.entries(columns).map(([key, label]) => <div key={key}><dt className="text-sm text-slate-600">{label}</dt>
                <dd>{display(data.candidate[key])}</dd></div>)}
            <div><dt className="text-sm text-slate-600">Last contact</dt>
                <dd>{latest ? [latest.tpCode, latest.outcome, latest.remarks].filter(Boolean).map(display).join(' · ') : 'No communication logged yet.'}</dd></div>
            <div><dt className="text-sm text-slate-600">Response percentage</dt><dd>{response}%</dd></div>
        </dl>
        <label className="grid max-w-40 gap-1">Heat rating<select className={field} value={heat} onChange={event => setHeat(Number(event.target.value))}>
            <option value={0}>Select a rating</option>
            {[1, 2, 3, 4, 5].map(value => <option key={value}>{value}</option>)}
        </select></label>
        <label className="grid gap-1">Eligibility reasons<textarea className={field} rows={3} maxLength={300} value={remarks}
            onChange={event => setRemarks(event.target.value)} /></label>
        <FormActions>
            {(['Approve applicant', 'Drop', 'Park'] as const).map((label, index) =>
                <Action key={label} action={index === 1 ? 'delete' : index === 0 ? 'save' : 'view'} label={label}
                    disabled={!heat || (index === 0 && !remarks.trim())} onClick={() => onConfirm({
                        title: `${label}?`, applicantUpdate: true, body: { operation: 'decision', decision: index + 1, heat, remarks },
                    })} />)}
        </FormActions>
    </div>;
}

function TouchPoints({ rows, onConfirm }: { rows: Row[]; onConfirm: (change: Change) => void }) {
    const [points, setPoints] = useState(() => rows.map(row => ({
        code: String(row.code), name: display(row.name), date: String(row.planDate ?? '').slice(0, 10),
        selected: Number(row.isSelected) > 0, saved: Number(row.isSelected) > 0, locked: Number(row.disabled) > 0,
    })));
    const [logging, setLogging] = useState('');
    const [remarks, setRemarks] = useState('');
    const plan = points.filter(point => point.selected && !point.locked);
    const editable = points.filter(point => !point.locked);
    function update(code: string, changes: { date?: string; selected?: boolean }) {
        setPoints(current => current.map(point => point.code === code ? { ...point, ...changes } : point));
    }
    function move(code: string, direction: number) {
        const index = editable.findIndex(point => point.code === code);
        const target = editable[index + direction];
        if (!target) return;
        setPoints(current => current.map(point => point.code === code ? target : point.code === target.code ? editable[index] : point));
    }
    return <div className="grid gap-4">
        {points.map(point => {
            const index = editable.indexOf(point);
            return <div key={point.code} className="flex flex-wrap items-center gap-3 rounded-lg border border-slate-200 p-3!">
                <label className="flex min-w-24 items-center gap-2">
                    <input type="checkbox" checked={point.selected} disabled={point.locked}
                        onChange={event => update(point.code, { selected: event.target.checked })} /> {point.name}
                </label>
                <input type="date" aria-label={`Plan date for ${point.name}`} className="rbp-field px-3! py-2!" value={point.date}
                    disabled={point.locked} onChange={event => update(point.code, { date: event.target.value, selected: !!event.target.value })} />
                {point.locked ? <span className="text-sm text-slate-600">Logged</span> : <>
                    <button type="button" aria-label={`Move ${point.name} up`} className="rbp-field px-2! py-1!" disabled={index === 0}
                        onClick={() => move(point.code, -1)}>↑</button>
                    <button type="button" aria-label={`Move ${point.name} down`} className="rbp-field px-2! py-1!" disabled={index === editable.length - 1}
                        onClick={() => move(point.code, 1)}>↓</button>
                </>}
                {point.saved && <Action action="add" label="Add log" onClick={() => { setLogging(point.code); setRemarks(''); }} />}
            </div>;
        })}
        {logging && <fieldset className="grid gap-3 rounded-lg border border-slate-200 p-3!">
            <legend className="font-semibold">Log contact for {points.find(point => point.code === logging)?.name}</legend>
            <label className="grid gap-1">Remarks<textarea className={field} maxLength={150} value={remarks}
                onChange={event => setRemarks(event.target.value)} /></label>
            <FormActions>
                <Action action="cancel" onClick={() => setLogging('')} />
                {['No response', 'Reached', 'Declined'].map((label, outcome) => <Action key={label} action="save" label={label}
                    onClick={() => onConfirm({ title: `Record ${label.toLowerCase()}?`, body: { operation: 'log', code: logging, remarks, outcome } })} />)}
            </FormActions>
        </fieldset>}
        <FormActions><Action action="save" label="Save touch points" disabled={!plan.length || plan.some(point => !point.date)}
            onClick={() => onConfirm({ title: 'Save these touch points?', body: { operation: 'plan',
                points: plan.map(({ code, date }) => ({ code, date })) } })} /></FormActions>
    </div>;
}
