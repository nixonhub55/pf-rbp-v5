import { DocumentPreview, TemplateGallery, type DocumentFormat } from '../shared/TemplateGallery';
import { DocumentEditor } from '../shared/DocumentEditor';
import { useState } from 'react';
import { Link } from 'react-router-dom';
import { api, errorMessage, type Row, useApi } from '../app/api';
import { Action, Confirm, display, FormActions, Notice, Table } from '../shared/components';

const endpoint = 'job-posting';
const columns = { position: 'Position', departmentName: 'Department', salaryOffer: 'Salary offer',
    maxCount: 'Head count', requestDate: 'Date requested' };
type PostingDetail = { posting: Row; templates: DocumentFormat[]; draftHtml: string };

export function JobPosting({ route, csrf }: { route: string; csrf: string }) {
    const [id, setId] = useState('');
    const { data, error } = useApi<{ rows: Row[] }>(endpoint, { route });
    if (id) return <PostingReview key={id} {...{ id, route, csrf }} onBack={() => setId('')} />;
    if (error) return <Notice error>{error}</Notice>;
    if (!data) return <Notice>Loading posting queue…</Notice>;
    return <Table columns={columns} rows={data.rows} rowAction={row =>
        <Action action="save" label="Review requisition" onClick={() => setId(String(row.id))} />} />;
}

function PostingReview({ id, route, csrf, onBack }: { id: string; route: string; csrf: string; onBack: () => void }) {
    const { data, error } = useApi<PostingDetail>(endpoint, { route, id });
    const [selected, setSelected] = useState('');
    const [editedHtml, setEditedHtml] = useState<string>();
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const [failure, setFailure] = useState('');
    const [saved, setSaved] = useState(false);
    const draft = route === 'draftPosting';
    const format = data?.templates.find(template => template.id === selected);
    const action = draft ? 'Mark as posted' : 'Save as draft';
    async function save() {
        setBusy(true);
        try {
            await api(endpoint, { route }, { csrf, body: { id, templateId: selected, documentHtml: editedHtml } });
            setSaved(true);
            window.dispatchEvent(new Event('rbp-requisition-changed'));
            setConfirm(false);
        } catch (problem) {
            setFailure(errorMessage(problem));
        } finally {
            setBusy(false);
        }
    }
    if (saved) return <Notice>{draft ? 'Posting marked as posted.' : 'Posting saved as a draft.'}{' '}
        <Link className="font-semibold underline" to={draft ? '/postedPosting' : '/draftPosting'}>
            {draft ? 'View posted jobs' : 'View drafts'}</Link>
    </Notice>;
    return <>
        <div className="mb-4! flex items-center justify-between">
            <h2 className="font-semibold text-pfcolor">Review requisition</h2>
            <Action action="back" onClick={onBack} />
        </div>
        {error ? <Notice error>{error}</Notice> : !data ? <Notice>Loading requisition…</Notice> : <>
            <dl className="mb-4! grid gap-3 sm:grid-cols-2">
                {Object.entries({ ...columns, hiringManager: 'Hiring manager', location: 'Location' })
                    .map(([key, label]) => <div key={key}><dt className="text-sm text-slate-600">{label}</dt><dd>{display(data.posting[key])}</dd></div>)}
            </dl>
            {!draft && <div className="grid gap-3">
                <h3 className="font-semibold text-pfcolor">Choose a posting template</h3>
                <TemplateGallery formats={data.templates} selected={selected} onSelect={template => {
                    if (template.id !== selected) {
                        setSelected(template.id);
                        setEditedHtml(undefined);
                    }
                }} />
            </div>}
            {format && <div className="mt-4! grid gap-2">
                <h3 className="font-semibold text-pfcolor">{format.name}</h3>
                <DocumentEditor key={format.id} label={`Edit ${format.name}`} initialHtml={format.html} onChange={setEditedHtml} />
            </div>}
            {draft && data.draftHtml && <DocumentPreview title="Draft posting preview" html={data.draftHtml} />}
            <FormActions><Action action="save" label={action} disabled={!draft && !format}
                onClick={() => { setFailure(''); setConfirm(true); }} /></FormActions>
        </>}
        {confirm && <Confirm title={draft ? 'Mark this draft as posted?' : 'Save this posting as a draft?'}
            onCancel={() => setConfirm(false)} onSave={save} busy={busy} error={failure} />}
    </>;
}
