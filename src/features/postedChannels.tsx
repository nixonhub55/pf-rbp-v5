import { useState } from 'react';
import { api, errorMessage, type Row, useApi } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, Table, Tabs } from '../shared/components';
import { SearchableSelect } from '../shared/SearchableSelect';

const endpoint = 'posted-channels';
const route = 'postedPosting';
const field = 'rbp-field w-full px-3! py-2!';
const jobColumns = { position: 'Position', departmentName: 'Department', location: 'Location',
    maxCount: 'Head count', requestDate: 'Date requested' };
type Dates = { start: string; end: string };
type Internal = Dates & { enabled: boolean; audience: string; centers: string[] };
type Proof = 'PDF' | 'Snippet' | 'UTM';
type Channel = { code: string; name: string; postType: string; applyMethod: string; kits: Proof[] };
type Detail = { job: Row; internal: Internal; centers: { code: string; name: string }[];
    channels: Channel[]; external: Row[]; activity: Row[] };
type Change = { operation: 'internal' } & Internal | { operation: 'external'; code: string; proof: Record<string, string | File> } & Dates;

export function PostedChannels({ csrf }: { csrf: string }) {
    const [id, setId] = useState('');
    const { data, error } = useApi<{ rows: Row[] }>(endpoint, { route });
    if (id) return <ChannelDetail key={id} id={id} csrf={csrf} onBack={() => setId('')} />;
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading posted jobs…</Notice>;
    const open = (row: Row) => setId(String(row.id));
    return <Table columns={jobColumns} rows={data.rows} onRowClick={open} rowAction={row =>
        <Action action="edit" label="Manage channels" onClick={() => open(row)} />} />;
}

function ChannelDetail({ id, csrf, onBack }: { id: string; csrf: string; onBack: () => void }) {
    const [tab, setTab] = useState(0);
    const [revision, setRevision] = useState(0);
    const [adding, setAdding] = useState(false);
    const [pending, setPending] = useState<Change>();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const [saved, setSaved] = useState(false);
    const { data, error } = useApi<Detail>(endpoint, { route, id }, revision);
    function confirm(change: Change) {
        setFailure('');
        setSaved(false);
        setPending(change);
    }
    async function save() {
        if (!pending) return;
        setBusy(true);
        setFailure('');
        try {
            const body = pending.operation === 'internal' ? pending : { ...pending, proof: Object.fromEntries(
                await Promise.all(Object.entries(pending.proof).map(async ([key, value]) =>
                    [key, typeof value === 'string' ? value : await proofFile(value)]))) };
            await api(endpoint, { route }, { csrf, body: { ...body, id } });
            if (pending.operation === 'external') setAdding(false);
            setPending(undefined);
            setSaved(true);
            setRevision(current => current + 1);
            window.dispatchEvent(new Event('rbp-requisition-changed'));
        } catch (problem) {
            setFailure(errorMessage(problem));
        } finally {
            setBusy(false);
        }
    }
    return <section className="grid gap-4">
        <header className="flex flex-wrap items-center justify-between gap-3">
            <div><h2 className="font-semibold text-pfcolor">Manage channels</h2>
                {data && <p className="text-sm text-slate-600">{display(data.job.position)} · {display(data.job.departmentName)}</p>}</div>
            <Action action="back" onClick={onBack} />
        </header>
        {saved && <Notice>Channel settings saved.</Notice>}
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading channels…</Notice> :
            <Tabs label="Posting channels" labels={['Internal', 'External', 'Activity log']} selected={tab} onSelect={setTab}>
                {tab === 0 && <InternalForm key={revision} data={data} onSave={confirm} />}
                {tab === 1 && (adding
                    ? <ExternalForm data={data} onSave={confirm} onCancel={() => setAdding(false)} />
                    : <Table summary="External posts" columns={{ channel: 'Channel', postType: 'Type', startDate: 'Publish date', endDate: 'Close date' }}
                        rows={data.external} action={<Action action="add" label="Add external post" onClick={() => setAdding(true)} />}
                        rowAction={row => <ProofLinks proof={row.prof} />} />)}
                {tab === 2 && <Table columns={{ chanel: 'Channel', type: 'Type', startDate: 'Posting starts', system_date: 'Recorded' }}
                    rows={data.activity} />}
            </Tabs>}
        {pending && <Confirm title={pending.operation === 'internal' ? 'Save internal posting settings?' : 'Save this external post?'}
            onCancel={() => setPending(undefined)} onSave={save} busy={busy} error={failure} />}
    </section>;
}

function DateFields({ value, onChange }: { value: Dates; onChange: (dates: Dates) => void }) {
    return <div className="grid gap-3 sm:grid-cols-2">
        <label className="grid gap-1">Start date<input className={field} type="date" required value={value.start}
            onChange={event => onChange({ ...value, start: event.target.value })} /></label>
        <label className="grid gap-1">End date<input className={field} type="date" required min={value.start} value={value.end}
            onChange={event => onChange({ ...value, end: event.target.value })} /></label>
    </div>;
}

function InternalForm({ data, onSave }: { data: Detail; onSave: (change: Change) => void }) {
    const [state, setState] = useState(() => ({
        ...data.internal, centers: data.internal.centers.filter(code => data.centers.some(center => center.code === code)),
    }));
    return <form className="grid gap-4" onSubmit={event => { event.preventDefault(); onSave({ ...state, operation: 'internal' }); }}>
        <label className="flex items-center gap-2 font-semibold"><input type="checkbox" role="switch" checked={state.enabled}
            onChange={event => setState({ ...state, enabled: event.target.checked })} /> Allow internal posting</label>
        {state.enabled && <>
            <DateFields value={state} onChange={dates => setState({ ...state, ...dates })} />
            <fieldset className="grid gap-2">
                <legend className="mb-2! font-semibold">Audience</legend>
                {[['0', 'All employees'], ['1', 'Filter by site']].map(([value, label]) =>
                    <label className="flex items-center gap-2" key={value}>
                        <input type="radio" name="audience" value={value} checked={state.audience === value}
                            onChange={() => setState({ ...state, audience: value })} /> {label}
                    </label>)}
                {state.audience === '1' && (data.centers.length ? <div className="grid gap-2 rounded-lg bg-slate-50 p-3!">
                    {data.centers.map(center => <label className="flex items-center gap-2" key={center.code}>
                        <input type="checkbox" checked={state.centers.includes(center.code)}
                            onChange={event => setState({ ...state, centers: event.target.checked
                                ? [...state.centers, center.code] : state.centers.filter(code => code !== center.code) })} /> {center.name}
                    </label>)}
                </div> : <Notice>No sites are configured for this department.</Notice>)}
            </fieldset>
        </>}
        <FormActions><Action action="save" submit disabled={state.enabled && state.audience === '1' && !state.centers.length} /></FormActions>
    </form>;
}

function ExternalForm({ data, onSave, onCancel }: { data: Detail; onSave: (change: Change) => void; onCancel: () => void }) {
    const [code, setCode] = useState('');
    const [dates, setDates] = useState<Dates>({ start: '', end: '' });
    const [proof, setProof] = useState<Record<string, string | File>>({});
    const channel = data.channels.find(item => item.code === code);
    return <form className="grid gap-4" onSubmit={event => {
        event.preventDefault();
        if (channel) onSave({ operation: 'external', code, ...dates, proof });
    }}>
        <label className="grid gap-1">Channel
            <SearchableSelect className={field} value={code} required
                onChange={event => { setCode(event.target.value); setProof({}); }}>
                <option value="">Select a channel</option>
                {data.channels.map(item => <option key={item.code} value={item.code}>{item.name}</option>)}
            </SearchableSelect>
        </label>
        {channel && <>
            <p className="text-sm text-slate-600">{channel.postType} · {channel.applyMethod}</p>
            <div key={code} className="grid gap-3">
                {channel.kits.map(type => <label className="grid gap-1" key={type}>
                    {type === 'UTM' ? 'Posting URL' : type === 'PDF' ? 'Proof of posting (PDF)' : 'Screenshot'}
                    <input className={field} type={type === 'UTM' ? 'url' : 'file'}
                        accept={type === 'PDF' ? '.pdf,application/pdf' : type === 'Snippet' ? 'image/png,image/jpeg,image/webp,image/gif' : undefined}
                        onChange={event => setProof(current => ({ ...current,
                            [type]: type === 'UTM' ? event.target.value : event.target.files?.[0] ?? '' }))} />
                </label>)}
            </div>
            <DateFields value={dates} onChange={setDates} />
        </>}
        <FormActions><Action action="cancel" onClick={onCancel} /><Action action="save" submit disabled={!channel} /></FormActions>
    </form>;
}

function proofFile(file: File): Promise<string> {
    if (file.size > 1048576) return Promise.reject(new Error('Attachments must be at most 1 MB each.'));
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(String(reader.result));
        reader.onerror = () => reject(new Error('Could not read the posting proof.'));
        reader.readAsDataURL(file);
    });
}

function ProofLinks({ proof }: { proof: Row[string] }) {
    let items: unknown;
    try { items = JSON.parse(String(proof ?? '[]')); } catch { return null; }
    if (!Array.isArray(items)) return null;
    return <div className="grid gap-1 text-sm">
        {items.map((item, index) => {
            const value: unknown = item?.value;
            if (typeof value !== 'string') return null;
            if (item.type === 'UTM' && /^https?:\/\//i.test(value)) {
                return <a key={index} className="text-pfcolor underline" href={value} target="_blank" rel="noreferrer">Visit posting</a>;
            }
            const media = /^data:(application\/pdf|image\/(png|jpeg|webp|gif));base64,[a-z0-9+/]+={0,2}$/i.exec(value);
            if (!media) return null;
            const kind = item.type === 'PDF' && media[1] === 'application/pdf' ? 'PDF' : item.type === 'Snippet' && media[2] ? 'screenshot' : '';
            return kind && <a key={index} className="text-pfcolor underline" href={value}
                download={`posting-proof.${media[2] ?? 'pdf'}`}>Download {kind}</a>;
        })}
    </div>;
}
