import { useId, useState } from 'react';
import { api, errorMessage, useApi, type Row } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, Table } from '../shared/components';
import { SearchableSelect } from '../shared/SearchableSelect';

const query = { route: 'setupPayfactorSalaryBands' };
const columns = { positionCode: 'Code', positionName: 'Position', departmentName: 'Department',
    bandName: 'Salary band', min: 'Minimum', mid: 'Midpoint', max: 'Maximum' };
const currency = new Intl.NumberFormat();
type Band = { id: number; code: string; name: string; min: number; mid: number; max: number };
const positionKey = (row: Row) => JSON.stringify([row.positionCode, row.departmentCode]);

export function PayfactorSalaryBands({ csrf }: { csrf: string }) {
    const [revision, setRevision] = useState(0);
    const [editing, setEditing] = useState<{ positionKey?: string }>();
    const [message, setMessage] = useState('');
    const { data, error } = useApi<{ rows: Row[]; bands: Band[] }>('settings', query, revision);
    if (data && editing) return <SalaryBandForm initialPosition={editing.positionKey} rows={data.rows} bands={data.bands}
        csrf={csrf} onBack={() => setEditing(undefined)} onSaved={name => {
            setMessage(`Salary band mapped to ${name}.`);
            setEditing(undefined);
            setRevision(current => current + 1);
        }} />;
    return <>
        {message && <Notice>{message}</Notice>}
        {error ? <Notice error>{error}</Notice> : data ? <Table columns={columns} rows={data.rows}
            summary="Position salary bands" action={<Action action="add" label="Map Position Salary Band"
                onClick={() => { setMessage(''); setEditing({}); }} />}
            renderCell={(key, row) => {
                if (key === 'bandName') return row.bandName ? `${display(row.bandCode)} · ${display(row.bandName)}` : 'No salary band';
                if (key === 'min' || key === 'mid' || key === 'max') return row[key] == null ? '—' : currency.format(Number(row[key]));
            }}
            rowAction={row => <Action action="edit" onClick={() => {
                setMessage('');
                setEditing({ positionKey: positionKey(row) });
            }} />} /> : <Notice>Loading salary bands…</Notice>}
    </>;
}

function SalaryBandForm({ initialPosition, rows, bands, csrf, onBack, onSaved }: {
    initialPosition?: string; rows: Row[]; bands: Band[]; csrf: string; onBack: () => void; onSaved: (name: string) => void;
}) {
    const fieldId = useId();
    const [position, setPosition] = useState(initialPosition ?? '');
    const [bandId, setBandId] = useState('');
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const target = rows.find(row => positionKey(row) === position);
    const previousBandId = target?.bandId == null ? null : String(target.bandId);
    const band = bands.find(option => String(option.id) === bandId);
    const canSave = !!target && !!band && bandId !== previousBandId;
    const fieldClass = 'rbp-field w-full px-3! py-2!';
    const name = target ? display(target.positionName) : '';

    async function save() {
        if (!target || !band || !canSave) return;
        setBusy(true);
        setError('');
        try {
            await api('settings', query, { csrf, body: {
                mode: 'integrated', positionCode: target.positionCode, departmentCode: target.departmentCode, bandId, previousBandId,
            } });
            onSaved(name);
        } catch (failure) {
            setError(errorMessage(failure));
        } finally {
            setBusy(false);
        }
    }

    return <>
        <header className="mb-5! flex flex-wrap items-center justify-between gap-3">
            <h2 className="font-semibold text-pfcolor">Map Position Salary Band</h2>
            <Action action="back" onClick={onBack} disabled={busy} />
        </header>
        <form className="grid max-w-3xl gap-4" onSubmit={event => {
            event.preventDefault();
            if (canSave) { setError(''); setConfirm(true); }
        }}>
            <div className="grid min-w-0 gap-2">
                <label className="text-sm font-medium" id={`${fieldId}-position-label`} htmlFor={`${fieldId}-position`}>Position</label>
                <SearchableSelect id={`${fieldId}-position`} aria-labelledby={`${fieldId}-position-label`}
                    className={fieldClass} required value={position} onChange={event => {
                        setPosition(event.target.value);
                        setBandId('');
                    }}>
                    <option value="">Select position</option>
                    {rows.map(row => <option key={positionKey(row)} value={positionKey(row)}>
                        {display(row.positionName)} ({display(row.positionCode)}) · {display(row.departmentName ?? row.departmentCode)}
                    </option>)}
                </SearchableSelect>
            </div>
            <div className="grid min-w-0 gap-2">
                <label className="text-sm font-medium" id={`${fieldId}-band-label`} htmlFor={`${fieldId}-band`}>Salary band</label>
                <SearchableSelect id={`${fieldId}-band`} aria-labelledby={`${fieldId}-band-label`}
                    className={fieldClass} required disabled={!target || !bands.length} value={bandId}
                    onChange={event => setBandId(event.target.value)}>
                    <option value="">Select salary band</option>
                    {bands.map(option => <option key={option.id} value={String(option.id)}>
                        {`${option.code} · ${option.name.trim()} (${currency.format(option.min)}–${currency.format(option.max)})`}
                    </option>)}
                </SearchableSelect>
            </div>
            {target && <p className="text-sm text-slate-600">Current salary band{' '}
                {target.bandName ? `${display(target.bandCode)} · ${display(target.bandName)}` : '—'}</p>}
            {!bands.length && <Notice>No active salary bands are available in the Standalone catalog.</Notice>}
            {!rows.length && <Notice>No Payfactor positions are mapped to a department.</Notice>}
            {band && bandId === previousBandId && <Notice>This salary band is already mapped to the selected position.</Notice>}
            <FormActions>
                <Action action="cancel" onClick={onBack} />
                <Action action="save" submit disabled={!canSave} />
            </FormActions>
        </form>
        {confirm && band && <Confirm title={`Map ${band.code} to ${name}?`}
            busy={busy} error={error} onCancel={() => setConfirm(false)} onSave={save} />}
    </>;
}
