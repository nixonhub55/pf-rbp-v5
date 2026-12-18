import { SearchableSelect } from '../shared/SearchableSelect';
import { useState } from 'react';
import { api, errorMessage, type Columns, type Row, type Session, useApi } from '../app/api';
import { Action, Confirm, FormActions, Notice, display } from '../shared/components';
import { PositionMappingUpload } from './positionMappingUpload';

const route = 'setupJobTitlesAndPositionMaster';
const endpoint = 'job-titles';
const labels = { familyCode: 'Job family', levelCode: 'Level', empTypeCode: 'Employment type',
    centerId: 'Location', bandCode: 'Salary band' } as const;
const empty = { code: '', title: '', familyCode: '', levelCode: '', empTypeCode: '', centerId: '', bandCode: '' };
type Mapping = typeof empty;
type Option = { code: string | number; label: string; departmentCode?: string };
type References = Record<'departmentCode' | 'levelCode' | 'employmentTypeCode' | 'costCenterId' | 'salaryBandCode', Option[]>;

export function JobTitlesWorkspace({ session }: { session: Session }) {
    const [revision, setRevision] = useState(0);
    const [search, setSearch] = useState('');
    const [selected, setSelected] = useState<string>();
    const [notice, setNotice] = useState('');
    const { data, error } = useApi<{ tabs: { columns: Columns; rows: Row[] }[] }>('workspace', { route }, revision);
    const table = data?.tabs[0];
    const standalone = session.mode === 'standalone';
    function open(code: string) {
        setNotice('');
        setSelected(code);
    }
    function saved(message: string) {
        setSelected(undefined);
        setNotice(message);
        setRevision(value => value + 1);
    }
    if (selected !== undefined) return <JobTitleDetail key={selected} code={selected} csrf={session.csrf}
        onBack={() => setSelected(undefined)} onSaved={saved} />;
    return <>
        {notice && <Notice>{notice}</Notice>}
        {standalone && session.user?.role === 999999 &&
            <PositionMappingUpload mapping="titles" csrf={session.csrf} onImported={() => setRevision(value => value + 1)} />}
        {error ? <Notice error>{error}</Notice> : table ? <section aria-label="Job title cards" className="grid gap-4">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <input type="search" aria-label="Search job titles" placeholder="Search job titles…"
                    className="rbp-field px-3! py-2!" value={search} onChange={event => setSearch(event.target.value)} />
                <Action action="add" label="Add job title" onClick={() => open('')} />
            </div>
            <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                {table.rows.filter(row => Object.keys(table.columns).some(key =>
                    display(row[key]).toLowerCase().includes(search.trim().toLowerCase()))).map(row =>
                    <li key={String(row.code)} className="grid content-start gap-3 rounded-xl border border-slate-200 bg-white p-4!">
                        <div><h2 className="font-semibold text-pfcolor">{display(row.title)}</h2>
                            <p className="text-xs text-slate-600">{display(row.code)}</p></div>
                        <dl className="grid gap-2 text-sm">{Object.entries(table.columns)
                            .filter(([key]) => key !== 'title' && key !== 'code').map(([key, label]) =>
                                <div key={key}><dt className="text-xs text-slate-600">{label}</dt>
                                    <dd>{display(row[key])}</dd></div>)}</dl>
                        {standalone && <Action action={row.canEdit === true ? 'edit' : 'view'}
                            label={row.canEdit === true ? 'Manage job title' : 'View job title'}
                            onClick={() => open(String(row.code))} />}
                    </li>)}
            </ul>
        </section> : <Notice>Loading job titles…</Notice>}
    </>;
}

type DetailProps = { code: string; csrf: string; onBack: () => void; onSaved: (message: string) => void };

function JobTitleDetail(props: DetailProps) {
    const { data, error } = useApi<{ references: References; mappings: Mapping[]; canEdit: boolean }>(endpoint, { code: props.code });
    const [index, setIndex] = useState(0);
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">{props.code
                ? `${data?.canEdit ? 'Manage' : 'View'} job title · ${props.code}` : 'Add job title'}</h2>
            <Action action="back" onClick={props.onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading job title details…</Notice> : <>
            {data.mappings.length > 1 && <label className="mb-4! grid gap-1.5 text-sm font-medium">Mapping
                <SearchableSelect className="rbp-field px-3! py-2!" value={index} onChange={event => setIndex(Number(event.target.value))}>
                    {data.mappings.map((item, i) => <option key={i} value={i}>
                        {[item.familyCode, item.levelCode, item.empTypeCode, item.centerId].join(' / ')}
                    </option>)}
                </SearchableSelect>
            </label>}
            <JobTitleForm key={index} {...props} references={data.references} mapping={data.mappings[index]} canEdit={data.canEdit} />
        </>}
    </>;
}

function JobTitleForm({ mapping, references, code, csrf, onBack, onSaved, canEdit }: DetailProps & {
    mapping?: Mapping; references: References; canEdit: boolean;
}) {
    const original = Object.fromEntries(Object.keys(empty).map(key =>
        [key, String(mapping?.[key as keyof Mapping] ?? '')])) as Mapping;
    const [data, setData] = useState(original);
    const [action, setAction] = useState<'save' | 'delete'>();
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const catalogs = { familyCode: references.departmentCode, levelCode: references.levelCode,
        empTypeCode: references.employmentTypeCode, centerId: references.costCenterId, bandCode: references.salaryBandCode };
    const controls = 'rbp-field w-full px-3! py-2!';
    function prepare(selected: 'save' | 'delete') {
        setFailure('');
        setAction(selected);
    }
    async function save() {
        setBusy(true);
        try {
            const operation = action === 'delete' ? 'delete' : code ? 'edit' : 'add';
            await api(endpoint, {}, { csrf, body: { ...data, operation, original } });
            onSaved(operation === 'delete' ? 'Job title deleted.' : 'Job title saved.');
        } catch (error) {
            setFailure(errorMessage(error));
        } finally {
            setBusy(false);
        }
    }
    return <form onSubmit={event => { event.preventDefault(); if (canEdit) prepare('save'); }}>
        <fieldset className="grid gap-4 sm:grid-cols-2" disabled={!canEdit}>
            <label className="grid gap-1.5 text-sm font-medium">Title
                <input className={controls} required maxLength={50} value={data.title}
                    onChange={event => setData({ ...data, title: event.target.value })} />
            </label>
            <label className="grid gap-1.5 text-sm font-medium">Code
                <input className={controls} required readOnly={Boolean(code)} maxLength={20} value={data.code}
                    onChange={event => setData({ ...data, code: event.target.value })} />
            </label>
            {(Object.keys(labels) as (keyof typeof labels)[]).map(field => {
                const options = catalogs[field].filter(option => !option.departmentCode || option.departmentCode === data.familyCode);
                const unique = [...new Map(options.map(option => [String(option.code), option.label]))];
                return <label key={field} className="grid gap-1.5 text-sm font-medium">{labels[field]}
                    <SearchableSelect required className={controls} value={data[field]} onChange={event => {
                        const value = event.target.value;
                        setData({ ...data, [field]: value, ...(field === 'familyCode'
                            ? { levelCode: '', centerId: '' } : {}) });
                    }}>
                        <option value="">Select {labels[field].toLowerCase()}</option>
                        {data[field] && !unique.some(([value]) => value === data[field]) && <option value={data[field]}>{data[field]}</option>}
                        {unique.map(([value, label]) => <option key={value} value={value}>{label}</option>)}
                    </SearchableSelect>
                </label>;
            })}
        </fieldset>
        {canEdit && <div className="mt-4!"><FormActions>
            <Action action="cancel" onClick={onBack} />
            <Action action="save" submit />
            {code && <Action action="delete" onClick={() => prepare('delete')} />}
        </FormActions></div>}
        {action && <Confirm title={action === 'delete' ? 'Delete this job title and all its mappings?' : 'Save this job title?'}
            warning={action === 'delete' ? 'The job title and its mappings will be removed.' : undefined}
            onCancel={() => setAction(undefined)} onSave={save} busy={busy} error={failure} />}
    </form>;
}
