import { useState } from 'react';
import { api, errorMessage, type Row, useApi } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, SummaryCards, Table, Tabs } from '../shared/components';

type Task = { name: string; owner: string; dueDays: string; status: string | number; isReq: string | number };
type Group = { code: string; name: string; items: Task[] };
type Detail = { candidate: Row; name: string; groups: Group[]; editable: boolean; readyBlockedReason: string | null };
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
    const group = data?.groups[tab];
    const label = data?.editable ? 'Mark ready for onboarding' : 'Mark ready for Day 1';
    async function save() {
        setBusy(true);
        try {
            await api(endpoint, { route }, { csrf, body: { id, ...operation } });
            if (operation?.operation === 'ready') {
                window.dispatchEvent(new Event('rbp-requisition-changed'));
                onReady(data?.editable ? 'Candidate handed over to onboarding.' : 'Candidate marked ready for Day 1.');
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
                        rowAction={data.editable ? row => Number(row.isReq) === 1 && row.owner === 'Owner' ?
                            <select className="rbp-field px-2! py-1!" aria-label={`Status for ${row.name}`} value={Number(row.status)}
                                onChange={event => {
                                    setFailure('');
                                    setOperation({ operation: 'status', code: String(group.code), name: String(row.name), status: Number(event.target.value) });
                                }}>
                                {statusLabels.map((name, index) => <option value={index} key={name}>{name}</option>)}
                            </select> : null : undefined} />
                </Tabs>
                <FormActions>{data.readyBlockedReason ? (
                    <span className="inline-flex cursor-not-allowed [&_button]:pointer-events-none"
                        title={data.readyBlockedReason} tabIndex={0} aria-label={data.readyBlockedReason}>
                        <Action action="save" label={label} disabled />
                    </span>
                ) : <Action action="save" label={label} onClick={() => { setFailure(''); setOperation({ operation: 'ready' }); }} />}</FormActions>
            </>}
        {operation && <Confirm title={operation.operation === 'ready' ? `${label}?` : 'Save checklist status?'}
            onCancel={() => setOperation(undefined)} onSave={save} busy={busy} error={failure} />}
    </>;
}
