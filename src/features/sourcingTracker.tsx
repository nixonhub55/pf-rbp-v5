import { useState } from 'react';
import { api, errorMessage, type Row, useApi } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, Table, Tabs } from '../shared/components';
import { SearchableSelect } from '../shared/SearchableSelect';

const endpoint = 'sourcing-tracker';
const route = 'sourcingTracker';
const columns = { code: 'Request code', title: 'Job title', departmentName: 'Department', costName: 'Cost center',
    location: 'Location', workMode: 'Work mode' };
const leadColumns = { fullName: 'Full name', remarks: 'Remarks', system_date: 'Date added' };
type Channel = { code: string; name: string };
type Detail = { job: Row; counts: Row; internalEnabled: boolean; internal: Row[]; external: Row[]; externalChannels: Channel[] };

export function SourcingTracker({ csrf }: { csrf: string }) {
    const [id, setId] = useState('');
    const { data, error } = useApi<{ rows: Row[] }>(endpoint, { route });
    if (id) return <TrackerDetail key={id} id={id} csrf={csrf} onBack={() => setId('')} />;
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading sourcing requisitions…</Notice>;
    const open = (row: Row) => setId(String(row.jobReqId));
    return <Table columns={columns} rows={data.rows} onRowClick={open} rowAction={row =>
        <Action action="view" label="View details" onClick={() => open(row)} />} />;
}

function TrackerDetail({ id, csrf, onBack }: { id: string; csrf: string; onBack: () => void }) {
    const [tab, setTab] = useState(0);
    const [adding, setAdding] = useState(false);
    const [revision, setRevision] = useState(0);
    const { data, error } = useApi<Detail>(endpoint, { route, id }, revision);
    return <section className="grid gap-4">
        <header className="flex flex-wrap items-center justify-between gap-3">
            <div><h2 className="font-semibold text-pfcolor">{data ? display(data.job.title) : 'Sourcing details'}</h2>
                {data && <p className="text-sm text-slate-600">{display(data.job.code)}</p>}</div>
            <Action action="back" onClick={onBack} />
        </header>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading sourcing details…</Notice> : <>
            <dl className="grid gap-3 rounded-lg border border-slate-200 p-4! sm:grid-cols-2 lg:grid-cols-4">
                {Object.entries({ departmentName: 'Department', costName: 'Cost center', jobCategoryName: 'Job family',
                    workMode: 'Work mode', location: 'Location', maxCount: 'Head count', hmName: 'Hiring manager', hrName: 'Recruiter',
                }).map(([key, label]) => <div key={key}><dt className="text-sm text-slate-600">{label}</dt><dd>{display(data.job[key])}</dd></div>)}
            </dl>
            <dl className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                {Object.entries({ Leads: 'Leads', Contacted: 'Contacted', NoiInt: 'Not interested', Interview: 'Interviews' })
                    .map(([key, label]) => <div key={key} className="rounded-lg border border-slate-200 p-3!">
                        <dt className="text-sm text-slate-600">{label}</dt>
                        <dd className="text-xl font-semibold">{display(data.counts[key] ?? 0)}</dd>
                    </div>)}
            </dl>
            <Tabs label="Sourcing channels" labels={['Internal channel', 'External channel']} selected={tab} onSelect={setTab}>
                {tab === 0 ? data.internalEnabled
                    ? <Table key="internal" columns={{ ...leadColumns, status: 'Status' }} rows={data.internal} />
                    : <Notice>Internal posting is disabled. You can enable it under Posted jobs → Manage channels.</Notice>
                    : adding ? <ExternalLeadForm id={id} csrf={csrf} channels={data.externalChannels}
                        onCancel={() => setAdding(false)} onSaved={() => {
                            setAdding(false);
                            setRevision(current => current + 1);
                        }} />
                    : <div className="grid gap-3">
                        {revision > 0 && <Notice>External lead added.</Notice>}
                        {!data.externalChannels.length && <Notice>Add an external post under Posted jobs → Manage channels to make a channel available here.</Notice>}
                        <Table key="external" summary="External leads" columns={{ channel: 'Channel', ...leadColumns, recruiterName: 'Owner' }}
                            rows={data.external} action={<Action action="add" label="Add lead" disabled={!data.externalChannels.length}
                                onClick={() => setAdding(true)} />} />
                    </div>}
            </Tabs>
        </>}
    </section>;
}

function ExternalLeadForm({ id, csrf, channels, onCancel, onSaved }: {
    id: string; csrf: string; channels: Channel[]; onCancel: () => void; onSaved: () => void;
}) {
    const [channelCode, setChannelCode] = useState('');
    const [fullName, setFullName] = useState('');
    const [remarks, setRemarks] = useState('');
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const field = 'rbp-field w-full px-3! py-2!';
    async function save() {
        setBusy(true);
        setError('');
        try {
            await api(endpoint, { route }, { csrf, body: { id, channelCode, fullName: fullName.trim(), remarks } });
            onSaved();
        } catch (problem) {
            setError(errorMessage(problem));
        } finally {
            setBusy(false);
        }
    }
    return <form className="grid gap-4" onSubmit={event => {
        event.preventDefault();
        setError('');
        setConfirm(true);
    }}>
        <h3 className="font-semibold text-pfcolor">Add external lead</h3>
        <label className="grid gap-1">Channel
            <SearchableSelect className={field} required value={channelCode} onChange={event => setChannelCode(event.target.value)}>
                <option value="">Select an external channel</option>
                {channels.map(channel => <option key={channel.code} value={channel.code}>{channel.name}</option>)}
            </SearchableSelect>
        </label>
        <label className="grid gap-1">Full name<input className={field} required maxLength={100} value={fullName}
            onChange={event => setFullName(event.target.value)} /></label>
        <label className="grid gap-1">Remarks<textarea className={field} rows={4} maxLength={300} value={remarks}
            onChange={event => setRemarks(event.target.value)} /></label>
        <FormActions><Action action="cancel" onClick={onCancel} />
            <Action action="save" submit disabled={!channelCode || !fullName.trim()} /></FormActions>
        {confirm && <Confirm title="Save this external lead?" onCancel={() => setConfirm(false)}
            onSave={save} busy={busy} error={error} />}
    </form>;
}
