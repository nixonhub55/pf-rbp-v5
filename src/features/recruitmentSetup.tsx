import { DocumentPreview, documentFormats, TemplateGallery } from '../shared/TemplateGallery';
import { DocumentEditor } from '../shared/DocumentEditor';
import { useRef, useState } from 'react';
import { api, errorMessage, type Columns, type Row, useApi } from '../app/api';
import { Action, Confirm, FormActions, Icon, Notice, RecordCards, Tabs } from '../shared/components';
import { SearchableSelect } from '../shared/SearchableSelect';

const endpoint = 'recruitment-setup';
const control = 'rbp-field w-full px-3! py-2!';
type Field = { key: string; label: string; kind: string; children: Field[] };
type Option = { value: string; label: string; group?: string; centers?: string[] };
type Values = { [key: string]: string | string[] | Values[] };
type Detail = { optionDepartment: string; title: string; fields: Field[]; values: Values; options: Record<string, Option[]>; canEdit: boolean };
type SetupTab = { key: string; title: string; add: boolean; columns: Columns; rows: Row[] };
type Selection = { section: string; id: string };

export const recruitmentSetupRoutes = new Set([
    'setupScreeningQuestionsSetMapping', 'setupApprovalRouting', 'setupApprovalRouting2', 'setupOnboardingChecklist',
    'documentsList', 'interviewTracksTemplates', 'assessmentToolsAndForms', 'interviewStages', 'setupInterviewtracksAndtemplates',
]);

export function RecruitmentSetup({ route, mode, csrf }: { route: string; mode: string; csrf: string }) {
    const [active, setActive] = useState(0);
    const [previewId, setPreviewId] = useState('');
    const [revision, setRevision] = useState(0);
    const [selected, setSelected] = useState<Selection>();
    const [notice, setNotice] = useState('');
    const { data, error } = useApi<{ tabs: SetupTab[] }>(endpoint, { route, mode }, revision);
    const DetailView = selected?.section === 'questionMapping' ? ScreeningMappingDetail : SetupDetail;
    if (selected) return <DetailView {...selected} route={route} mode={mode} csrf={csrf}
        onBack={() => setSelected(undefined)} onSaved={() => {
            setSelected(undefined);
            setNotice('Changes saved.');
            setRevision(current => current + 1);
        }} />;
    if (error) return <Notice error>{error}</Notice>;
    const tab = data?.tabs[active];
    if (!tab || !data) return <Notice>Loading setup records…</Notice>;
    function open(id: string) {
        if (!tab) return;
        setNotice('');
        setSelected({ section: tab.key, id });
    }
    if (tab.key === 'documents') {
        const formats = tab.rows.map(row => ({ id: String(row.id), name: String(row.name),
            html: String(row.html ?? ''), caption: String(row.departmentName ?? '') }));
        const preview = formats.find(format => format.id === previewId);
        const record = tab.rows.find(row => row.id === previewId);
        return <>
            {notice && <Notice>{notice}</Notice>}
            <TemplateGallery formats={formats} selected={previewId} onSelect={format => setPreviewId(format.id)}
                action={tab.add ? <Action action="add" label="New template" onClick={() => open('')} /> : undefined} />
            {preview && <section className="mt-5! grid gap-3 rounded-xl border border-slate-200 bg-slate-50 p-4!">
                <header className="flex items-center justify-between gap-3">
                    <h2 className="font-semibold text-pfcolor">{preview.name}</h2>
                    <Action action={record?.canEdit === true ? 'edit' : 'view'}
                        label={record?.canEdit === true ? 'Edit template' : 'View template'} onClick={() => open(preview.id)} />
                </header>
                <DocumentPreview title={`Preview of ${preview.name}`} html={preview.html} />
            </section>}
        </>;
    }
    return <>
        {notice && <Notice>{notice}</Notice>}
        <Tabs labels={data.tabs.map(item => item.title)} selected={active} onSelect={setActive}>
            <RecordCards key={tab.key} summary={tab.title} columns={tab.columns}
                rows={tab.rows} action={tab.add ? <Action action="add" onClick={() => open('')} /> : undefined}
                rowAction={row => row.id && <Action action={row.canEdit === true ? 'edit' : 'view'}
                    label={row.canEdit !== true ? 'View' : tab.key.endsWith('Mapping') ? 'Configure mapping' : 'Edit'}
                    onClick={() => open(String(row.id))} />} />
        </Tabs>
    </>;
}

type DetailProps = Selection & { route: string; mode: string; csrf: string; onBack: () => void; onSaved: () => void };

function SetupDetail(props: DetailProps) {
    const { route, mode, section, id, onBack } = props;
    const { data, error } = useApi<Detail>(endpoint, { route, mode, section, id });
    return <>
        <div className="mb-4! flex items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">{id ? data?.canEdit ? 'Edit' : 'View' : 'Add'}{data && ` · ${data.title}`}</h2>
            <Action action="back" onClick={onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading editor…</Notice> : <SetupForm data={data} {...props} />}
    </>;
}

function SetupForm({ data, route, mode, section, id, csrf, onBack, onSaved }: DetailProps & { data: Detail }) {
    const [values, setValues] = useState(data.values);
    const department = String(values.department ?? '');
    const scoped = useApi<Detail>(endpoint, { route, mode, section, id, optionDepartment: department });
    const options = scoped.data?.optionDepartment === department ? scoped.data.options
        : data.optionDepartment === department ? data.options : { department: data.options.department };
    const trackOptions = (kind: 'workModes' | 'levels', centers: Values[string] | undefined) =>
        (options[kind] ?? []).filter(option => Array.isArray(centers) && option.centers?.some(center => (centers as string[]).includes(center)));
    const formOptions = section === 'tracks'
        ? { ...options, workModes: trackOptions('workModes', values.centers), levels: trackOptions('levels', values.centers) } : options;
    const fields = section === 'tracks' ? data.fields.map(field =>
        field.key === 'centers' ? { ...field, label: 'Cost center', kind: 'singleCenter' } : field)
        : section === 'questions' ? data.fields.filter(field => field.key !== 'questions')
        : section === 'stages' && id ? data.fields.map(field => field.key === 'code' ? { ...field, kind: 'readOnly' } : field)
        : data.fields;
    const loadingOptions = Boolean(department) && scoped.data?.optionDepartment !== department && data.optionDepartment !== department;
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    async function save() {
        setBusy(true);
        setError('');
        try {
            await api(endpoint, { route, mode, section }, { csrf, body: { id, values } });
            onSaved();
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <form className="grid gap-4" onSubmit={event => {
        event.preventDefault();
        if (!data.canEdit) return;
        setError('');
        setConfirm(true);
    }}>
        <fieldset className="grid gap-4" disabled={!data.canEdit}>
        <SetupFields fields={fields} options={formOptions} values={values} readOnly={!data.canEdit} onChange={next => setValues(current =>
            current.department !== next.department ? { ...next,
                ...Object.fromEntries(data.fields.filter(field => ['center','centers','approvers','stages','positions',
                    ...(section === 'tracks' || section === 'checklists' ? ['workModes','levels'] : []),
                    ...(section === 'checklists' ? ['employment'] : [])].includes(field.key))
                    .map(field => [field.key, initialValue(field)])),
            } : section === 'tracks' && current.centers !== next.centers ? { ...next,
                ...Object.fromEntries((['workModes', 'levels'] as const).map(kind => [
                    kind, (next[kind] as string[]).filter(value => trackOptions(kind, next.centers).some(option => option.value === value)),
                ])),
            } : next)} />
        {section === 'questions' && <ScreeningQuestionsEditor newQuestionMode={String(values.mode ?? '')}
            types={data.options.screenMode ?? []}
            questions={(values.questions ?? []) as Values[]}
            onChange={questions => setValues(current => ({ ...current, questions }))} />}
        </fieldset>
        {scoped.error && loadingOptions && <Notice error>{scoped.error}</Notice>}
        {data.canEdit && <FormActions><Action action="cancel" onClick={onBack} />
            <Action action="save" submit disabled={loadingOptions} /></FormActions>}
        {confirm && <Confirm title="Save these changes?" onCancel={() => setConfirm(false)} onSave={save} busy={busy} error={error} />}
    </form>;
}

function ScreeningQuestionsEditor({ newQuestionMode, types, questions, onChange }: {
    newQuestionMode: string; types: Option[]; questions: Values[]; onChange: (questions: Values[]) => void;
}) {
    const pendingFocus = useRef<number | null>(null);
    const update = (index: number, changes: Values) => onChange(questions.map((question, i) =>
        i === index ? { ...question, ...changes } : question));
    return <section className="grid gap-3">
        <div className="flex items-center justify-between gap-3">
            <h3 className="font-semibold">Questions and answers</h3>
            <Action action="add" label="Add question" disabled={!newQuestionMode}
                onClick={() => {
                    pendingFocus.current = questions.length;
                    onChange([...questions, { question: '', mode: newQuestionMode, ans: [], isReq: '1', isNum: '0' }]);
                }} />
        </div>
        {questions.map((question, index) => <fieldset key={index} className="grid gap-3 rounded-lg border border-slate-200 p-4!">
            <legend className="px-2! font-semibold">Question {index + 1} · {types.find(type => type.value === question.mode)?.label ?? question.mode as string}</legend>
            <textarea aria-label={`Question ${index + 1}`} required className={control}
                ref={field => {
                    if (field && pendingFocus.current === index) {
                        pendingFocus.current = null;
                        field.scrollIntoView({ block: 'center' });
                        field.focus({ preventScroll: true });
                    }
                }}
                value={String(question.question ?? '')} placeholder="Enter the question"
                onChange={event => update(index, { question: event.target.value })} />
            <div className="flex flex-wrap gap-4">
                <label className="flex items-center gap-2"><input type="checkbox" checked={String(question.isReq) === '1'}
                    onChange={event => update(index, { isReq: event.target.checked ? '1' : '0' })} /> Required</label>
                {question.mode === 'FIDB' && <label className="flex items-center gap-2"><input type="checkbox" checked={String(question.isNum) === '1'}
                    onChange={event => update(index, { isNum: event.target.checked ? '1' : '0' })} /> Numeric answers only</label>}
            </div>
            {question.mode !== 'FIDB' && <ScreeningChoiceEditor mode={String(question.mode)} choices={(question.ans ?? []) as string[]}
                onChange={ans => update(index, { ans })} />}
            <FormActions><Action action="delete" label="Remove question" onClick={() => onChange(questions.filter((_, i) => i !== index))} /></FormActions>
        </fieldset>)}
    </section>;
}

function ScreeningChoiceEditor({ mode, choices, onChange }: {
    mode: string; choices: string[]; onChange: (choices: string[]) => void;
}) {
    const dropdown = mode === 'DDL';
    return <div className="grid gap-2">
        <div className="flex items-center justify-between gap-3">
            <p className="text-sm font-medium">{dropdown ? 'Dropdown options' : 'Choices'}</p>
            <Action action="add" label={dropdown ? 'Add option' : 'Add choice'} onClick={() => onChange([...choices, ''])} />
        </div>
        {dropdown && <select aria-label="Dropdown preview" className={control} defaultValue="" disabled>
            <option value="">Select an option</option>
            {choices.map((choice, index) => choice.trim() && <option key={index} value={index}>{choice}</option>)}
        </select>}
        {choices.map((choice, index) => <div key={index} className="flex items-center gap-2">
            {!dropdown && <Icon name={mode === 'MLPLC2' ? 'bi-square' : 'bi-circle'} />}
            <input className={control} aria-label={`${dropdown ? 'Option' : 'Choice'} ${index + 1}`} required value={choice}
                onChange={event => onChange(choices.map((value, i) => i === index ? event.target.value : value))} />
            <Action action="delete" label="Remove" onClick={() => onChange(choices.filter((_, i) => i !== index))} />
        </div>)}
    </div>;
}

const mappingFields = { centers: 'Cost centers', level: 'Levels', empType: 'Employment types' } as const;
type MappingKey = keyof typeof mappingFields;
type MappingGroup = { department: string } & Record<MappingKey, string[]>;
type MappingDepartment = { code: string; name: string } & Record<MappingKey, Option[]>;
type MappingDetail = { name: string; departments: MappingDepartment[]; mapping: MappingGroup[]; canEdit: boolean };
const mappingKeys = Object.keys(mappingFields) as MappingKey[];

function ScreeningMappingDetail(props: DetailProps) {
    const { id, route, section, mode, onBack } = props;
    const { data, error } = useApi<MappingDetail>(endpoint, { id, route, section, mode });
    return <section className="grid gap-4">
        <header className="flex items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">{data
                ? `${data.canEdit ? 'Configure' : 'View'} mapping · ${data.name}` : 'Mapping'}</h2>
            <Action action="back" onClick={onBack} />
        </header>
        {error ? <Notice error>{error}</Notice> : data ? <ScreeningMappingForm {...props} data={data} /> : <Notice>Loading mapping…</Notice>}
    </section>;
}

function ScreeningMappingForm({ data, id, route, section, mode, csrf, onBack, onSaved }: DetailProps & { data: MappingDetail }) {
    const [mapping, setMapping] = useState(data.mapping);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [filter, setFilter] = useState('');
    const emptyGroup = (department: string): MappingGroup => ({ department, centers: [], level: [], empType: [] });
    const selected = new Map(mapping.map(group => [group.department, group]));
    const all = data.departments.length > 0 && data.departments.every(department => selected.has(department.code));
    function update(department: string, kind: MappingKey, codes: string[]) {
        setMapping(current => current.map(group => group.department === department ? { ...group, [kind]: codes } : group));
    }
    async function save() {
        setBusy(true);
        setError('');
        try {
            await api(endpoint, { route, section, mode }, { csrf, body: { id, mapping } });
            onSaved();
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }
    return <form className="grid gap-4" onSubmit={event => {
        event.preventDefault();
        if (!data.canEdit) return;
        setError(''); setConfirm(true);
    }}>
        <fieldset className="grid gap-4" disabled={!data.canEdit}>
        <fieldset className="grid gap-2 rounded-lg border border-slate-200 p-4!">
            <legend className="px-2! font-semibold">Departments</legend>
            <input className={control} type="search" aria-label="Search departments" placeholder="Search departments…"
                value={filter} onChange={event => setFilter(event.target.value)} />
            <label className="flex items-center gap-2"><input type="checkbox" checked={all} disabled={!data.departments.length}
                onChange={event => setMapping(event.target.checked ? data.departments.map(department =>
                    selected.get(department.code) ?? emptyGroup(department.code)) : [])} /> Select all departments</label>
            <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
                {data.departments.filter(department => department.name.toLowerCase().includes(filter.trim().toLowerCase())).map(department =>
                    <label key={department.code} className="flex items-center gap-2">
                        <input type="checkbox" checked={selected.has(department.code)} onChange={event =>
                            setMapping(current => event.target.checked ? [...current, emptyGroup(department.code)]
                                : current.filter(group => group.department !== department.code))} /> {department.name}
                    </label>)}
            </div>
        </fieldset>
        {!!mapping.length && <div className="grid gap-4 md:grid-cols-3">
            {mappingKeys.map(kind => <MappingOptions key={kind} kind={kind}
                departments={data.departments.filter(department => selected.has(department.code))}
                selected={selected} onChange={(department, codes) => update(department, kind, codes)} />)}
        </div>}
        </fieldset>
        {data.canEdit && <FormActions><Action action="cancel" onClick={onBack} /><Action action="save" submit /></FormActions>}
        {confirm && <Confirm title={mapping.length ? 'Save this screening mapping?' : 'Clear all mappings for this question set?'} busy={busy} error={error}
            warning={mapping.length ? undefined : 'This question set will be unassigned from every mapped position.'}
            onCancel={() => setConfirm(false)} onSave={save} />}
    </form>;
}

function MappingOptions({ kind, departments, selected, onChange }: {
    kind: MappingKey; departments: MappingDepartment[]; selected: Map<string, MappingGroup>;
    onChange: (department: string, codes: string[]) => void;
}) {
    const [filter, setFilter] = useState('');
    return <fieldset className="grid content-start gap-3 rounded-lg border border-slate-200 p-4!">
        <legend className="px-2! font-semibold">{mappingFields[kind]}</legend>
        <input className={control} type="search" aria-label={`Search ${mappingFields[kind]}`} value={filter}
            onChange={event => setFilter(event.target.value)} />
        {departments.map(department => {
            const options = department[kind];
            const codes = selected.get(department.code)?.[kind] ?? [];
            const all = options.length > 0 && options.every(option => codes.includes(option.value));
            return <div key={department.code} className="grid gap-2 border-b border-slate-100 pb-3!">
                <label className="flex items-center gap-2 font-medium"><input type="checkbox" checked={all} disabled={!options.length}
                    onChange={event => onChange(department.code, event.target.checked ? options.map(option => option.value) : [])} />
                    Select all ({department.name})</label>
                {options.filter(option => option.label.toLowerCase().includes(filter.trim().toLowerCase())).map(option =>
                    <label key={option.value} className="flex items-center gap-2 pl-5! text-sm">
                        <input type="checkbox" checked={codes.includes(option.value)} onChange={event => onChange(department.code,
                            event.target.checked ? [...codes, option.value] : codes.filter(code => code !== option.value))} />{option.label}
                    </label>)}
            </div>;
        })}
    </fieldset>;
}

function initialValue(field: Field): Values[string] {
    if (field.kind === 'items' || isMulti(field.kind)) return [];
    return ({ flag: '0', owner: 'Owner', screenAnswer: 'FIDB', status: '1', center: '0' } as Record<string, string>)[field.kind] ?? '';
}

function isMulti(kind: string) {
    return ['centers', 'levels', 'workModes', 'employment', 'stages', 'scorecards', 'positions', 'taskItems', 'lines'].includes(kind);
}

function SetupFields({ fields, values, options, onChange, readOnly = false }: {
    fields: Field[]; values: Values; options: Detail['options']; onChange: (values: Values) => void; readOnly?: boolean;
}) {
    return <div className="grid gap-4 sm:grid-cols-2">
        {fields.map(field => <SetupField key={field.key} field={field} value={values[field.key] ?? initialValue(field)}
            options={options} sibling={values.code} readOnly={readOnly} onChange={value => onChange({
                ...values, [field.key]: value,
                ...(field.kind === 'taskGroup' ? { items: [] } : {}),
            })} />)}
    </div>;
}

function SetupField({ field, value, options, sibling, onChange, readOnly }: {
    field: Field; value: Values[string]; options: Detail['options']; sibling?: Values[string];
    onChange: (value: Values[string]) => void; readOnly: boolean;
}) {
    const [filter, setFilter] = useState('');
    const [starter, setStarter] = useState('');
    const { label, kind } = field;
    const text = typeof value === 'string' ? value : '';
    const choices = options[kind];
    if (kind === 'items') {
        const rows = value as Values[];
        const uniqueGroups = field.children.some(child => child.kind === 'taskGroup');
        const approverField = field.children.find(child => child.kind === 'approver');
        const selectedGroups = new Set(rows.map(row => row.code));
        const selectedApprovers = new Set(approverField ? rows.map(row => row[approverField.key]) : []);
        const availableGroups = (options.taskGroup ?? []).filter(option => !selectedGroups.has(option.value));
        const canAdd = !uniqueGroups || availableGroups.length > rows.filter(row => !row.code).length;
        return <fieldset className="grid gap-3 rounded-lg border border-slate-200 p-4! sm:col-span-2">
            <legend className="px-2! font-semibold">{label}</legend>
            {rows.map((item, index) => <section key={index} className="grid gap-3 rounded-md border border-slate-200 p-3!">
                <SetupFields fields={field.children} values={item} readOnly={readOnly} options={uniqueGroups ? { ...options,
                    taskGroup: (options.taskGroup ?? []).filter(option => option.value === item.code || !selectedGroups.has(option.value)),
                } : approverField ? { ...options,
                    approver: (options.approver ?? []).filter(option =>
                        option.value === item[approverField.key] || !selectedApprovers.has(option.value)),
                } : options}
                    onChange={update => onChange(rows.map((row, position) => position === index ? update : row))} />
                {!readOnly && <FormActions><Action action="delete" label={uniqueGroups ? 'Remove group' : 'Remove item'}
                    onClick={() => onChange(rows.filter((_, position) => position !== index))} /></FormActions>}
            </section>)}
            {!readOnly && <div><Action action="add" label={uniqueGroups ? 'Add task group' : 'Add item'} disabled={!canAdd} onClick={() => onChange([...rows,
                Object.fromEntries(field.children.map(child => [child.key, initialValue(child)]))])} /></div>}
        </fieldset>;
    }
    if (kind === 'html') return <fieldset className="grid gap-3 sm:col-span-2">
        <legend className="mb-2! font-semibold">{label}</legend>
        {readOnly ? <DocumentPreview title={label} html={text} /> : <>
        {!text && <TemplateGallery formats={documentFormats} searchable={false} onSelect={format => {
            setStarter(format.id);
            onChange(format.html);
        }} />}
        <DocumentEditor key={starter} label={label} initialHtml={text} fields={options.documentFields} onChange={onChange} />
        </>}
    </fieldset>;
    if (kind === 'singleCenter') {
        const centers = options.centers ?? [];
        const saved = Array.isArray(value) ? value.map(String) : [];
        const savedLabel = saved.map(code => centers.find(option => option.value === code)?.label ?? code).join(', ');
        if (readOnly) return <dl className="grid gap-1.5 text-sm">
            <dt className="font-medium">Cost center</dt><dd>{savedLabel || '—'}</dd>
        </dl>;
        const selected = saved.length === 1 ? saved[0] : '';
        return <label className="grid gap-1.5 text-sm font-medium">Cost center
            <SearchableSelect className={control} required value={selected}
                onChange={event => onChange(event.target.value ? [event.target.value] : [])}>
                <option value="">Select a cost center</option>
                {selected && !centers.some(option => option.value === selected) &&
                    <option value={selected} disabled>{selected} (saved)</option>}
                {centers.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
            </SearchableSelect>
            {saved.length > 1 && <span>Saved cost centers: {savedLabel}</span>}
        </label>;
    }
    if (isMulti(kind) && kind !== 'lines') {
        const checked = value as string[];
        const available = (choices ?? []).filter(option => kind !== 'taskItems' || option.group === sibling);
        const list = [...available, ...checked.filter(code => !available.some(item => item.value === code)).map(code => ({ value: code, label: code }))];
        return <fieldset className="grid gap-2 rounded-md border border-slate-200 p-3!">
            <legend className="px-1! font-medium">{label}</legend>
            {list.length > 6 && <input type="search" aria-label={`Search ${label}`} className={control} value={filter}
                onChange={event => setFilter(event.target.value)} />}
            <div className="grid max-h-44 gap-2 overflow-auto">
                {list.filter(option => `${option.label} ${option.value}`.toLowerCase().includes(filter.toLowerCase())).map(option =>
                    <label className="flex items-center gap-2 text-sm" key={option.value}>
                        <input type="checkbox" checked={checked.includes(option.value)} onChange={event => onChange(
                            event.target.checked ? [...checked, option.value] : checked.filter(code => code !== option.value))} />
                        {option.label}
                    </label>)}
                {!list.length && <span className="text-sm text-slate-500">No choices available</span>}
            </div>
        </fieldset>;
    }
    if (kind === 'flag') return <label className="flex items-center gap-2 text-sm">
        <input type="checkbox" checked={text === '1'} onChange={event => onChange(event.target.checked ? '1' : '0')} />{label}
    </label>;
    if (kind === 'lines') return <ChoiceLines label={label} value={value as string[]} onChange={onChange} />;
    return <label className="grid min-w-0 gap-1.5 text-sm font-medium">{label}
        {choices ? <SearchableSelect className={control} required value={text} onChange={event => onChange(event.target.value)}>
            <option value="">{`Select ${label.toLowerCase()}`}</option>
            {kind === 'center' && <option value="0">All cost centers in the department</option>}
            {text && text !== '0' && !choices.some(option => option.value === text) && <option value={text}>{text}</option>}
            {choices.map(option => <option key={option.value} value={option.value}>{option.label}</option>)}
        </SearchableSelect> : kind === 'textarea' ? <textarea className={control} rows={3} value={text}
            onChange={event => onChange(event.target.value)} /> : <input className={control} required readOnly={kind === 'department' || kind === 'readOnly'}
            type={kind === 'number' ? 'number' : 'text'} min={kind === 'number' ? 0 : undefined} value={text}
            onChange={event => onChange(event.target.value)} />}
    </label>;
}

function ChoiceLines({ label, value, onChange }: { label: string; value: string[]; onChange: (value: string[]) => void }) {
    return <label className="grid gap-1.5 text-sm font-medium">{label} (one per line)
        <textarea rows={3} className={control} value={value.join('\n')}
            onChange={event => onChange(event.target.value.split('\n'))} />
    </label>;
}
