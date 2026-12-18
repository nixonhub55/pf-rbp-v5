import { useState } from 'react';
import { api, errorMessage, type Row, useApi } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, Table } from '../shared/components';

const endpoint = 'employee-profile-sync';
const divisionLabels = { departmentCode: 'Department', jobCategoryCode: 'Job level',
    workMode: 'Work mode', empTypeCode: 'Employment type', locationCode: 'Location' };

type Profile = { candidate: Row; division: Row; fields: { fieldName: string; label?: string; val: string | null; type: string; xmpl: string }[] };

export function EmployeeProfileSync({ csrf }: { csrf: string }) {
    const [id, setId] = useState('');
    const [notice, setNotice] = useState('');
    const [revision, setRevision] = useState(0);
    const { data, error } = useApi<{ candidates: Row[] }>(endpoint, {}, revision);
    if (id) return <ProfileDetail key={id} {...{ csrf, id }} onBack={() => setId('')} onSync={() => {
        setId('');
        setNotice('Employee profile synced to Payfactor.');
        setRevision(current => current + 1);
        window.dispatchEvent(new Event('rbp-requisition-changed'));
    }} />;
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading onboarding candidates…</Notice>;
    return <>
        {notice && <Notice>{notice}</Notice>}
        <Table columns={{ fullname: 'Candidate', jobTitle: 'Position', isStarted: 'Started' }} rows={data.candidates}
            rowAction={row => <Action action={row.canEdit === true ? 'save' : 'view'}
                label={row.canEdit === true ? 'Review profile' : 'View profile'}
                onClick={() => { setNotice(''); setId(String(row.stId)); }} />} />
    </>;
}

function ProfileDetail({ csrf, id, onBack, onSync }: { csrf: string; id: string; onBack: () => void; onSync: () => void }) {
    const { data, error } = useApi<Profile>(endpoint, { id });
    const [values, setValues] = useState<Record<string, string>>({});
    const [operation, setOperation] = useState<'save' | 'sync'>();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const [saved, setSaved] = useState(false);
    const [baseline, setBaseline] = useState<Record<string, string>>({});
    const changed = Object.entries(values).some(([name, value]) =>
        value !== (baseline[name] ?? data?.fields.find(field => field.fieldName === name)?.val ?? ''));
    async function commit() {
        setBusy(true);
        try {
            await api(endpoint, {}, { csrf, body: { id, operation, values } });
            if (operation === 'sync') onSync();
            else {
                setBaseline(values);
                setSaved(true);
                setOperation(undefined);
            }
        } catch (problem) {
            setFailure(errorMessage(problem));
        } finally {
            setBusy(false);
        }
    }
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">{data ? display(data.candidate.fullname) : 'Employee profile'}</h2>
            <Action action="back" onClick={onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading profile…</Notice>
            : data.candidate.canEdit !== true ? <dl>
                <dt className="text-sm text-slate-600">Position</dt><dd>{display(data.candidate.jobTitle)}</dd>
            </dl> : <>
            <h3 className="mb-2! font-semibold">Employment division</h3>
            <dl className="mb-4! grid gap-3 sm:grid-cols-3">
                {Object.entries(divisionLabels).map(([key, label]) =>
                    <div key={key}><dt className="text-sm text-slate-600">{label}</dt><dd>{display(data.division[key])}</dd></div>)}
            </dl>
            <h3 className="mb-2! font-semibold">Personal information</h3>
            <form onSubmit={event => { event.preventDefault(); setFailure(''); setOperation('save'); }}>
                <div className="grid gap-3 sm:grid-cols-2">
                    {data.fields.map(field => <label key={field.fieldName} className="grid gap-1.5 text-sm font-medium">
                        {field.label ?? field.fieldName}
                        <input className="rbp-field w-full px-3! py-2!" type={['date', 'email', 'number', 'tel'].includes(field.type) ? field.type : 'text'}
                            value={values[field.fieldName] ?? field.val ?? ''} placeholder={field.xmpl}
                            onChange={event => { setSaved(false); setValues({ ...values, [field.fieldName]: event.target.value }); }} />
                    </label>)}
                </div>
                {!data.fields.length && <Notice>No personal information fields are configured.</Notice>}
                {saved && <Notice>Profile details saved.</Notice>}
                <FormActions>
                    <Action action="save" label="Save details" disabled={!changed} submit />
                    <Action action="save" label="Sync to Payfactor" disabled={changed || !data.fields.length}
                        onClick={() => { setFailure(''); setOperation('sync'); }} />
                </FormActions>
            </form>
        </>}
        {operation && <Confirm title={operation === 'sync' ? 'Sync this employee profile to Payfactor?' : 'Save profile details?'}
            onCancel={() => setOperation(undefined)} onSave={commit} busy={busy} error={failure} />}
    </>;
}

