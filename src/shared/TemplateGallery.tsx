import { useState, type ReactNode } from 'react';
import { Icon, Notice } from './components';

export type DocumentFormat = { id: string; name: string; html: string; caption?: string };

export const documentFormats: DocumentFormat[] = [
    { id: 'blank', name: 'Blank document', html: '<p><br></p>' },
    { id: 'letter', name: 'Business letter', html: '<h1>Company name</h1><hr><p>Date</p><p>Dear recipient,</p><p>Enter your letter here.</p><p>Sincerely,</p><p>Sender name</p>' },
    { id: 'report', name: 'Sectioned document', html: '<h1>Document title</h1><p>Subtitle or summary</p><hr><h2>Overview</h2><p>Enter the overview here.</p><h2>Details</h2><p>Enter the details here.</p>' },
];

export function DocumentPreview({ title, html, thumbnail = false }: { title: string; html: string; thumbnail?: boolean }) {
    const policy = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:">';
    const style = '<style>html{background:white}body{margin:0;padding:7%;color:#17243a;font:16px/1.5 Georgia,serif;overflow-wrap:anywhere}h1,h2,h3{color:#123a60}img,table{max-width:100%}table{border-collapse:collapse}td,th{border:1px solid #94a3b8;padding:4px 8px}</style>';
    // Lay out the thumbnail at Letter size before scaling so text and tables keep their document widths.
    const printPage = '<style>html{overflow:hidden}body{box-sizing:border-box;min-height:1056px;padding:56px}</style>';
    return <iframe title={title} sandbox="" tabIndex={thumbnail ? -1 : undefined} aria-hidden={thumbnail || undefined}
        className={thumbnail
            ? 'pointer-events-none absolute inset-0 h-[1056px] w-[816px] max-w-none origin-top-left scale-[0.125] border-0 sm:scale-[0.1666667]'
            : 'min-h-80 w-full rounded-md border border-slate-200 bg-white'}
        srcDoc={policy + style + (thumbnail ? printPage : '') + html} loading={thumbnail ? 'lazy' : undefined} />;
}

export function TemplateGallery({ formats, selected, onSelect, action, searchable = true }: {
    formats: DocumentFormat[]; selected?: string | string[]; onSelect: (format: DocumentFormat) => void;
    action?: ReactNode; searchable?: boolean;
}) {
    const [search, setSearch] = useState('');
    const query = search.trim().toLowerCase();
    const visible = formats.filter(format => `${format.name} ${format.caption ?? ''}`.toLowerCase().includes(query));
    const isSelected = (id: string) => Array.isArray(selected) ? selected.includes(id) : selected === id;
    return <section className="grid gap-4" aria-label="Template gallery">
        {(searchable || action) && <div className="flex flex-wrap items-center justify-between gap-3">
            {searchable && <input className="rbp-field w-full px-3! py-2! sm:max-w-xs" type="search"
                aria-label="Search templates" placeholder="Search templates…" value={search}
                onChange={event => setSearch(event.target.value)} />}
            {action}
        </div>}
        {visible.length ? <ul className="grid grid-cols-[repeat(auto-fill,7.5rem)] gap-3 sm:grid-cols-[repeat(auto-fill,10rem)]">
            {visible.map(format => <li key={format.id} className={`relative grid content-start gap-2 rounded-lg border bg-slate-50 p-2! sm:p-3! ${isSelected(format.id) ? 'border-pfcolor ring-2 ring-sky-100' : 'border-slate-200'}`}>
                <div className="relative grid h-[132px] w-[102px] place-items-center justify-self-center overflow-hidden bg-white ring-1 ring-slate-200 sm:h-44 sm:w-[136px]">
                    {format.html ? <DocumentPreview title={format.name} html={format.html} thumbnail /> : <Icon name="bi-file-earmark-text" />}
                </div>
                <div className="min-w-0 text-center">
                    <p className="wrap-anywhere text-xs font-semibold text-pfcolor">{format.name}</p>
                    {format.caption && <p className="text-xs text-slate-600">{format.caption}</p>}
                </div>
                <button type="button" aria-label={format.name} aria-pressed={isSelected(format.id)}
                    className="absolute inset-0 rounded-lg hover:bg-sky-100/15 focus-visible:ring-2 focus-visible:ring-pfcolor"
                    onClick={() => onSelect(format)} />
            </li>)}
        </ul> : <Notice>No templates found.</Notice>}
    </section>;
}
