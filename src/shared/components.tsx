import { useEffect, useId, useRef, useState, type ReactNode } from 'react';
import type { Columns, Row } from '../app/api';

export function Icon({ name }: { name: string }) {
    return <i className={`bi ${name}`} aria-hidden="true" />;
}

export function SummaryCards({ counts }: { counts: Record<string, number> }) {
    const entries = Object.entries(counts);
    return <dl aria-label="Overview totals" className={`grid grid-cols-2 gap-3 ${entries.length > 2 ? 'sm:grid-cols-4' : ''}`}>
        {entries.map(([label, count]) => <div key={label} className="rounded-xl border border-slate-200 bg-white p-4!">
            <dt className="text-sm text-slate-600">{label}</dt>
            <dd className="text-2xl font-semibold tabular-nums text-pfcolor">{count.toLocaleString()}</dd>
        </div>)}
    </dl>;
}

export function CsvDownload({ headers, rows = [], filename, label = 'Download CSV template' }: {
    headers: string[];
    rows?: (string | number | null | undefined)[][];
    filename: string;
    label?: string;
}) {
    const csv = [headers, ...rows].map(row => row.map(cell => {
        const value = String(cell ?? '');
        const safeValue = /^[=+@\-\t\r]/.test(value) ? "'" + value : value;
        return '"' + safeValue.replaceAll('"', '""') + '"';
    }).join(',')).join('\r\n') + '\r\n';
    return <a href={'data:text/csv;charset=utf-8,' + encodeURIComponent('\uFEFF' + csv)} download={filename}
        className="rbp-action inline-flex items-center justify-center gap-2 rounded-md border border-slate-300 bg-white px-3! py-2! text-sm font-semibold text-pfcolor hover:bg-slate-50">
        {label} <Icon name="bi-download" />
    </a>;
}

const actions = {
    view: ['View details', 'bi-eye', 'border-slate-300! bg-white! text-pfcolor!'],
    edit: ['Edit', 'bi-pencil', 'border-slate-300! bg-white! text-pfcolor!'],
    add: ['Add', 'bi-plus-lg', 'border-pfcolor! bg-pfcolor! text-white!'],
    back: ['Back to list', 'bi-arrow-left', 'border-slate-300! bg-white! text-slate-700!'],
    cancel: ['Cancel', 'bi-x-lg', 'border-slate-300! bg-white! text-slate-700!'],
    save: ['Save', 'bi-check-lg', 'border-green-700! bg-green-700! text-white!'],
    delete: ['Delete', 'bi-trash3', 'border-red-600! bg-red-600! text-white!'],
} as const;

export function EditAvailability({ disabled, children }: { disabled?: boolean; children: ReactNode }) {
    return disabled ? <span className="inline-flex cursor-not-allowed [&_button]:pointer-events-none"
        title="Only the author can edit this item.">{children}</span> : <>{children}</>;
}

export function Action({ action, label: customLabel, onClick, disabled, submit }: {
    action: keyof typeof actions;
    label?: string;
    onClick?: () => void;
    disabled?: boolean;
    submit?: boolean;
}) {
    const [label, icon, colors] = actions[action];
    const button = <button type={submit ? 'submit' : 'button'} onClick={onClick} disabled={disabled}
        className={`rbp-action inline-flex shrink-0 items-center justify-center gap-2 rounded-md border px-3! py-2! text-sm font-semibold hover:brightness-95 disabled:opacity-60 ${colors}`}>
        {action === 'back' && <Icon name={icon} />}
        {customLabel ?? label}
        {action !== 'back' && <Icon name={icon} />}
    </button>;
    return action === 'edit' ? <EditAvailability disabled={disabled}>{button}</EditAvailability> : button;
}

export function Confirm({ title, warning, email, onCancel, onSave, busy, error }: {
    title: string; warning?: string; email?: string; onCancel: () => void;
    onSave: (sendEmail: boolean) => void; busy: boolean; error: string;
}) {
    const modal = useRef<HTMLDialogElement>(null);
    const [sendEmail, setSendEmail] = useState(true);
    const heading = useId();
    const description = useId();
    const emailDescription = useId();
    useEffect(() => modal.current?.showModal(), []);
    return <dialog ref={modal} role="alertdialog" aria-labelledby={heading} aria-describedby={warning ? description : undefined}
        onCancel={event => {
            event.preventDefault();
            if (!busy) onCancel();
        }} className="rbp-dialog fixed inset-0 m-auto! max-h-[90dvh] w-[min(92vw,24.5rem)] overflow-y-auto rounded-xl border border-slate-200 bg-white p-0! shadow-xl">
        <h2 id={heading} className="flex items-start gap-2.5 border-b border-slate-200 px-4! py-3.5! text-sm font-semibold text-slate-900">
            <span className={warning ? 'shrink-0 text-red-700' : 'shrink-0 text-pfcolor'}>
                <Icon name={warning ? 'bi-exclamation-triangle' : 'bi-question-circle'} />
            </span>
            <span className="min-w-0 wrap-anywhere">{title}</span>
        </h2>
        <div className="px-4! pb-3.5!">
            {warning && <p id={description} className="mt-4! rounded-md border border-amber-200 bg-amber-50 p-3! text-sm text-amber-950">{warning}</p>}
            {email && <div className="mt-4! space-y-2! text-sm">
                <label className="flex items-center gap-2">
                    <input type="checkbox" checked={sendEmail} disabled={busy}
                        aria-describedby={sendEmail ? emailDescription : undefined}
                        onChange={event => setSendEmail(event.target.checked)} />
                    Email the applicant
                </label>
                {sendEmail && <p id={emailDescription} className="rounded-md border border-blue-200 bg-blue-50 p-3! text-blue-950">{email}</p>}
            </div>}
            {error && <Notice error><span className="wrap-anywhere whitespace-pre-line">{error}</span></Notice>}
            <FormActions>
                <Action action="cancel" label={warning ? 'Cancel' : 'No'} onClick={onCancel} disabled={busy} />
                <Action action={warning ? 'delete' : 'save'} label={busy ? 'Working…' : warning ? 'Yes, I understand' : 'Yes'}
                    onClick={() => onSave(Boolean(email) && sendEmail)} disabled={busy} />
            </FormActions>
        </div>
    </dialog>;
}

export function Tabs({ labels, selected, onSelect, children, label = 'Tables', visible = true, framed = false }: {
    labels: string[]; selected: number; onSelect: (index: number) => void; children: ReactNode; label?: string; visible?: boolean; framed?: boolean;
}) {
    const id = useId();
    const tabBarClass = framed ? 'shrink-0 rounded-none! border-x-0! border-t-0!' : 'mb-4!';
    const tabs = <>
        <div role="tablist" aria-label={label} hidden={!visible} className={`rbp-tabs flex overflow-x-auto ${tabBarClass}`} onKeyDown={event => {
            const next = {
                ArrowRight: (selected + 1) % labels.length,
                ArrowLeft: (selected + labels.length - 1) % labels.length,
                Home: 0,
                End: labels.length - 1,
            }[event.key];
            if (next === undefined) return;
            event.preventDefault();
            onSelect(next);
            event.currentTarget.querySelectorAll<HTMLButtonElement>('button')[next]?.focus();
        }}>
            {labels.map((label, index) => <button key={label} type="button" role="tab" id={`${id}-${index}`}
                tabIndex={selected === index ? 0 : -1} aria-selected={selected === index} aria-controls={`${id}-panel`}
                className="shrink-0 px-4! py-2.5! text-sm font-semibold" onClick={() => onSelect(index)}>{label}</button>)}
        </div>
        <div role={visible ? 'tabpanel' : undefined} id={`${id}-panel`} aria-labelledby={visible ? `${id}-${selected}` : undefined}
            tabIndex={framed && visible ? 0 : undefined}
            className={framed ? 'min-h-0 min-w-0 flex-1 overflow-y-auto p-3! sm:p-4!' : undefined}>{children}</div>
    </>;
    return framed ? <div className="flex min-h-[min(16rem,50dvh)] max-h-[min(34rem,65dvh)] min-w-0 flex-col overflow-hidden rounded-lg border border-slate-200 bg-white">
        {tabs}
    </div> : tabs;
}

export function FormActions({ children }: { children: ReactNode }) {
    return <div className="mt-5! flex flex-wrap justify-end gap-2">{children}</div>;
}

export function Notice({ children, error = false }: { children: ReactNode; error?: boolean }) {
    return <p role={error ? 'alert' : 'status'} className={`my-2! rounded-lg p-3! text-sm ${error ? 'bg-red-50 text-red-800' : 'bg-slate-50 text-slate-600'}`}>{children}</p>;
}

export function display(value: Row[string] | undefined): string {
    if (value == null || value === '') return '—';
    if (typeof value !== 'string') return String(value);
    // Some Payfactor routines embed badges or line breaks in text values.
    return value.replace(/<br\s*\/?>|<\/(?:span|div|li|p)>/gi, ' ').replace(/<[^>]*>/g, '').trim() || '—';
}

export function Table({ columns, rows, summary, action, rowAction, onRowClick, renderCell }: {
    columns: Columns; rows: Row[]; summary?: string; action?: ReactNode; rowAction?: (row: Row) => ReactNode;
    onRowClick?: (row: Row) => void;
    renderCell?: (key: string, row: Row) => ReactNode;
}) {
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(0);
    const [pageSize, setPageSize] = useState<number | 'all'>(10);
    const [sort, setSort] = useState<{ key: string; direction: number }>();
    const keys = Object.keys(columns);
    const results = rows.filter(row => keys.some(key => display(row[key]).toLowerCase().includes(search.toLowerCase())));
    if (sort) {
        results.sort((a, b) => sort.direction * display(a[sort.key]).localeCompare(display(b[sort.key]), undefined, { numeric: true }));
    }
    const size = pageSize === 'all' ? Math.max(1, results.length) : pageSize;
    const last = Math.max(0, Math.ceil(results.length / size) - 1);
    const current = Math.min(page, last);
    return <section className="min-w-0">
        {(summary || action) && <div className="mb-5! flex items-center justify-between gap-3">
            <p className="text-sm text-slate-600">{summary}</p>{action}
        </div>}
        <div className="mb-3! flex flex-wrap items-center justify-between gap-3 text-sm text-slate-600">
            <label className="flex items-center gap-2">Show
                <select className="rbp-field px-2! py-1!" value={pageSize} onChange={event => {
                    const value = event.target.value;
                    setPageSize(value === 'all' ? 'all' : Number(value));
                    setPage(0);
                }}>
                    {[10, 25, 50].map(value => <option key={value}>{value}</option>)}
                    <option value="all">All</option>
                </select> entries
            </label>
            <input type="search" aria-label="Search table" placeholder="Search…" className="rbp-field px-3! py-2!"
                value={search} onChange={event => { setSearch(event.target.value); setPage(0); }} />
        </div>
        <div className="w-full overflow-x-auto rounded-lg border border-slate-200">
            <table className="rbp-table w-full min-w-[520px] border-collapse text-left text-sm">
                <thead><tr className="bg-slate-100 text-xs font-semibold text-slate-700">
                    {keys.map(key => <th key={key} scope="col" className="px-3! py-2!"
                        aria-sort={sort?.key === key ? (sort.direction === 1 ? 'ascending' : 'descending') : 'none'}>
                        <button type="button" onClick={() => setSort({ key, direction: sort?.key === key ? -sort.direction : 1 })}>{columns[key]}</button>
                    </th>)}
                    {rowAction && <th scope="col" className="w-16 px-3! py-2! text-center">Actions</th>}
                </tr></thead>
                <tbody className="text-slate-600">
                    {results.slice(current * size, (current + 1) * size).map((row, index) =>
                        <tr key={(current * size) + index} className={onRowClick ? 'cursor-pointer hover:bg-slate-50' : undefined}
                            onClick={onRowClick ? event => {
                                if (!(event.target instanceof Element) || !event.target.closest('button, a, input, select, textarea')) onRowClick(row);
                            } : undefined}>
                            {keys.map(key => <td key={key} className="px-3! py-2!">{renderCell?.(key, row) ?? display(row[key])}</td>)}
                            {rowAction && <td className="px-2! py-1! text-center">{rowAction(row)}</td>}
                        </tr>)}
                    {results.length === 0 && <tr><td colSpan={keys.length + Number(!!rowAction)} className="p-5! text-center">No records found.</td></tr>}
                </tbody>
            </table>
        </div>
        <div className="mt-3! flex flex-wrap items-center justify-between gap-2 text-sm text-slate-600">
            <span>{results.length === 0 ? '0 entries' : `${current * size + 1}–${Math.min((current + 1) * size, results.length)} of ${results.length} entries`}</span>
            {pageSize !== 'all' && <div className="flex gap-2">
                <button type="button" className="rbp-field px-2! py-1! disabled:opacity-50" disabled={current === 0} onClick={() => setPage(current - 1)}>Previous</button>
                <button type="button" className="rbp-field px-2! py-1! disabled:opacity-50" disabled={current === last} onClick={() => setPage(current + 1)}>Next</button>
            </div>}
        </div>
    </section>;
}

export function RecordCards({ columns, rows, summary, action, rowAction }: {
    columns: Columns; rows: Row[]; summary?: string; action?: ReactNode; rowAction?: (row: Row) => ReactNode;
}) {
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(0);
    const keys = Object.keys(columns);
    const title = ['title', 'positionName', 'name', 'departmentName', 'location', 'costName', 'type', 'rule'].find(key => keys.includes(key)) ?? keys[0];
    const matches = rows.filter(row => keys.some(key => display(row[key]).toLowerCase().includes(search.trim().toLowerCase())));
    const size = 12;
    const last = Math.max(0, Math.ceil(matches.length / size) - 1);
    const current = Math.min(last, page);
    return <section className="grid gap-4">
        {(summary || action) && <div className="flex flex-wrap items-center justify-between gap-3">
            <p className="text-sm text-slate-600">{summary}</p>{action}
        </div>}
        <input type="search" className="rbp-field w-full px-3! py-2! sm:max-w-xs" aria-label="Search records"
            placeholder="Search…" value={search} onChange={event => { setSearch(event.target.value); setPage(0); }} />
        {matches.length ? <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            {matches.slice(current * size, (current + 1) * size).map((row, index) =>
                <li key={current * size + index} className="grid min-w-0 content-start gap-3 rounded-xl border border-slate-200 bg-white p-4!">
                    <h3 className="break-words font-semibold text-pfcolor">{display(row[title])}</h3>
                    <dl className="grid gap-2 text-sm">{keys.filter(key => key !== title).map(key => <div key={key}>
                        <dt className="text-xs text-slate-600">{columns[key]}</dt>
                        <dd className="break-words">{display(row[key])}</dd>
                    </div>)}</dl>
                    {rowAction && <div>{rowAction(row)}</div>}
                </li>)}
        </ul> : <Notice>No records found.</Notice>}
        {last > 0 && <div className="flex items-center justify-between gap-2 text-sm text-slate-600">
            <span>{current * size + 1}–{Math.min((current + 1) * size, matches.length)} of {matches.length} records</span>
            <div className="flex gap-2">
                <button type="button" className="rbp-field px-2! py-1! disabled:opacity-50" disabled={current === 0} onClick={() => setPage(current - 1)}>Previous</button>
                <button type="button" className="rbp-field px-2! py-1! disabled:opacity-50" disabled={current === last} onClick={() => setPage(current + 1)}>Next</button>
            </div>
        </div>}
    </section>;
}
