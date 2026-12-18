import { SearchableSelect } from '../shared/SearchableSelect';
import { useEffect, useState } from 'react';
import { api, errorMessage, type Columns, type EmailResult, type Mode, type Row, useApi, withEmailWarning } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, Table, Tabs } from '../shared/components';

type Option = { value: string; label: string; prompt?: string };
type Catalog = { positions: Option[]; workModes: Option[]; recruiters: Option[]; specialists: Option[];
    justifications: Option[]; specialManagers: Option[] };
type Mapping = { department: string; employment: Option[]; locations: (Option & { level?: string })[]; managers: Option[] };
type Approval = { routes: Option[]; warning: string; center: string; band: Row | null;
    approvers: { orderNo: string; identityCode: string | number; name: string }[] };

const endpoint = 'requisition';
const fieldClass = 'rbp-field w-full px-3! py-2!';
const labelClass = 'grid min-w-0 gap-1.5 text-sm font-medium';

function Dropdown({ label, options, value, onChange }: {
    label: string; options: Option[]; value: string; onChange: (value: string) => void;
}) {
    return <label className={labelClass}>{label}
        <SearchableSelect className={fieldClass} required value={value} onChange={event => onChange(event.target.value)}>
            <option value="">Select {label.toLowerCase()}</option>
            {options.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
        </SearchableSelect>
    </label>;
}

function RequisitionForm({ csrf, mode, onClose, onSaved }: { csrf: string; mode: Mode; onClose: () => void; onSaved: (message: string) => void }) {
    const { data: catalog, error } = useApi<Catalog>(endpoint, {});
    const [position, setPosition] = useState('');
    const [selection, setSelection] = useState<{ key: string; mapping?: Mapping; error?: string }>();
    useEffect(() => {
        if (!position) return;
        const controller = new AbortController();
        api<Mapping>(endpoint, { view: 'position', position }, undefined, controller.signal)
            .then(mapping => setSelection({ key: position, mapping }))
            .catch(failure => {
                if (!controller.signal.aborted) setSelection({ key: position, error: errorMessage(failure) });
            });
        return () => controller.abort();
    }, [position]);
    if (error) return <Notice error>{error}</Notice>;
    if (!catalog) return <Notice>Loading requisition optionsÃ¢â‚¬Â¦</Notice>;
    const active = selection?.key === position ? selection : undefined;
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">Add Requisition</h2>
            <Action action="back" onClick={onClose} />
        </div>
        {catalog.positions.length
            ? <Dropdown label="Position" options={catalog.positions} value={position} onChange={code => { setSelection(undefined); setPosition(code); }} />
            : <Notice>{mode === 'integrated'
                ? 'No positions are available from Payfactor Admin.'
                : 'No active job titles are available.'}</Notice>}
        {position && !active && <Notice>Validating positionÃ¢â‚¬Â¦</Notice>}
        {active?.error && <Notice error>{active.error}</Notice>}
        {active?.mapping && <RequisitionDetails key={position} {...{ catalog, position, csrf, mode, onClose, onSaved }} mapping={active.mapping} />}
    </>;
}

function RequisitionDetails({ catalog, mapping, position, csrf, mode, onClose, onSaved }: {
    catalog: Catalog; mapping: Mapping; position: string; csrf: string; mode: Mode; onClose: () => void; onSaved: (message: string) => void;
}) {
    const integrated = mode === 'integrated';
    const [fields, setFields] = useState({ employment: '',
        location: integrated && mapping.locations.length === 1 ? mapping.locations[0].value : '',
        workMode: '', manager: '', specialist: '', salary: '', count: '1', justification: '', expectation: '',
        route: '', specialApprover: '' });
    const [recruiters, setRecruiters] = useState<string[]>([]);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const params = { view: 'approval', position, employment: fields.employment, location: fields.location };
    const { data: approval, error: previewError } = useApi<Approval | null>(endpoint, params);
    const { data: routeDetail, error: routeError } = useApi<Approval | null>(endpoint, {
        ...params, employment: fields.route ? fields.employment : '', route: fields.route,
    });
    const approvers = fields.route ? routeDetail?.approvers : undefined;
    const prompt = catalog.justifications.find(option => option.value === fields.justification)?.prompt;
    const positionLevel = mapping.locations.find(location => location.value === fields.location)?.level;
    const change = (name: keyof typeof fields) => (value: string) => {
        setFields(current => ({ ...current, [name]: value,
            ...(['employment', 'location'].includes(name) ? { route: '' } : {}),
            ...(['employment', 'location', 'route'].includes(name) ? { specialApprover: '' } : {}) }));
    };
    const salary = Number(fields.salary);
    const belowBand = !!approval?.band && salary > 0 && salary < Number(approval.band.min);
    const aboveMid = approval?.band?.mid != null && salary > Number(approval.band.mid);
    const aboveMax = approval?.band?.max != null && salary > Number(approval.band.max);
    const needsSpecialApprover = aboveMid || aboveMax;
    const specialManagers = catalog.specialManagers.filter(manager =>
        !approvers?.some(approver => String(approver.identityCode) === manager.value));
    const specialApprover = needsSpecialApprover
        ? specialManagers.find(manager => manager.value === fields.specialApprover) : undefined;
    const bandAmounts = ([['min', 'Minimum'], ['mid', 'Midpoint'], ['max', 'Maximum']] as const)
        .filter(([key]) => !integrated || approval?.band?.[key] != null);
    const money = (value: Row[string] | undefined) => value == null ? 'â€”' : new Intl.NumberFormat().format(Number(value));
    async function save() {
        setBusy(true);
        setError('');
        try {
            const result = await api<EmailResult>(endpoint, {}, {
                csrf, body: { position, ...fields, specialApprover: specialApprover?.value ?? '', recruiters },
            });
            onSaved(withEmailWarning('Requisition submitted for approval.', result));
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <form className="mt-4! grid gap-5" onSubmit={event => { event.preventDefault(); setConfirm(true); }}>
        <section className="grid gap-4 rounded-xl border border-slate-200 bg-white p-4! md:grid-cols-2">
        <h3 className="font-semibold text-pfcolor md:col-span-2">Position details</h3>
        <label className={labelClass}>{integrated ? 'Department' : 'Job family'}
            <input className={fieldClass} readOnly value={mapping.department} />
        </label>
        {integrated && <Dropdown label="Cost center" options={mapping.locations}
            value={fields.location} onChange={change('location')} />}
        {integrated && positionLevel && <label className={labelClass}>Position level
            <input className={fieldClass} readOnly value={positionLevel} />
        </label>}
        <Dropdown label="Employment type" options={mapping.employment} value={fields.employment} onChange={change('employment')} />
        <Dropdown label="Work mode" options={catalog.workModes} value={fields.workMode} onChange={change('workMode')} />
        {!integrated && <Dropdown label="Location" options={mapping.locations}
            value={fields.location} onChange={change('location')} />}
        <Dropdown label="Hiring manager" options={mapping.managers} value={fields.manager} onChange={change('manager')} />
        <Dropdown label="Document specialist" options={catalog.specialists} value={fields.specialist} onChange={change('specialist')} />
        <label className={labelClass}>Number of openings<input className={fieldClass} type="number" required min="1"
            value={fields.count} onChange={event => change('count')(event.target.value)} /></label>
        {!catalog.specialists.length && <Notice>No active users have the Document Specialist role.</Notice>}
        </section>
        <section className="grid gap-4 rounded-xl border border-slate-200 bg-white p-4! md:grid-cols-2">
        <h3 className="font-semibold text-pfcolor md:col-span-2">Hiring team and justification</h3>
        <fieldset className="grid gap-2 md:col-span-2">
            <legend className="mb-2! text-sm font-semibold">Recruiters</legend>
            {!catalog.recruiters.length && <Notice>No recruiters are available.</Notice>}
            {catalog.recruiters.map(option => <label key={option.value} className="flex items-center gap-2 text-sm">
                <input type="checkbox" checked={recruiters.includes(option.value)} onChange={event => {
                    const checked = event.target.checked;
                    setRecruiters(current => checked ? [...current, option.value] : current.filter(value => value !== option.value));
                }} />{option.label}
            </label>)}
        </fieldset>
        <Dropdown label="Justification" options={catalog.justifications} value={fields.justification} onChange={change('justification')} />
        {prompt && <label className={labelClass}>Approval expectations
            <textarea className={fieldClass} required value={fields.expectation} placeholder={prompt}
                onChange={event => change('expectation')(event.target.value)} />
        </label>}
        </section>
        <section className="grid gap-4 rounded-xl border border-slate-200 bg-white p-4!">
            <h3 className="font-semibold text-pfcolor">Compensation and approval</h3>
            {(!fields.employment || !fields.location) && <Notice>{integrated
                ? 'Select an employment type and cost center to see the assigned salary band and approval routes.'
                : 'Select an employment type and location to see the salary band and approval routes.'}</Notice>}
            {previewError && <Notice error>{previewError}</Notice>}
            {approval?.band ? <div className="rounded-lg border border-sky-100 bg-sky-50 p-3!">
                <p className="mb-2! text-sm font-semibold text-pfcolor">{approval.band.name}</p>
                <dl className="grid grid-cols-3 gap-2">
                    {bandAmounts.map(([amount, label]) => <div key={amount}>
                        <dt className="text-xs text-slate-600">{label}</dt>
                        <dd className="font-semibold tabular-nums">{money(approval.band?.[amount])}</dd>
                    </div>)}
                </dl>
            </div> : approval && !integrated && <Notice>No salary band is mapped to this employment type and location.</Notice>}
        <label className={labelClass}>Salary offer<input className={fieldClass} type="number" required min="0.01" step="0.01"
            value={fields.salary} onChange={event => change('salary')(event.target.value)} /></label>

            {belowBand && <Notice error>The salary offer is below the band minimum.</Notice>}
            {(aboveMid || aboveMax) && <Notice>{aboveMax
                ? `The offer exceeds the band maximum. Review the approval route for an additional approver.`
                : 'The offer exceeds the band midpoint. Review the approval route for an additional approver.'}</Notice>}
            {approval?.warning && <Notice error>{approval.warning}</Notice>}
            {approval && approval.routes.length > 0 && <Dropdown label="Approval route" options={approval.routes} value={fields.route}
                onChange={change('route')} />}
            {approval && !approval.routes.length && <Notice>No active approval route covers this department and cost center ({approval.center || 'unmapped'}).</Notice>}
            {routeError && <Notice error>{routeError}</Notice>}
            {fields.route && (approvers?.length ?
                <ol className="grid list-decimal gap-1 ps-5! text-sm">{approvers.map(approver =>
                    <li key={approver.orderNo} value={Number(approver.orderNo)}>{approver.name}</li>)}
                    {specialApprover && <li>{specialApprover.label} (Special approver)</li>}
                </ol> :
                approvers && <Notice>No approvers are assigned to this route.</Notice>)}
            {needsSpecialApprover && <Dropdown label="Special approver" options={specialManagers}
                value={specialApprover?.value ?? ''} onChange={change('specialApprover')} />}
            {needsSpecialApprover && !specialManagers.length && <Notice error>No additional managers are available for this route.</Notice>}
        </section>
        <div className="md:col-span-2"><FormActions>
            <Action action="cancel" onClick={onClose} />
            <Action action="save" label="Submit for approval" submit disabled={!approvers?.length || !recruiters.length
                || belowBand || !!approval?.warning || (needsSpecialApprover && !specialApprover)} />
        </FormActions></div>
        {confirm && <Confirm title="Submit requisition for approval?" onCancel={() => { setConfirm(false); setError(''); }}
            onSave={save} busy={busy} error={error} />}
    </form>;
}


type RequisitionTable = { label: string; columns: Columns; rows: Row[]; };

export function RequisitionWorkspace({ csrf, search, mode }: { csrf: string; search: string; mode: Mode }) {
    const params = new URLSearchParams(search);
    const [tab, setTab] = useState(params.get('tab') === 'approval' ? 1 : 0);
    const [adding, setAdding] = useState(false);
    const [message, setMessage] = useState('');
    const [revision, setRevision] = useState(0);
    const [viewing, setViewing] = useState(params.get('request') ?? '');
    const [viewingCandidates, setViewingCandidates] = useState('');
    const [selected, setSelected] = useState<{ id: string; row: Row; columns: Columns }>();
    const [reopening, setReopening] = useState('');
    const [reopenBusy, setReopenBusy] = useState(false);
    const [reopenError, setReopenError] = useState('');
    const { data, error } = useApi<{ tabs: RequisitionTable[] }>(endpoint, { view: 'list' }, revision);
    function complete(notice: string) {
        setAdding(false);
        setSelected(undefined);
        setMessage(notice);
        setRevision(current => current + 1);
        window.dispatchEvent(new Event('rbp-requisition-changed'));
    }
    async function reopen() {
        setReopenBusy(true);
        setReopenError('');
        try {
            await api(endpoint, {}, { csrf, body: { operation: 'reopen', id: reopening } });
            setReopening('');
            setTab(0);
            complete('Requisition reopened with one additional opening.');
        } catch (failure) {
            setReopenError(errorMessage(failure));
        } finally {
            setReopenBusy(false);
        }
    }
    if (adding) return <RequisitionForm csrf={csrf} mode={mode} onClose={() => setAdding(false)}
        onSaved={complete} />;
    if (viewing) return <RequisitionRequestDetails id={viewing} mode={mode} csrf={csrf} onBack={() => setViewing('')}
        onCancelled={() => { setViewing(''); complete('Requisition cancelled.'); }} />;
    if (viewingCandidates) return <RequisitionCandidates id={viewingCandidates} onBack={() => setViewingCandidates('')} />;
    if (selected) return <ApprovalDecision {...selected} csrf={csrf} onBack={() => setSelected(undefined)}
        onSaved={complete} />;
    const active = data?.tabs[tab];
    const add = <Action action="add" label="Add Requisition" onClick={() => { setMessage(''); setAdding(true); }} />;
    return <>
        {message && <Notice>{message}</Notice>}
        {error ? <><Notice error>{error}</Notice><FormActions>{add}</FormActions></> : !active || !data ? <Notice>Loading requisitionsÃ¢â‚¬Â¦</Notice> :
            <Tabs labels={data.tabs.map(table => table.label)} selected={tab} onSelect={setTab}>
                <Table key={active.label} columns={active.columns} rows={active.rows} summary={active.label}
                    action={tab === 0 ? add : undefined}
                    rowAction={tab === 1 ? row => {
                        if (Number(row.statusCode) !== 0) return null;
                        return <Action disabled={row.canRespond !== true} action="save" label="Review" onClick={() => {
                            setMessage('');
                            setSelected({ id: String(row.id), row, columns: active.columns });
                        }} />;
                    } : active.label === 'Done' ? row => <div className="flex flex-wrap justify-end gap-2">
                        <Action action="view" label="View candidates" onClick={() => setViewingCandidates(String(row.system_date))} />
                        <Action action="save" label="Reopen" onClick={() => {
                            setReopenError('');
                            setReopening(String(row.system_date));
                        }} />
                    </div> : row => <button type="button" className="rbp-field px-3! py-2! font-medium text-pfcolor"
                        disabled={!row.system_date} onClick={() => setViewing(String(row.system_date))}>View request</button>} />
            </Tabs>}
        {reopening && <Confirm title="Reopen this requisition?" warning="Reopening adds one hiring opening."
            onCancel={() => setReopening('')} onSave={reopen} busy={reopenBusy} error={reopenError} />}
    </>;
}

function RequisitionCandidates({ id, onBack }: { id: string; onBack: () => void }) {
    const { data, error } = useApi<{ position: string; rows: Row[] }>(endpoint, { view: 'candidates', id });
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <div>
                <h2 className="font-semibold text-pfcolor">Requisition candidates</h2>
                {data && <p className="text-sm text-slate-600">{data.position}</p>}
            </div>
            <Action action="back" onClick={onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : data ? <Table rows={data.rows}
            columns={{ candidate: 'Candidate', status: 'Status', hiredAt: 'Hired on', hiredBy: 'Marked hired by' }} />
            : <Notice>Loading candidates…</Notice>}
    </>;
}

const approvalHistoryColumns = { orderNo: 'Step', fullname: 'Approver', decision: 'Decision',
    dateResponse: 'Response date', userMsg: 'Remarks' };

function RequisitionRequestDetails({ id, mode, csrf, onBack, onCancelled }: {
    id: string; mode: Mode; csrf: string; onBack: () => void; onCancelled: () => void;
}) {
    const { data, error } = useApi<{ request: Row; approvals: Row[]; canCancel: boolean }>(endpoint, { view: 'request', id });
    const [tab, setTab] = useState(0);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const scopeFields = mode === 'integrated' ? { costName: 'Cost center', positionLevel: 'Position level' } : { location: 'Location' };
    const fields = { departmentName: 'Department', ...scopeFields, requestDate: 'Requested date',
        status: 'Status', salaryOffer: 'Salary offer', maxCount: 'Number of openings', postedName: 'Requested by',
        hiringManager: 'Hiring manager', owners: 'Recruiters', specialist: 'Document specialist',
        approvalCode: 'Approval route', approvers: 'Assigned approvers', expectation: 'Approval expectations' };

    async function cancel() {
        setBusy(true);
        setFailure('');
        try {
            await api(endpoint, {}, { csrf, body: { operation: 'cancel', id } });
            onCancelled();
        } catch (error) {
            setFailure(errorMessage(error));
        } finally {
            setBusy(false);
        }
    }

    return <>
        <header className="mb-4! flex flex-wrap items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">{data ? display(data.request.position) : 'Requisition request'}</h2>
            <div className="flex flex-wrap gap-2">
                {data?.canCancel && <Action action="cancel" label="Cancel requisition" onClick={() => {
                    setFailure('');
                    setConfirm(true);
                }} />}
                <Action action="back" onClick={onBack} disabled={busy} />
            </div>
        </header>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading request details…</Notice> :
            <Tabs labels={['Request information', 'Approval history']} selected={tab} onSelect={setTab}>
                {tab === 0 ? <dl className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {Object.entries(fields).map(([key, label]) =>
                        <div key={key} className="rounded-lg border border-slate-200 bg-slate-50 p-3!">
                            <dt className="text-xs font-medium text-slate-600">{label}</dt>
                            <dd className="mt-1! break-words text-sm">{display(data.request[key])}</dd>
                        </div>)}
                </dl> : <Table columns={approvalHistoryColumns} rows={data.approvals} />}
            </Tabs>}
        {confirm && <Confirm title="Cancel this requisition?" onCancel={() => setConfirm(false)}
            onSave={cancel} busy={busy} error={failure} />}
    </>;
}

function ApprovalDecision({ id, row, columns, csrf, onBack, onSaved }: {
    id: string; row: Row; columns: Columns; csrf: string; onBack: () => void; onSaved: (message: string) => void;
}) {
    const { data, error: loadError } = useApi<{ request: Row; canRespond: boolean; approvals: Row[] }>(endpoint, { view: 'decision', id });
    const [response, setResponse] = useState<1 | 2>();
    const [comment, setComment] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    async function save() {
        setBusy(true);
        setError('');
        try {
            const result = await api<EmailResult>(endpoint, {}, { csrf, body: { operation: 'decision', id, response, comment } });
            onSaved(withEmailWarning('Approval decision saved.', result));
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">Requisition approval</h2><Action action="back" onClick={onBack} />
        </div>
        <dl className="mb-4! grid gap-3 sm:grid-cols-2">{Object.entries({
            ...columns, salaryOffer: 'Salary offer', maxCount: 'Head count', createdBy: 'Requested by',
        }).map(([field, label]) =>
            <div key={field}><dt className="text-sm text-slate-600">{label}</dt>
                <dd>{display(data?.request[field] ?? row[field])}</dd></div>)}</dl>
        {data && <section className="mb-5! rounded-xl border border-slate-200 bg-white p-4!" aria-label="Approver remarks">
            <Table summary="Approval history" columns={approvalHistoryColumns} rows={data.approvals} />
        </section>}
        {loadError ? <Notice error>{loadError}</Notice> : !data ? <Notice>Loading approval detailsÃ¢â‚¬Â¦</Notice> :
            data.canRespond ? <>
                <label className={labelClass}>Comment<textarea className={fieldClass} value={comment}
                    onChange={event => setComment(event.target.value)} maxLength={4000} /></label>
                <FormActions>
                    <Action action="cancel" onClick={onBack} />
                    <Action action="save" label="Approve" onClick={() => setResponse(1)} />
                    <Action action="delete" label="Reject" onClick={() => setResponse(2)} />
                </FormActions>
            </> : <Notice>This requisition is no longer awaiting your decision.</Notice>}
        {response && <Confirm title={response === 1 ? 'Approve this requisition?' : 'Reject this requisition?'}
            onCancel={() => { setError(''); setResponse(undefined); }} onSave={save} busy={busy} error={error} />}
    </>;
}
