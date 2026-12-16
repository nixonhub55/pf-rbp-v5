import { useState, type FormEvent } from 'react';
import { api, errorMessage, useApi } from '../app/api';
import { Confirm, CsvDownload, Icon, Notice } from '../shared/components';

type MappingType = 'tracks' | 'titles';
type Reference = { code: string | number; label: string | null; departmentCode?: string };
const instructions: Record<MappingType, string> = {
    tracks: 'Use one row per position and level. Repeat the position code for additional levels.',
    titles: 'Use one row per job title, employment type, level, and cost center assignment. Use the cost center ID from the reference file.',
};

export function PositionMappingUpload({ mapping, csrf, onImported }: {
    mapping: MappingType; csrf: string; onImported: () => void;
}) {
    const [open, setOpen] = useState(false);
    const filePrefix = `position-${mapping}`;
    const { data, error } = useApi<{ headers: string[]; references: Record<string, Reference[]> }>('position-mapping-upload', { mapping });
    const references = Object.entries(data?.references ?? {}).flatMap(([field, values]) =>
        values.map(value => [field, value.code, value.label, value.departmentCode]));
    return <div className="mb-4!">
        <div className="flex flex-wrap gap-2">
            <button type="button" aria-expanded={open} disabled={!data} onClick={() => setOpen(value => !value)}
                className="rbp-action inline-flex items-center gap-2 rounded-md border border-slate-300 px-3! py-2! text-sm font-semibold text-pfcolor disabled:opacity-60">
                Upload mappings <Icon name="bi-upload" />
            </button>
            {data && <>
                <CsvDownload headers={data.headers} filename={`${filePrefix}-template.csv`} />
                {references.length > 0 && <CsvDownload headers={['field', 'code', 'label', 'departmentCode']} rows={references}
                    filename={`${filePrefix}-reference-codes.csv`} label="Download reference codes" />}
            </>}
        </div>
        {error && <Notice error>{error}</Notice>}
        {open && data && <UploadForm mapping={mapping} csrf={csrf} onImported={onImported} />}
    </div>;
}

function UploadForm({ mapping, csrf, onImported }: { mapping: MappingType; csrf: string; onImported: () => void }) {
    const [file, setFile] = useState<File>();
    const [fileKey, setFileKey] = useState(0);
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [message, setMessage] = useState('');
    const [failure, setFailure] = useState('');
    function submit(event: FormEvent<HTMLFormElement>) {
        event.preventDefault();
        setMessage('');
        setFailure('');
        if (!file || file.size === 0 || file.size > 262144) {
            setFailure('Choose a CSV file up to 256 KB.');
            return;
        }
        setConfirm(true);
    }
    async function upload() {
        if (!file) return;
        setBusy(true);
        setFailure('');
        try {
            const result = await api<{ added: number; skipped: number }>('position-mapping-upload', { mapping },
                { csrf, body: { csv: await file.text() } });
            setConfirm(false);
            setMessage(`${result.added} added. ${result.skipped} already present.`);
            setFile(undefined);
            setFileKey(key => key + 1);
            onImported();
        } catch (error) {
            setFailure(errorMessage(error));
        } finally {
            setBusy(false);
        }
    }
    return <form onSubmit={submit} className="mt-3! space-y-3! rounded-xl border border-slate-200 p-4!">
        <p className="text-sm text-slate-600">{instructions[mapping]}</p>
        <div className="flex flex-wrap items-end gap-3">
            <label className="grid min-w-0 gap-1.5 text-sm font-medium">
                CSV file
                <input key={fileKey} type="file" required accept=".csv,text/csv" disabled={busy} className="rbp-field max-w-full px-3! py-2!"
                    onChange={event => setFile(event.target.files?.[0])} />
            </label>
            <button type="submit" disabled={!file || busy} className="rbp-action rounded-md bg-pfcolor px-3! py-2! text-sm font-semibold text-white disabled:opacity-60">Import CSV</button>
        </div>
        {failure && !confirm && <Notice error>{failure}</Notice>}
        {message && <Notice>{message}</Notice>}
        {confirm && <Confirm title="Import these CSV records?" onCancel={() => setConfirm(false)}
            onSave={upload} busy={busy} error={failure} />}
    </form>;
}
