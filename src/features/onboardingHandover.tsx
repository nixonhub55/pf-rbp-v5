import { useState } from 'react';
import { api, errorMessage, type EmailResult, type Row, useApi, withEmailWarning } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, SummaryCards, Table, Tabs } from '../shared/components';
import { DocumentEditor } from '../shared/DocumentEditor';
import { TemplateGallery, type DocumentFormat } from '../shared/TemplateGallery';

type Task = { name: string; owner: string; dueDays: string; status: string | number; isReq: string | number };
type Group = { code: string; name: string; items: Task[] };
type Detail = { candidate: Row; name: string; groups: Group[]; editable: boolean;
    canCompleteHrTasks: boolean; readyBlockedReason: string | null };
type Operation = { operation: 'ready' } | { operation: 'status'; code: string; name: string; status: number };
const endpoint = 'onboarding-handover';
const statusLabels = ['Pending', 'Ongoing', 'Done'];

export function OnboardingHandover({ route, csrf }: { route: string; csrf: string }) {
    const [active, setActive] = useState(0);
    const [id, setId] = useState('');
    const [revision, setRevision] = useState(0);
    const [message, setMessage] = useState('');
    const { data, error } = useApi<{ candidates: Row[]; hired: Row[] }>(endpoint, { route }, revision);
    if (id) return <Checklist key={id} {...{ id, route, csrf }} onBack={() => setId('')} onReady={notice => {
        setMessage(notice);
        setId('');
        setRevision(current => current + 1);
    }} />;
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading candidates…</Notice>;
    const columns = { fullname: 'Candidate', jobTitle: 'Position', source: 'Source', recruiter: 'Recruiter',
        offPckgResponseCode: 'Offer response' };
    const queue = <Table key="queue" columns={columns} rows={data.candidates.map(row => ({ ...row, offPckgResponseCode: 'Accepted' }))}
        rowAction={row => <Action disabled={row.canEdit !== true} action="view" label="Review checklist"
            onClick={() => { setMessage(''); setId(String(row.stId)); }} />} />;
    return <>
        {message && <Notice>{message}</Notice>}
        {route === 'handoverDashaboard' ? <div className="grid gap-4">
            <SummaryCards counts={{ Onboarding: data.candidates.length, 'Hired applicants': data.hired.length }} />
            <Tabs labels={['Onboarding', 'Hired Applicants']} selected={active} onSelect={setActive}>
                {active === 0 ? queue : <Table key="hired" columns={columns} rows={data.hired.map(row => ({ ...row, offPckgResponseCode: 'Accepted' }))} />}
            </Tabs>
        </div> : queue}
    </>;
}

function Checklist({ id, route, csrf, onBack, onReady }: {
    id: string; route: string; csrf: string; onBack: () => void; onReady: (notice: string) => void;
}) {
    const [revision, setRevision] = useState(0);
    const { data, error } = useApi<Detail>(endpoint, { route, id }, revision);
    const [tab, setTab] = useState(0);
    const [operation, setOperation] = useState<Operation>();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const [showWelcomePackage, setShowWelcomePackage] = useState(false);
    const group = data?.groups[tab];
    const label = data?.editable ? 'Mark ready for onboarding' : 'Mark ready for Day 1';
    function updateStatus(code: string, name: string, status: number) {
        setFailure('');
        setOperation({ operation: 'status', code, name, status });
    }
    async function save(sendApplicantEmail: boolean) {
        setBusy(true);
        try {
            const result = await api<EmailResult>(endpoint, { route }, { csrf, body: { id, ...operation, sendApplicantEmail } });
            if (operation?.operation === 'ready') {
                window.dispatchEvent(new Event('rbp-requisition-changed'));
                onReady(withEmailWarning(data?.editable ? 'Candidate handed over to onboarding.' : 'Candidate marked ready for Day 1.', result));
            } else {
                setOperation(undefined);
                setRevision(current => current + 1);
            }
        } catch (problem) {
            setFailure(errorMessage(problem));
        } finally {
            setBusy(false);
        }
    }
    if (showWelcomePackage) return <WelcomePackage id={id} route={route} onBack={() => setShowWelcomePackage(false)} />;
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <div><h2 className="font-semibold text-pfcolor">{data ? display(data.candidate.fullname) : 'Handover checklist'}</h2>
                {data?.name && <p>{data.name}</p>}</div>
            <Action action="back" onClick={onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading checklist…</Notice> :
            !group ? <Notice>{data.name ? 'This onboarding checklist has no tasks configured.'
                : 'There is no onboarding checklist configured for this position.'}</Notice> : <>
                <Tabs labels={data.groups.map(item => item.name)} selected={tab} onSelect={setTab}>
                    <Table key={group.code} columns={{ name: 'Task', dueDays: 'Due date', owner: 'Owner', state: 'Status' }}
                        rows={group.items.map(item => ({ ...item, state: Number(item.isReq) ? statusLabels[Number(item.status)] ?? 'Pending' : 'Optional' }))}
                        rowAction={data.editable ? row => {
                            if (Number(row.isReq) !== 1) return null;
                            const change = (status: number) => updateStatus(String(group.code), String(row.name), status);
                            if (row.owner === 'Owner') {
                                return <select className="rbp-field px-2! py-1!" aria-label={`Status for ${row.name}`} value={Number(row.status)}
                                    onChange={event => change(Number(event.target.value))}>
                                    {statusLabels.map((name, index) => <option value={index} key={name}>{name}</option>)}
                                </select>;
                            }
                            if (row.owner === 'HR' && data.canCompleteHrTasks && Number(row.status) !== 2) {
                                return <Action action="save" label="Mark done" onClick={() => change(2)} />;
                            }
                            return null;
                        } : undefined} />
                </Tabs>
            </>}
        {data && (group || route === 'handoverDashaboard') && <FormActions>
            {route === 'handoverDashaboard' && <Action action="add" label="Generate welcome package"
                onClick={() => setShowWelcomePackage(true)} />}
            {group && (data.readyBlockedReason ? (
                    <span className="inline-flex cursor-not-allowed [&_button]:pointer-events-none"
                        title={data.readyBlockedReason} tabIndex={0} aria-label={data.readyBlockedReason}>
                        <Action action="save" label={label} disabled />
                    </span>
            ) : <Action action="save" label={label} onClick={() => { setFailure(''); setOperation({ operation: 'ready' }); }} />)}
        </FormActions>}
        {operation && <Confirm title={operation.operation === 'ready' ? `${label}?` : 'Save checklist status?'}
            email={operation.operation === 'ready' ? 'Confirming will email this onboarding update to the applicant.' : undefined}
            onCancel={() => setOperation(undefined)} onSave={save} busy={busy} error={failure} />}
    </>;
}

function WelcomePackage({ id, route, onBack }: { id: string; route: string; onBack: () => void }) {
    const { data, error } = useApi<{ templates: DocumentFormat[] }>(endpoint, { route, id, view: 'welcome-package' });
    const [drafts, setDrafts] = useState<DocumentFormat[]>([]);
    const [reviewing, setReviewing] = useState(false);
    const [downloading, setDownloading] = useState(false);
    const [downloadError, setDownloadError] = useState('');
    async function download() {
        if (!drafts.length) return;
        setDownloadError('');
        setDownloading(true);
        try {
            const { jsPDF } = await import('jspdf');
            const pdf = new jsPDF({ unit: 'mm', format: 'a4' });
            pdf.setProperties({ title: 'Welcome package' });
            const source = new DOMParser().parseFromString(drafts.map(draft =>
                `<section style="margin-bottom:24px">${draft.html}</section>`).join(''), 'text/html');
            for (const heading of source.querySelectorAll<HTMLElement>('h1, h2, h3, h4, h5, h6')) {
                heading.style.fontSize ||= heading.tagName === 'H1' ? '28px' : heading.tagName === 'H2' ? '22px' : '18px';
                heading.style.fontWeight ||= 'bold';
                heading.style.marginBottom ||= '10px';
            }
            for (const block of source.querySelectorAll<HTMLElement>('p, ul, ol')) {
                block.style.marginBottom ||= '12px';
                if (block.matches('ul, ol')) block.style.paddingLeft ||= '24px';
            }
            // Standard PDF fonts cannot reliably render the browser's unordered-list marker.
            for (const item of source.querySelectorAll('ul > li')) {
                if (item instanceof HTMLLIElement) {
                    item.style.listStyleType = 'none';
                    item.prepend('- ');
                }
            }
            await pdf.html(`<div style="background:#fff;color:#17243a;font:16px/1.5 Arial,sans-serif;overflow-wrap:anywhere">${source.body.innerHTML}</div>`, {
                margin: [15, 15, 15, 15], width: 180, windowWidth: 680, autoPaging: 'text',
            });
            pdf.save('welcome-package.pdf');
        } catch (failure) {
            setDownloadError(errorMessage(failure));
        } finally {
            setDownloading(false);
        }
    }
    return <section className="grid gap-4">
        <header className="flex flex-wrap items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">{reviewing ? 'Review welcome package' : 'Choose welcome package templates'}</h2>
            <Action action="back" label="Back to checklist" onClick={onBack} />
        </header>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading welcome package templates…</Notice>
            : !data.templates.length ? <Notice>No active Welcome Pack templates are available for this department.</Notice>
            : reviewing ? <>
                {drafts.map(draft => <section key={draft.id} className="grid gap-2">
                    <h3 className="font-semibold">{draft.name}</h3>
                    <DocumentEditor label={`Edit ${draft.name}`} initialHtml={draft.html}
                        onChange={html => setDrafts(current => current.map(item => item.id === draft.id ? { ...item, html } : item))} />
                </section>)}
                <FormActions>
                    <Action action="back" label="Change templates" disabled={downloading} onClick={() => {
                        setDownloadError('');
                        setReviewing(false);
                    }} />
                    <Action action="save" label={downloading ? 'Generating PDF…' : 'Download PDF'}
                        disabled={downloading} onClick={download} />
                </FormActions>
                {downloadError && <Notice error>{downloadError}</Notice>}
            </> : <>
                <TemplateGallery formats={data.templates} selected={drafts.map(draft => draft.id)} onSelect={format =>
                    setDrafts(current => current.some(item => item.id === format.id)
                        ? current.filter(item => item.id !== format.id) : [...current, format])} />
                <FormActions>
                    <Action action="view" label="Review selected templates" disabled={!drafts.length} onClick={() => setReviewing(true)} />
                </FormActions>
            </>}
    </section>;
}
