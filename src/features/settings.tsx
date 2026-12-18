import { SearchableSelect } from '../shared/SearchableSelect';
import { useState, type FormEvent } from 'react';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { api, errorMessage, useApi, type Columns, type Mode, type Row, type Session } from '../app/api';
import { Action, Confirm, display, FormActions, Icon, Notice, RecordCards } from '../shared/components';
import { PositionMappingUpload } from './positionMappingUpload';

type Field = {
    key: string; label: string; kind?: 'text' | 'textarea' | 'check' | 'levels' | 'amount' | 'days';
    max?: number; required?: boolean; initial?: string;
    readOnlyOnEdit?: boolean;
    lookup?: [string, string]; choices?: Record<string, string>;
};
type Page = {
    label: string; detail: string; columns: Columns; fields?: Field[]; summary: string;
    integrated?: Columns; id?: string; noAdd?: boolean;
};
const status = { key: 'status', label: 'Status', initial: '1', choices: { 0: 'Inactive', 1: 'Active' } };
const description = { key: 'description', label: 'Description', kind: 'textarea', max: 100 } as const;
const optional = { 0: 'No', 1: 'Yes', 2: 'Optional' };

export const settingsPages: Record<string, Page> = {
    setuEmploymentTypes: {
        label: 'Employment Types', detail: 'setuEmploymentTypeDetails', summary: 'Manage available employment types.',
        columns: { code: 'Code', laborName: 'Type', description: 'Description', requiresEndDate: 'Requires end date',
            benefits: 'Benefits', countsToPlan: 'Counts toward plan', status: 'Status' },
        fields: [
            { key: 'code', label: 'Employment type', lookup: ['laborCode', 'laborName'], required: true },
            description, { key: 'requiresEndDate', label: 'Requires end date', choices: optional, initial: '0' },
            { key: 'benefits', label: 'Benefits', choices: optional, initial: '0' },
            { key: 'countsToPlan', label: 'Counts toward plan', choices: { 0: 'No', 1: 'Yes' }, initial: '0' }, status,
        ],
    },
    setupWorkmode: {
        label: 'Work Mode', detail: 'setupWorkmodeDetails', summary: 'Manage available work modes.',
        columns: { code: 'Code', type: 'Type', description: 'Description', status: 'Status' },
        fields: [{ key: 'code', label: 'Code', max: 10, required: true },
            { key: 'type', label: 'Work mode', max: 50, required: true }, description, status],
    },
    setupLocations: {
        label: 'Locations', detail: 'setupLocationDetails', summary: 'Manage available work locations.',
        columns: { code: 'Code', location: 'Location', region: 'Region', country: 'Country', city: 'City' },
        fields: [
            { key: 'code', label: 'Location code', max: 10, required: true },
            { key: 'location', label: 'Location', max: 50, required: true },
            { key: 'region', label: 'Region', max: 50 }, { key: 'country', label: 'Country', max: 50 },
            { key: 'city', label: 'City', max: 50 }, { key: 'timeZone', label: 'Time zone', max: 20 },
            { key: 'workMode', label: 'Work mode', lookup: ['code', 'type'] },
            { key: 'currency', label: 'Currency', max: 10, initial: 'PHP', required: true }, status,
        ],
    },
    setupCostCenters: {
        label: 'Cost Centers', detail: 'setupCostCentersDetails', summary: 'Manage cost center assignments.',
        columns: { code: 'Code', costName: 'Cost center', departmentName: 'Department', location: 'Location',
            status: 'Status', isDefault: 'Default' },
        fields: [
            { key: 'deptCode', label: 'Department', lookup: ['departmentCode', 'departmentName'], required: true },
            { key: 'code', label: 'Cost center', lookup: ['costCode', 'costName'], required: true },
            { key: 'locationCode', label: 'Location', lookup: ['code', 'location'], required: true },
            { key: 'isDefault', label: 'Default cost center', kind: 'check', initial: '0' },
        ],
    },
    setupBandReference: {
        label: 'Band Reference', detail: 'setupBandReferenceDetails', summary: 'Manage salary band ranges.',
        columns: { code: 'Code', name: 'Band', min: 'Minimum', mid: 'Midpoint', max: 'Maximum', status: 'Status' },
        fields: [
            { key: 'code', label: 'Code', max: 10, required: true, readOnlyOnEdit: true },
            { key: 'name', label: 'Band name', max: 20, required: true },
            { key: 'min', label: 'Minimum', kind: 'amount', required: true },
            { key: 'mid', label: 'Midpoint', kind: 'amount', required: true },
            { key: 'max', label: 'Maximum', kind: 'amount', required: true },
            status,
        ],
    },
    setupPostingChannelsList: {
        label: 'Posting Channels (External)', detail: 'setupPostingChannelDetails',
        summary: 'Manage external posting channels.',
        columns: { code: 'Code', chanel: 'Channel', postType: 'Posting type', defaultExpiry: 'Expiry (days)',
            applyMethod: 'Application method', status: 'Status' },
        fields: [
            { key: 'code', label: 'Code', max: 30, required: true, readOnlyOnEdit: true },
            { key: 'chanel', label: 'Channel name', max: 60, required: true },
            { key: 'defaultExpiry', label: 'Default expiry (days)', kind: 'days', initial: '30', required: true },
            { key: 'postType', label: 'Posting type', initial: 'Manual',
                choices: { Internal: 'Internal', Linked: 'Linked', Manual: 'Manual' } },
            { key: 'applyMethod', label: 'Application method', initial: 'External',
                choices: { Internal: 'Internal', External: 'External' } },
            ...['PDF', 'Snippet', 'UTM'].map(kit => ({
                key: kit, label: `Require ${kit} posting proof`, kind: 'check' as const, initial: '0',
            })),
            status,
        ],
    },
    setupDepartmentAndCostCenter: {
        label: 'Departments & Cost Centers', detail: 'setupdepartmentAndCostCenterDetails', id: 'departmentCode',
        summary: 'View cost centers by department.',
        columns: { departmentCode: 'Code', departmentName: 'Department', locations: 'Locations', DefaultCC: 'Default cost center' },
        integrated: { departmentCode: 'Code', departmentName: 'Department' },
    },
    setupPositionAndLevels: {
        label: 'Job Position Track & Levels', detail: 'setupFamiliesDetails', id: 'code', noAdd: true,
        summary: 'View tracks and levels for each job position.',
        columns: { departmentName: 'Family', track: 'Track', positionName: 'Position', levelHTML: 'Levels' },
        integrated: { departmentName: 'Department', code: 'Code', positionName: 'Position', levels: 'Level' },
        fields: [
            { key: 'departmentCode', label: 'Job family', lookup: ['departmentCode', 'departmentName'], required: true },
            { key: 'trackValue', label: 'Track', lookup: ['val', 'txt'], required: true },
            { key: 'levels', label: 'Levels', kind: 'levels' },
        ],
    },
};

type ListData = { rows: Row[]; editable: boolean };
type DetailData = { rows?: Row[]; record?: Row; options?: Record<string, Row[]>; canEdit?: boolean };
const fieldClass = 'rbp-field w-full px-3! py-2! text-sm';

export function SettingsPage({ route, session }: { route: string; session: Session }) {
    const navigate = useNavigate();
    const [query] = useSearchParams();
    const listRoute = settingsPages[route] ? route : Object.keys(settingsPages).find(key => settingsPages[key].detail === route)!;
    const page = settingsPages[listRoute];
    const onList = listRoute === route;
    const id = query.get('id') ?? '';
    const integrated = session.mode === 'integrated';
    const [revision, setRevision] = useState(0);
    const { data, error } = useApi<ListData & DetailData>('settings', onList ? { route } : { route, id }, revision);
    const back = () => navigate('/' + listRoute);
    const open = (rowId: string) => navigate(`/${page.detail}?${new URLSearchParams({ id: rowId })}`);
    if (error) return <><div className="mb-4! flex justify-end">{!onList && <Action action="back" onClick={back} />}</div><Notice error>{error}</Notice></>;
    if (onList) {
        const canOpen = data?.editable || !page.fields;
        const summary = integrated && page.integrated ? 'Mapped from Payfactor.' : page.summary;
        return <>
            {!integrated && route === 'setupPositionAndLevels' && session.user?.role === 999999 && <PositionMappingUpload mapping="tracks" csrf={session.csrf}
                onImported={() => setRevision(value => value + 1)} />}
            {data ? <RecordCards rows={data.rows} summary={summary} columns={integrated && page.integrated ? page.integrated : page.columns}
            action={data.editable && !page.noAdd && <Action action="add" onClick={() => open('-1')} />}
            rowAction={canOpen ? row => {
                const edit = !!page.fields && row.canEdit !== false;
                return <button type="button" aria-label={edit ? 'Edit' : 'View'}
                className="rbp-field grid size-9 place-items-center text-pfcolor"
                onClick={() => open(String(row[page.id ?? 'id']))}><Icon name={edit ? 'bi-pencil' : 'bi-eye'} /></button>;
            } : undefined} /> : <Notice>Loading…</Notice>}
        </>;
    }
    if (!data) return <Notice>Loading…</Notice>;
    const detailTitle = page.fields ? (id === '-1' ? 'Add record' : data.canEdit === true ? 'Edit record' : 'View record')
        : 'Cost centers for department ' + id;
    return <>
        <div className="mb-5! flex items-center justify-between gap-3">
            <h2 className="font-semibold text-slate-700">{detailTitle}</h2><Action action="back" onClick={back} />
        </div>
        {data.rows && <RecordCards rows={data.rows} columns={integrated ? { code: 'Code', costName: 'Cost center' } :
            { code: 'Code', costName: 'Cost center', location: 'Location', isDefault: 'Default' }} />}
        {data.record && page.fields && <EditSetting key={id} page={page} route={route} id={id} csrf={session.csrf}
            mode={session.mode} record={data.record} options={data.options ?? {}} back={back} canEdit={data.canEdit === true} />}
    </>;
}

function EditSetting({ page, route, id, csrf, mode, record, options, back, canEdit }: {
    page: Page; route: string; id: string; csrf: string; mode: Mode; record: Row; options: Record<string, Row[]>;
    back: () => void; canEdit: boolean;
}) {
    const addingCostCenter = route === 'setupCostCentersDetails' && id === '-1';
    const fields = page.fields!.map(field =>
        field.key === 'code' && route === 'setupLocationDetails' && mode === 'integrated'
            ? { ...field, lookup: ['locationCode', 'locationName'] as [string, string] }
            : field,
    );
    const [values, setValues] = useState<Record<string, string>>(() => {
        const initial = Object.fromEntries(fields.map(field => [field.key, String(record[field.key] ?? field.initial ?? '')]));
        if (initial.trackValue === '') {
            initial.trackValue = String(options.trackValue?.find(option => option.txt === record.track)?.val ?? '');
        }
        return initial;
    });
    const [levels, setLevels] = useState<string[]>(() => {
        try {
            const parsed: unknown = JSON.parse(String(record.levels ?? '[]'));
            return Array.isArray(parsed) ? parsed.map(String) : [];
        } catch {
            return [];
        }
    });
    const [locations, setLocations] = useState<string[]>([]);
    const [search, setSearch] = useState('');
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const onValue = (key: string, value: string) => {
        if (key === 'code' && route === 'setupLocationDetails' && mode === 'integrated') {
            const matched = options.code?.find(option => String(option.locationCode) === value);
            setValues(current => ({ ...current, code: value, location: String(matched?.locationName ?? current.location) }));
            return;
        }
        setValues(current => ({ ...current, [key]: value }));
    };
    async function save() {
        setBusy(true);
        setError('');
        try {
            await api('settings', { route }, {
                csrf, body: { ...values, id, levels, mode, ...(addingCostCenter ? { locationCodes: locations } : {}) },
            });
            back();
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    function submit(event: FormEvent) {
        event.preventDefault();
        if (!canEdit) return;
        if (addingCostCenter && locations.length === 0) return;
        setError('');
        setConfirm(true);
    }
    return <form onSubmit={submit} className="max-w-3xl rounded-xl border border-slate-200 bg-white px-4! py-3! sm:px-6!">
        {record.positionName && <p className="text-sm text-slate-600">{record.positionName}</p>}
        <fieldset disabled={!canEdit}>{fields.map(field => {
            const value = values[field.key];
            if (addingCostCenter && field.key === 'locationCode') {
                const choices = new Map((options.locationCode ?? []).map(row => [String(row.code), display(row.location)]));
                const filtered = [...choices].filter(([code, name]) =>
                    `${name} ${code}`.toLowerCase().includes(search.trim().toLowerCase()));
                return <fieldset key={field.key} className="my-4! space-y-3! rounded-lg border border-slate-200 p-4!">
                    <legend className="px-1! font-semibold text-slate-700">Locations</legend>
                    <p className="text-sm text-slate-600">Select one or more locations.</p>
                    <input className={fieldClass} aria-label="Search locations" type="search" placeholder="Search locations" value={search}
                        onChange={event => setSearch(event.target.value)} />
                    <div className="grid max-h-48 gap-2 overflow-y-auto">
                        {filtered.map(([code, name]) => <label key={code} className="flex items-center gap-2 text-sm">
                            <input type="checkbox" className="accent-pfcolor!" checked={locations.includes(code)}
                                onChange={event => setLocations(current => event.target.checked
                                    ? [...current, code] : current.filter(location => location !== code))} />
                            {name} ({code})
                        </label>)}
                        {filtered.length === 0 && <p className="text-sm text-slate-600">No locations found.</p>}
                    </div>
                    <p className="text-sm text-slate-600">{locations.length} selected</p>
                </fieldset>;
            }
            if (field.kind === 'levels') {
                return <fieldset key={field.key} className="my-4! space-y-3! rounded-lg border border-slate-200 p-4!">
                    <legend className="px-1! font-semibold text-slate-700">{field.label}</legend>
                    <input className={fieldClass} aria-label="Search levels" type="search" placeholder="Search levels" value={search}
                        onChange={event => setSearch(event.target.value)} />
                    {(options.levels ?? []).filter(row => display(row.jobCategoryName).toLowerCase().includes(search.toLowerCase())).map(row => {
                        const code = String(row.jobCategoryCode);
                        return <label key={code} className="flex items-center gap-2">
                            <input type="checkbox" className="accent-pfcolor!" checked={levels.includes(code)}
                                onChange={event => setLevels(event.target.checked ? [...levels, code] : levels.filter(level => level !== code))} />
                            {row.jobCategoryName}
                        </label>;
                    })}
                </fieldset>;
            }
            if (field.kind === 'check') {
                return <label key={field.key} className="flex items-center gap-2 border-b border-slate-100 py-3! text-sm">
                    <input type="checkbox" className="accent-pfcolor!" checked={value === '1'}
                        onChange={event => onValue(field.key, event.target.checked ? '1' : '0')} />{field.label}
                </label>;
            }
            const choices = field.lookup ? (options[field.key] ?? []).map(row =>
                [String(row[field.lookup![0]]), display(row[field.lookup![1]])]) : field.choices ? Object.entries(field.choices) : null;
            return <label key={field.key} className="grid items-center gap-2 border-b border-slate-100 py-3! text-sm font-medium text-slate-700 sm:grid-cols-[minmax(10rem,1fr)_minmax(0,2fr)]">
                <span>{field.label}</span>
                {choices ? <SearchableSelect className={fieldClass} value={value} required={field.required}
                    onChange={event => onValue(field.key, event.target.value)}>
                    <option value="">Select {field.label.toLowerCase()}</option>
                    {value && !choices.some(([code]) => code === value) && <option value={value}>{value}</option>}
                    {choices.map(([code, label]) => <option key={code} value={code}>{label}</option>)}
                </SearchableSelect> : field.kind === 'textarea' ? <textarea className={fieldClass} value={value} maxLength={field.max}
                    rows={3} onChange={event => onValue(field.key, event.target.value)} /> :
                    <input className={fieldClass} value={value} required={field.required} maxLength={field.max}
                        readOnly={field.readOnlyOnEdit && id !== '-1'}
                        type={field.kind === 'amount' || field.kind === 'days' ? 'number' : 'text'}
                        min={field.kind === 'days' ? 1 : field.kind === 'amount' ? 0 : undefined}
                        max={field.kind === 'days' ? 2147483647 : undefined}
                        step={field.kind === 'amount' ? '0.01' : undefined}
                        onChange={event => onValue(field.key, event.target.value)} />}
            </label>;
        })}</fieldset>
        {canEdit && <FormActions><Action action="cancel" onClick={back} />
            <Action action="save" submit disabled={addingCostCenter && locations.length === 0} /></FormActions>}
        {confirm && <Confirm title="Save these changes?" onCancel={() => setConfirm(false)} onSave={save} busy={busy} error={error} />}
    </form>;
}
