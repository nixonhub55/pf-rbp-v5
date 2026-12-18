import { useEffect, useRef, useState } from 'react';
import { api, errorMessage, type Row, useApi } from '../app/api';
import { Action, Confirm, display, Icon, Notice, SummaryCards, Table, Tabs } from '../shared/components';
import { SearchableSelect } from '../shared/SearchableSelect';

const endpoint = 'candidate-dashboard';
const route = 'candidateDashboard';
const columns = { DeptName: 'Department', fullName: 'Applicant', title: 'Position', decName: 'Stage', decDesc: 'Status' };
const field = 'rbp-field px-3! py-2!';
const iconButton = 'inline-flex size-9 items-center justify-center rounded-md border border-slate-300 bg-white text-pfcolor hover:bg-sky-50 focus-visible:ring-2 focus-visible:ring-pfcolor';
type Selection = { row: Row; tab: number };
const applicationSteps = [
    ['application', 'Application Collection'],
    ['interview', 'Interview'],
    ['offer', 'Offer Package'],
    ['preOnboarding', 'Pre-Onboarding'],
    ['onboarding', 'Onboarding'],
    ['orientation', 'Orientation'],
    ['profileSync', 'Employee Profile Sync'],
] as const;
type ApplicationStage = (typeof applicationSteps)[number][0];
type ApplicationProgress = Record<ApplicationStage, boolean>;
type StageResponsibilities = Record<ApplicationStage, string[]>;
type Detail = { candidate: Row; interviewers: string[]; profile: Row; experience: Row[]; credentials: Row[]; skills: string[];
    progress: ApplicationProgress; responsibilities: Omit<StageResponsibilities, 'interview'> };
const isHired = (row: Row) => row.isHired === true || String(row.decName ?? '').trim().toLowerCase() === 'hired';

export function CandidateDashboard({ csrf }: { csrf: string }) {
    const [department, setDepartment] = useState('');
    const [status, setStatus] = useState('');
    const [showHired, setShowHired] = useState<boolean>();
    const [selection, setSelection] = useState<Selection>();
    const [resume, setResume] = useState<Row>();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const [notice, setNotice] = useState('');
    const [revision, setRevision] = useState(0);
    const { data, error } = useApi<{ rows: Row[] }>(endpoint, { route }, revision);
    async function resumeCandidate() {
        if (!resume || busy) return;
        setBusy(true);
        setFailure('');
        try {
            await api(endpoint, { route }, { csrf, body: { id: String(resume.stId), operation: 'resume' } });
            setResume(undefined);
            setNotice('Candidate stage resumed.');
            setRevision(current => current + 1);
            window.dispatchEvent(new Event('rbp-requisition-changed'));
        } catch (problem) {
            setFailure(errorMessage(problem));
        } finally {
            setBusy(false);
        }
    }
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading candidates…</Notice>;
    const includeHired = showHired ?? data.rows.every(isHired);
    const visible = data.rows.filter(row => (includeHired || !isHired(row))
        && (!department || row.DeptName === department) && (!status || row.decDesc === status));
    const choices = (key: string) => [...new Set(data.rows.map(row => row[key]).filter((value): value is string =>
        typeof value === 'string' && value.trim() !== ''))].sort((a, b) => a.localeCompare(b));
    const open = (row: Row, tab: number) => setSelection({ row, tab });
    return <section className="grid gap-4">
        {notice && <Notice>{notice}</Notice>}
        <SummaryCards counts={{ Applicants: data.rows.length, Departments: choices('DeptName').length,
            'On hold': data.rows.filter(row => Number(row.mode) === 3).length,
            Approved: data.rows.filter(row => display(row.decDesc).toLowerCase() === 'approved').length,
        }} />
        <div className="flex flex-wrap gap-3">
            <label className="grid gap-1 text-sm font-medium">Department
                <SearchableSelect className={field} value={department} onChange={event => setDepartment(event.target.value)}>
                    <option value="">All departments</option>
                    {choices('DeptName').map(value => <option key={value}>{value}</option>)}
                </SearchableSelect>
            </label>
            <label className="grid gap-1 text-sm font-medium">Status
                <SearchableSelect className={field} value={status} onChange={event => setStatus(event.target.value)}>
                    <option value="">All statuses</option>
                    {choices('decDesc').map(value => <option key={value}>{value}</option>)}
                </SearchableSelect>
            </label>
            <label className="flex items-center gap-2 self-end py-2! text-sm font-medium">
                <input type="checkbox" className="size-4 accent-pfcolor" checked={data.rows.length > 0 && includeHired}
                    onChange={event => setShowHired(event.target.checked)} />
                Show hired applicants
            </label>
        </div>
        {!visible.length ? <Notice>{data.rows.length
            ? 'No applicants match the current filters.'
            : 'No applicants are visible to your account yet.'}</Notice> :
        <Table columns={columns} rows={visible} onRowClick={row => open(row, 0)} renderCell={(key, row) => {
            if (key === 'decName') return <StageProgress row={row} />;
            if (key === 'decDesc') return <StatusBadge value={row.decDesc} />;
            if (key === 'DeptName') return <button type="button" title="Hiring details"
                className="inline-flex items-center gap-2 text-left text-pfcolor hover:underline" onClick={() => open(row, 1)}>
                {display(row.DeptName)} <Icon name="bi-info-circle" />
            </button>;
            return undefined;
        }} rowAction={row => <div className="flex justify-end gap-1.5">
            <button type="button" className={iconButton} aria-label="Candidate information" title="Candidate information" onClick={() => open(row, 0)}>
                <Icon name="bi-person-vcard" />
            </button>
            <button type="button" className={iconButton} aria-label="Stage history" title="Stage history" onClick={() => open(row, 2)}>
                <Icon name="bi-clock-history" />
            </button>
            {row.canResume === true && <button type="button" className={iconButton} aria-label="Resume candidate stage" title="Resume candidate stage"
                onClick={() => { setFailure(''); setNotice(''); setResume(row); }}><Icon name="bi-play-circle" /></button>}
        </div>} />}
        {selection && <CandidateDashboardDetail key={String(selection.row.stId)} selection={selection} onClose={() => setSelection(undefined)} />}
        {resume && <Confirm title={`Resume the stage for ${display(resume.fullName)}?`} busy={busy} error={failure}
            onCancel={() => setResume(undefined)} onSave={resumeCandidate} />}
    </section>;
}

function StageProgress({ row }: { row: Row }) {
    let stage: { num?: number; max?: number } | null = null;
    try { stage = JSON.parse(String(row.stageLine ?? 'null')); } catch { /* Some records have no progress data. */ }
    const max = Number(stage?.max);
    const current = Math.min(max, Math.max(0, Number(stage?.num) || 0));
    return <div className="min-w-28">
        <p className="text-sm font-medium">{display(row.decName ?? 'Not assigned')}</p>
        {max > 0 && <div className="flex items-center gap-2 text-xs text-slate-600">
            <progress className="h-2 w-20 accent-sky-700" aria-label="Stage progress" value={current} max={max} />
            <span>{current} / {max}</span>
        </div>}
    </div>;
}

function StatusBadge({ value }: { value: Row[string] }) {
    const status = display(value ?? 'Update');
    const color = status.toLowerCase() === 'approved' ? 'bg-emerald-50 text-emerald-700'
        : status.toLowerCase() === 'rejected' ? 'bg-rose-50 text-rose-700' : 'bg-slate-100 text-slate-700';
    return <span className={`inline-flex rounded-full px-2.5! py-1! text-xs font-semibold ${color}`}>{status}</span>;
}

function CandidateDashboardDetail({ selection, onClose }: { selection: Selection; onClose: () => void }) {
    const [tab, setTab] = useState(selection.tab);
    const dialog = useRef<HTMLDialogElement>(null);
    const { data, error } = useApi<Detail>(endpoint, { route, id: String(selection.row.stId) });
    useEffect(() => { dialog.current?.showModal(); }, []);
    return <dialog ref={dialog} aria-labelledby="dashboard-candidate-title"
        className="fixed inset-0 m-auto! max-h-[85dvh] w-[min(94vw,55rem)] max-w-none overflow-y-auto rounded-xl border border-slate-200 bg-white p-5! shadow-xl backdrop:bg-slate-900/25"
        onCancel={event => { event.preventDefault(); onClose(); }}>
        <section className="grid gap-4">
            <header className="flex items-center justify-between gap-3">
                <div className="min-w-0 wrap-anywhere">
                    <h2 id="dashboard-candidate-title" className="text-lg font-semibold text-pfcolor">{display(selection.row.fullName)}</h2>
                    <p className="text-sm text-slate-600">{display(selection.row.title)} · {display(selection.row.DeptName)}</p>
                </div>
                <button type="button" className={`${iconButton} shrink-0`} aria-label="Close candidate details" title="Close candidate details" onClick={onClose}>
                    <Icon name="bi-x-lg" />
                </button>
            </header>
            {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading candidate details…</Notice> :
                <Tabs framed label="Candidate details" labels={['Candidate info', 'Hiring details', 'Stage history']} selected={tab} onSelect={setTab}>
                    {tab === 0 && <CandidateProfile data={data} />}
                    {tab === 1 && <HiringDetails candidate={data.candidate} interviewers={data.interviewers} />}
                    {tab === 2 && <ApplicationSteps progress={data.progress} responsibilities={{
                        ...data.responsibilities, interview: rosterNames(data.candidate.interViewers, data.interviewers),
                    }} />}
                </Tabs>}
        </section>
    </dialog>;
}

function ApplicationSteps({ progress, responsibilities }: { progress: ApplicationProgress; responsibilities: StageResponsibilities }) {
    const completed = applicationSteps.filter(([key]) => progress[key]).length;
    return <section className="grid gap-3" aria-label="Application progress">
        <p className="text-sm text-slate-600">{completed} of {applicationSteps.length} steps complete</p>
        <ol className="divide-y divide-slate-200 rounded-lg border border-slate-200">
            {applicationSteps.map(([key, label]) => {
                const done = progress[key];
                const people = (responsibilities[key] ?? [])
                    .map(person => display(person.replace(/^#\s*\d+\s*-\s*/, '')))
                    .filter(name => name !== '—');
                return <li key={key} className="flex items-center gap-3 px-3! py-2.5! sm:px-4!">
                    <span className={`inline-grid size-7 shrink-0 place-items-center rounded-full ${done
                        ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-100 text-slate-600'}`}>
                        <Icon name={done ? 'bi-check-lg' : 'bi-clock'} />
                    </span>
                    <div className="min-w-0 flex-1">
                        <p className="text-sm font-medium text-slate-900">{label}</p>
                        {people.length > 1 ? (
                            <ol className="list-inside list-decimal wrap-anywhere text-xs text-slate-600">
                                {people.map((person, index) => <li key={index}>{person}</li>)}
                            </ol>
                        ) : <p className="wrap-anywhere text-xs text-slate-600">{people[0] ?? 'Not assigned'}</p>}
                    </div>
                    <span className={`shrink-0 text-xs font-semibold ${done ? 'text-emerald-800' : 'text-slate-600'}`}>
                        {done ? 'Done' : 'Pending'}
                    </span>
                </li>;
            })}
        </ol>
    </section>;
}

function HiringDetails({ candidate, interviewers }: { candidate: Row; interviewers: string[] }) {
    return <div className="grid gap-4">
        <DetailsList row={candidate} fields={{ stId: 'Track number', hmName: 'Hiring manager',
            hrName: 'Posted by', docuName: 'Document staff' }} />
        <div className="grid gap-3 sm:grid-cols-2">
            <HiringRoster label="Interviewers" value={candidate.interViewers} names={interviewers} />
            <HiringRoster label="Offer approvers" value={candidate.offerApprovers} />
        </div>
    </div>;
}

function rosterNames(value: Row[string], names?: string[]) {
    // The database can return HTML line breaks or concatenate numbered assignments.
    return names?.length ? names : String(value ?? '')
        .split(/<br\b[^>]*>|<\/(?:li|p|div)>|\r?\n|(?=#\s*\d+\s*-)/i)
        .map(display)
        .filter(person => person !== '—');
}

function HiringRoster({ label, value, names }: { label: string; value: Row[string]; names?: string[] }) {
    const people = rosterNames(value, names);
    return <section className="min-w-0 rounded-lg border border-slate-200">
        <h3 className="rounded-t-lg border-b border-slate-200 bg-slate-50 px-4! py-2! text-sm font-semibold text-slate-700">{label}</h3>
        {people.length ? <ul className="divide-y divide-slate-100">
            {people.map((person, index) => <li key={index} className="wrap-anywhere px-4! py-2.5! text-sm">{person}</li>)}
        </ul> : <p className="px-4! py-2.5! text-sm text-slate-500">Not assigned</p>}
    </section>;
}

function DetailsList({ row, fields }: { row: Row; fields: Record<string, string> }) {
    return <dl className="grid gap-x-5 gap-y-4 rounded-lg border border-slate-200 bg-slate-50/60 p-4! sm:grid-cols-2">
        {Object.entries(fields).map(([key, label]) => <div key={key} className="grid min-w-0 content-start gap-1">
            <dt className="text-xs font-medium text-slate-600">{label}</dt>
            <dd className="wrap-anywhere text-sm text-slate-900">{display(row[key])}</dd>
        </div>)}
    </dl>;
}

function CandidateProfile({ data }: { data: Detail }) {
    const [tab, setTab] = useState(0);
    return <Tabs label="Profile sections" labels={['Personal information', 'Work experience', 'Licenses & certificates', 'Skills']}
        selected={tab} onSelect={setTab}>
        {tab === 0 && <DetailsList row={data.profile} fields={{ email: 'Email', phone: 'Phone', currentLocation: 'Current location',
            address: 'Address', dob: 'Date of birth', gender: 'Gender', profileLink: 'Profile link', remarks: 'Remarks' }} />}
        {tab === 1 && <Table columns={{ company: 'Company', position: 'Position', responsibilities: 'Responsibilities', from: 'From', to: 'To' }}
            rows={data.experience} />}
        {tab === 2 && <Table columns={{ title: 'Title', org: 'Issuing organization', dateEarned: 'Date earned', dateExpiry: 'Expiry date' }}
            rows={data.credentials} />}
        {tab === 3 && <Table columns={{ skill: 'Skill' }} rows={data.skills.map(skill => ({ skill }))} />}
    </Tabs>;
}
