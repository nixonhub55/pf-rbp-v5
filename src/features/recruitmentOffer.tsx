import { SearchableSelect } from '../shared/SearchableSelect';
import { DocumentEditor } from '../shared/DocumentEditor';
import { DocumentPreview, TemplateGallery, type DocumentFormat } from '../shared/TemplateGallery';
import { useState } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { api, errorMessage, type EmailResult, type Row, useApi, withEmailWarning } from '../app/api';
import { Action, Confirm, display, FormActions, Icon, Notice, Table, Tabs } from '../shared/components';

type CounterDraft = { templateId: string; remarks: string; documentHtml: string };
type OutcomeDraft = { remarks: string; file?: File };
type CounterAction = { operation: 'decline-counteroffers' } | { operation: 'return-for-revision'; counterId: string };
type OfferDetails = {
    candidate: Row; version?: string; basePay?: number | string; frequency?: string[];
    earnings?: { earningCode: string; earningName: string }[]; routes?: { code: string; rule: string; aprvrs?: string }[];
    history?: Row[];
    offer?: Row; approvers?: Row[]; canRecordOutcome?: boolean; canAccept?: boolean; approvalsResolved?: boolean; hasPendingCounter?: boolean; counters?: Row[];
    benefits?: string[]; templates?: DocumentFormat[];
};
const endpoint = 'offer';
const labelClass = 'grid gap-1.5 text-sm font-medium';
const inputClass = 'rbp-field w-full px-3! py-2!';
const offerFields = { basicPay: 'Base pay', allowance: 'Allowance', vrblCommsn: 'Commission',
    startDate: 'Start date', payFreq: 'Pay frequency', currency: 'Currency' };
const historyColumns = { versionCode: 'Version', ...offerFields, remarks: 'Remarks' };

export function RecruitmentOffer({ route, csrf }: { route: string; csrf: string }) {
    const [selectedId, setSelectedId] = useState('');
    const [searchParams, setSearchParams] = useSearchParams();
    const outcome = route === 'finalselectionofferLogAndOutcome';
    const id = outcome ? searchParams.get('candidate') ?? '' : selectedId;
    const setId = (candidate: string) => {
        if (!outcome) {
            setSelectedId(candidate);
            return;
        }
        setSearchParams(current => {
            if (candidate) current.set('candidate', candidate);
            else current.delete('candidate');
            return current;
        }, { replace: true });
    };
    const [revision, setRevision] = useState(0);
    const [notice, setNotice] = useState('');
    const { data, error } = useApi<{ rows: Row[] }>(endpoint, { route }, revision);
    if (id) return <OfferDetail key={id} {...{ route, csrf, id, revision, notice }} onBack={() => setId('')} onSaved={(message, keepOpen) => {
        if (!keepOpen) setId('');
        setNotice(message);
        setRevision(current => current + 1);
    }} />;
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading offer queue…</Notice>;
    const build = route === 'finalselectionofferofferPackageBulider';
    const approval = route === 'finalselectionofferaApproval';
    const candidateColumns = { fullname: 'Candidate', jobTitle: 'Position', source: 'Source', scoreCard: 'Scorecard', recruiter: 'Recruiter' };
    const open = (row: Row) => { setNotice(''); setId(String(row.stId)); };
    return <>
        {notice && <Notice>{notice}</Notice>}
        <Table columns={build ? { departmentName: 'Department', roleInterest: 'Role interest', fullname: 'Candidate',
            source: 'Source', salaryOffer: 'Salary offer', totalScore: 'Scorecard' } : candidateColumns}
            summary={build ? 'Pending offer packages' : approval ? 'Open a candidate to review the offer and approval route.' : 'Offers awaiting a response'}
            onRowClick={open}
            rows={data.rows} rowAction={row => <Action disabled={row.canReview !== true} action={build ? 'save' : 'view'} label={build ? 'Prepare offer' : 'Review offer'}
                onClick={() => open(row)} />} />
    </>;
}

type DetailProps = { route: string; csrf: string; id: string; onBack: () => void; onSaved: (message: string, keepOpen?: boolean) => void };
function OfferDetail(props: DetailProps & { revision: number; notice: string }) {
    const { data, error } = useApi<OfferDetails>(endpoint, { route: props.route, id: props.id }, props.revision);
    return <>
        <div className="mb-4! flex items-center justify-between">
            <div>
                <h2 className="font-semibold text-pfcolor">{data ? display(data.candidate.fullname) : 'Offer details'}</h2>
                {data && props.route !== 'finalselectionofferofferPackageBulider' &&
                    <p className="text-sm text-slate-600">{display(data.candidate.jobTitle ?? data.candidate.roleInterest)}</p>}
            </div>
            <Action action="back" onClick={props.onBack} />
        </div>
        {props.notice && <Notice>{props.notice}</Notice>}
        {error ? <Notice error>{error}</Notice> : data ? <OfferForm {...props} data={data} /> : <Notice>Loading offer…</Notice>}
    </>;
}

function OfferForm({ data, csrf, id, route, onSaved }: DetailProps & { data: OfferDetails }) {
    const navigate = useNavigate();
    const build = route === 'finalselectionofferofferPackageBulider';
    const approval = route === 'finalselectionofferaApproval';
    const [fields, setFields] = useState({ version: data.version ?? '', basePay: String(data.basePay ?? 0), allowance: '0',
        commission: '0', startDate: '', frequency: '', rule: '', remarks: '' });
    const [benefits, setBenefits] = useState<string[]>([]);
    const [tab, setTab] = useState(0);
    const [counterOpen, setCounterOpen] = useState(false);
    const [pending, setPending] = useState<{ title: string; response?: number; counter?: CounterDraft; outcome?: OutcomeDraft; counterAction?: CounterAction }>();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const set = (key: keyof typeof fields, value: string) => setFields(current => ({ ...current, [key]: value }));
    const confirm = (title: string, response?: number, outcome?: OutcomeDraft) => { setError(''); setPending({ title, response, outcome }); };
    async function save(sendApplicantEmail: boolean) {
        if (!pending || busy) return;
        setBusy(true);
        setError('');
        try {
            const file = pending.outcome?.file;
            const attachment = file ? await new Promise<string>((resolve, reject) => {
                if (file.size > 1500000 || file.type !== 'application/pdf') {
                    reject(new Error('Choose a PDF attachment up to 1.5 MB.'));
                    return;
                }
                const reader = new FileReader();
                reader.onload = () => resolve(String(reader.result));
                reader.onerror = () => reject(new Error('The attachment could not be read.'));
                reader.readAsDataURL(file);
            }) : '';
            const result = await api<EmailResult & { readyForOutcome?: boolean }>(endpoint, { route }, { csrf, body: pending.counterAction
                ? { id, ...pending.counterAction }
                : { id, ...fields, benefits, response: pending.response, terms: pending.response === 1 && !!pending.outcome, file: attachment, sendApplicantEmail,
                    remarks: pending.outcome?.remarks ?? fields.remarks, ...pending.counter } });
            window.dispatchEvent(new Event('rbp-requisition-changed'));
            if (pending.counterAction?.operation === 'decline-counteroffers') {
                setPending(undefined);
                onSaved(result.readyForOutcome
                    ? 'Pending counteroffers declined. Use Record acceptance once the candidate accepts the offer.'
                    : 'Pending counteroffers declined.', true);
            } else if (pending.outcome && pending.response === 1) {
                if (result.emailWarning) {
                    onSaved(withEmailWarning('Candidate acceptance recorded. The candidate is available in Handover.', result));
                } else {
                    navigate('/finalselectionofferhandOver');
                }
            } else {
                onSaved(withEmailWarning(pending.counterAction ? 'Offer returned for revision.' : pending.counter ? 'Counteroffer sent.'
                    : build ? 'Offer submitted for approval.'
                    : result.readyForOutcome ? 'Final approval saved. The offer creator can record candidate acceptance in Log & Outcome.'
                    : approval ? 'Offer decision saved.'
                    : 'Candidate decline recorded.', result));
            }
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <>
        {build ? <Tabs labels={['Offer package', 'Version history']} selected={tab} onSelect={setTab}>
            {tab === 1 ? <Table columns={historyColumns}
                rows={data.history ?? []} /> : <form className="grid gap-4" onSubmit={event => {
            event.preventDefault();
            confirm('Submit this offer for approval?');
        }}>
            <div className="rounded-lg border border-slate-200 bg-slate-50 p-3! text-sm">
                {display(data.candidate.roleInterest)} · {display(data.candidate.departmentName)}
            </div>
            <div className="grid gap-4 sm:grid-cols-3">
                <label className={labelClass}>Version note<input required className={inputClass} value={fields.version}
                    onChange={event => set('version', event.target.value)} /></label>
                {([['basePay', 'Base pay'], ['allowance', 'Allowance'], ['commission', 'Commission']] as const).map(([key, label]) =>
                    <label key={key} className={labelClass}>{label}<input required type="number" min="0" step="0.01"
                        className={inputClass} value={fields[key]} onChange={event => set(key, event.target.value)} /></label>)}
                <label className={labelClass}>Start date<input required type="date" className={inputClass} value={fields.startDate}
                    onChange={event => set('startDate', event.target.value)} /></label>
                <label className={labelClass}>Currency<input readOnly className={inputClass} value="PHP" /></label>
                <label className={labelClass}>Pay frequency (optional)<SearchableSelect className={inputClass} value={fields.frequency}
                    onChange={event => set('frequency', event.target.value)}>
                    <option value="">Select pay frequency</option>{data.frequency?.map(value => <option key={value}>{value}</option>)}
                </SearchableSelect></label>
                <label className={labelClass}>Approval rule<SearchableSelect required className={inputClass} value={fields.rule}
                    onChange={event => set('rule', event.target.value)}>
                    <option value="">Select approval rule</option>{data.routes?.map(rule =>
                        <option key={rule.code} value={rule.code}>{rule.rule}</option>)}
                </SearchableSelect></label>
            </div>
            {!data.routes?.length && <Notice>No approval rule is configured for this requisition’s department.</Notice>}
            {fields.rule && <div className="rounded-lg border border-slate-200 p-3! text-sm">
                <p className="font-semibold">Approval route</p>
                <p>{display(data.routes?.find(rule => rule.code === fields.rule)?.aprvrs)}</p>
            </div>}
            <fieldset className="grid gap-2">
                <legend className="mb-2! font-semibold">Benefits</legend>
                {data.earnings?.map(item => <label className="flex items-center gap-2" key={item.earningCode}>
                    <input type="checkbox" checked={benefits.includes(String(item.earningCode))} onChange={event => {
                        const code = String(item.earningCode);
                        setBenefits(event.target.checked ? [...benefits, code] : benefits.filter(value => value !== code));
                    }} />{item.earningName}
                </label>)}
            </fieldset>
            <label className={labelClass}>Remarks<textarea className={inputClass} value={fields.remarks}
                onChange={event => set('remarks', event.target.value)} /></label>
            <FormActions><Action action="save" label="Submit for approval" submit disabled={!data.routes?.length} /></FormActions>
        </form>}</Tabs> : approval ? (counterOpen ?
            <CounterOffer route={route} id={id} onBack={() => setCounterOpen(false)} onSend={counter => {
                setError('');
                setPending({ title: 'Send this counteroffer?', response: 2, counter });
            }} /> :
            <ApprovalReview data={data} tab={tab} onSelect={setTab} onApprove={() => confirm('Approve this offer?', 1)}
                onReject={() => confirm('Reject this offer?', 0)} onCounter={() => setCounterOpen(true)} />) :
            <OutcomeReview data={data} route={route} id={id} onRecord={(response, draft) => {
                confirm(response === 1 ? 'Did the candidate accept the offer terms?' : 'Record that the candidate declined this offer?', response, draft);
            }} onCounterAction={counterAction => {
                setError('');
                setPending({ title: counterAction.operation === 'decline-counteroffers'
                    ? 'Decline all pending counteroffers?'
                    : 'Return this offer for revision?', counterAction });
            }} />}
        {pending && <Confirm title={pending.title} onCancel={() => setPending(undefined)} onSave={save} busy={busy} error={error}
            email={pending.outcome ? 'Confirming will email the recorded offer response to the applicant.' : undefined} />}
    </>;
}

function decisionLabel(row: Row) {
    return row.responseCode == null || row.responseCode === '' ? 'Pending'
        : ['Rejected', 'Approved', 'Countered'][Number(row.responseCode)] ?? 'Recorded';
}

function OutcomeReview({ data, route, id, onRecord, onCounterAction }: {
    data: OfferDetails; route: string; id: string;
    onRecord: (response: 1 | 2, draft: OutcomeDraft) => void; onCounterAction: (action: CounterAction) => void;
}) {
    const canRecord = data.canRecordOutcome === true;
    const counters = (data.counters ?? []).filter(counter => String(counter.status) === '1');
    const currentCounter = data.counters?.find(counter => String(counter.packageStatus) === '1' && counter.id != null);
    const activityLabels = canRecord ? ['Accept', 'Counteroffers'] : ['Counteroffers'];
    const [activityTab, setActivityTab] = useState(canRecord && counters.length > 0 ? 1 : 0);
    const [summaryTab, setSummaryTab] = useState(0);
    const [counterId, setCounterId] = useState('');
    const [recordingDecline, setRecordingDecline] = useState(false);
    const showCounters = activityLabels[activityTab] === 'Counteroffers';
    const selectedCounter = counters.find(counter => String(counter.id) === counterId);
    const panel = 'min-w-0 rounded-xl border border-slate-200 bg-white p-4!';
    return <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
        <section className={panel}>
            <h3 className="mb-3! font-semibold text-pfcolor">Response and counteroffers</h3>
            {!canRecord && <Notice>The offer creator or a member of the hiring department can record the response.</Notice>}
            <Tabs label="Offer outcome activity" labels={activityLabels}
                selected={activityTab} onSelect={index => { setActivityTab(index); setCounterId(''); }}>
                {canRecord && <div hidden={showCounters}>
                    <div hidden={recordingDecline}>
                        {data.canAccept === true ? <OfferResponseForm response={1} onRecord={onRecord} /> :
                            <Notice>{data.hasPendingCounter ? 'Decline the pending counteroffers in the Counteroffers tab before accepting.'
                                : 'Resolve the current offer’s approval decisions before recording acceptance.'}</Notice>}
                        <FormActions>
                            {data.approvalsResolved === false && !data.hasPendingCounter && currentCounter &&
                                <Action action="edit" label="Return offer for revision" onClick={() => onCounterAction({
                                    operation: 'return-for-revision', counterId: String(currentCounter.id),
                                })} />}
                            <Action action="edit" label="Candidate declined the offer" onClick={() => setRecordingDecline(true)} />
                        </FormActions>
                    </div>
                    {recordingDecline && <OfferResponseForm response={2} onRecord={onRecord} onCancel={() => setRecordingDecline(false)} />}
                </div>}
                {showCounters && (counters.length === 0 ? <Notice>No counteroffers here.</Notice> : selectedCounter ?
                    <CounterofferDocument key={counterId} {...{ route, id, counterId }}
                        onBack={() => setCounterId('')}
                        onReturn={canRecord && String(selectedCounter.packageStatus) === '1'
                            ? () => onCounterAction({ counterId, operation: 'return-for-revision' }) : undefined} /> :
                    <Table columns={{ versionCode: 'Offer version', remarks: 'Remarks', fullName: 'Requested by',
                        timeAgo: 'Requested', statusName: 'Status' }}
                        rows={counters} rowAction={row => row.id != null && <Action action="view" label="View counteroffer"
                            onClick={() => setCounterId(String(row.id))} />} />)}
                {showCounters && !selectedCounter && canRecord && data.hasPendingCounter && <FormActions>
                    <Action action="delete" label="Decline pending counteroffers"
                        onClick={() => onCounterAction({ operation: 'decline-counteroffers' })} />
                </FormActions>}
            </Tabs>
        </section>
        <section className={panel}>
            <h3 className="mb-3! font-semibold text-pfcolor">Outcome summary</h3>
            <Tabs label="Offer outcome summary" labels={['Approvals', 'Offer package', 'Document history']}
                selected={summaryTab} onSelect={setSummaryTab}>
                {summaryTab === 0 && <Table columns={{ apprvrPosition: 'Position', approverFullname: 'Approver', decision: 'Decision' }}
                    rows={(data.approvers ?? []).map(row => ({ ...row, decision: decisionLabel(row) }))} />}
                {summaryTab === 1 && <dl className="grid gap-3 sm:grid-cols-2">
                    {Object.entries(historyColumns).map(([key, label]) => <div key={key} className="min-w-0">
                        <dt className="text-xs font-medium text-slate-600">{label}</dt>
                        <dd className="wrap-anywhere text-sm font-semibold">{display(data.offer?.[key])}</dd>
                    </div>)}
                </dl>}
                {summaryTab === 2 && <Table columns={historyColumns} rows={[...(data.offer ? [data.offer] : []), ...data.history ?? []]} />}
            </Tabs>
        </section>
    </div>;
}

function OfferResponseForm({ response, onRecord, onCancel }: {
    response: 1 | 2; onRecord: (response: 1 | 2, draft: OutcomeDraft) => void; onCancel?: () => void;
}) {
    const [remarks, setRemarks] = useState('');
    const [file, setFile] = useState<File>();
    const accepting = response === 1;
    return <div className="grid gap-3">
        <label className={labelClass}>{accepting ? 'Acceptance remarks' : 'Reason for declining'}
            <textarea className={inputClass} maxLength={4000} value={remarks} onChange={event => setRemarks(event.target.value)} />
        </label>
        <label className={labelClass}>{accepting ? 'Signed offer (PDF, optional)' : 'Attachment (PDF, optional)'}
            <input type="file" accept="application/pdf,.pdf" onChange={event => setFile(event.target.files?.[0])} />
        </label>
        <FormActions>
            {onCancel && <Action action="cancel" onClick={onCancel} />}
            <Action action={accepting ? 'save' : 'delete'} label={accepting ? 'Record acceptance' : 'Record candidate decline'}
                onClick={() => onRecord(response, { remarks, file })} />
        </FormActions>
    </div>;
}

function CounterofferDocument({ route, id, counterId, onBack, onReturn }: {
    route: string; id: string; counterId: string; onBack: () => void; onReturn?: () => void;
}) {
    const { data, error } = useApi<{ html: string }>(endpoint, { route, id, counterId });
    return <div className="grid gap-3">
        <div className="flex flex-wrap items-center justify-between gap-2">
            <h4 className="font-semibold">Counteroffer document</h4>
            <Action action="back" label="Back to counteroffers" onClick={onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading counteroffer…</Notice> :
            data.html ? <DocumentPreview title="Counteroffer document" html={data.html} /> : <Notice>No document is available.</Notice>}
        {data && onReturn && <FormActions>
            <Action action="edit" label="Return offer for revision" onClick={onReturn} />
        </FormActions>}
    </div>;
}

function ApprovalReview({ data, tab, onSelect, onApprove, onReject, onCounter }: {
    data: OfferDetails; tab: number; onSelect: (tab: number) => void;
    onApprove: () => void; onReject: () => void; onCounter: () => void;
}) {
    const approvers = data.approvers ?? [];
    const panel = 'min-w-0 rounded-xl border border-slate-200 bg-white p-4!';
    return <div className="grid gap-4 xl:grid-cols-[minmax(0,2fr)_minmax(0,3fr)]">
        <div className="grid min-w-0 content-start gap-4">
            <section className={panel}>
                <h3 className="font-semibold text-pfcolor">Routing summary</h3>
                <p className="text-sm text-slate-600">Matched by approval matrix</p>
                <ol className="mt-3! grid gap-2">
                    {approvers.map((row, index) => <li key={index} className="flex items-center gap-3 rounded-lg bg-slate-50 p-3!">
                        <span className="text-pfcolor"><Icon name="bi-person-check" /></span>
                        <div className="min-w-0 wrap-anywhere">
                            <p className="text-sm font-semibold">{display(row.apprvrPosition)}</p>
                            <p className="text-sm text-slate-600">{display(row.approverFullname)}</p>
                        </div>
                    </li>)}
                </ol>
            </section>
            <section className={panel}>
                <h3 className="mb-3! font-semibold text-pfcolor">Approver decisions</h3>
                <ul className="grid gap-2">
                    {approvers.map((row, index) => {
                        const status = row.canRespond === true ? 'Pending your review' : decisionLabel(row);
                        return <li key={index} className="rounded-lg border border-slate-200 p-3!">
                            <div className="flex flex-wrap items-start justify-between gap-2">
                                <p className="min-w-0 wrap-anywhere text-sm font-semibold">{display(row.approverFullname)}</p>
                                <span className="rounded-full bg-slate-100 px-2! py-1! text-xs font-medium text-slate-700">{status}</span>
                            </div>
                            {row.canRespond === true && <FormActions>
                                <Action action="edit" label="Counter" onClick={onCounter} />
                                <Action action="save" label="Approve" onClick={onApprove} />
                                <Action action="delete" label="Reject" onClick={onReject} />
                            </FormActions>}
                        </li>;
                    })}
                </ul>
            </section>
        </div>
        <section className={panel}>
            <Tabs label="Offer review sections" labels={['Offer package', 'Document history']} selected={tab} onSelect={onSelect}>
                {tab === 1 ? <Table columns={historyColumns} rows={data.history ?? []} /> : <div className="grid gap-4">
                    <dl className="grid gap-3 rounded-lg bg-slate-50 p-3! sm:grid-cols-2">
                        {Object.entries({ versionCode: 'Version note', ...offerFields }).map(([key, label]) =>
                            <div key={key} className="min-w-0">
                                <dt className="text-xs font-medium text-slate-600">{label}</dt>
                                <dd className="wrap-anywhere text-sm font-semibold">{display(data.offer?.[key])}</dd>
                            </div>)}
                    </dl>
                    <div>
                        <h3 className="mb-2! text-sm font-semibold">Benefits</h3>
                        {data.benefits?.length ? <ul className="flex flex-wrap gap-2">
                            {data.benefits.map((benefit, index) => <li key={index}
                                className="rounded-md bg-slate-100 px-2! py-1! text-sm">{benefit}</li>)}
                        </ul> : <p className="text-sm text-slate-600">No benefits selected.</p>}
                    </div>
                    <div>
                        <h3 className="mb-1! text-sm font-semibold">Remarks</h3>
                        <p className="wrap-anywhere whitespace-pre-line text-sm text-slate-700">{display(data.offer?.remarks)}</p>
                    </div>
                </div>}
            </Tabs>
        </section>
    </div>;
}

function CounterOffer({ route, id, onBack, onSend }: {
    route: string; id: string; onBack: () => void; onSend: (counter: CounterDraft) => void;
}) {
    const { data, error } = useApi<OfferDetails>(endpoint, { route, id, counter: '1' });
    const [templateId, setTemplateId] = useState('');
    const [choosingTemplate, setChoosingTemplate] = useState(true);
    const [editedHtml, setEditedHtml] = useState<string>();
    const [remarks, setRemarks] = useState('');
    const template = data?.templates?.find(item => item.id === templateId);
    const documentHtml = editedHtml ?? template?.html ?? '';
    return <section className="grid gap-4 rounded-xl border border-slate-200 bg-white p-4!">
        <h3 className="font-semibold text-pfcolor">{choosingTemplate ? 'Choose a counteroffer template' : template?.name}</h3>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading counteroffer templates…</Notice>
            : !data.templates?.length ? <Notice>No counteroffer templates are available.</Notice>
            : choosingTemplate ? <TemplateGallery formats={data.templates} selected={templateId} onSelect={format => {
                if (format.id !== templateId) {
                    setTemplateId(format.id);
                    setEditedHtml(undefined);
                }
                setChoosingTemplate(false);
            }} /> : template && <>
                <DocumentEditor key={template.id} label={`Edit ${template.name}`} initialHtml={documentHtml} onChange={setEditedHtml} />
                <label className={labelClass}>Counteroffer remarks<textarea className={inputClass} maxLength={4000}
                    value={remarks} onChange={event => setRemarks(event.target.value)} /></label>
            </>}
        <FormActions>
            <Action action="cancel" onClick={onBack} />
            {!choosingTemplate && template && <>
                <Action action="back" label="Change template" onClick={() => setChoosingTemplate(true)} />
                <Action action="save" label="Send counteroffer" disabled={!documentHtml.trim()}
                    onClick={() => onSend({ templateId, remarks, documentHtml })} />
            </>}
        </FormActions>
    </section>;
}
