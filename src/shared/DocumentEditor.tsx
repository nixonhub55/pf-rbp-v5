import { useRef, useState } from 'react';
import { Icon } from './components';

const sizes = ['10', '13', '16', '18', '24', '32', '48'];
const fonts = ['Arial', 'Calibri', 'Georgia', 'Tahoma', 'Times New Roman', 'Verdana'];
const control = 'rbp-field min-h-9 px-2! text-sm';
const button = 'inline-flex min-h-9 items-center gap-2 rounded-md border border-slate-300 bg-white px-2! text-slate-800 hover:bg-sky-50 focus-visible:ring-2 focus-visible:ring-pfcolor';

export function DocumentEditor({ label, initialHtml, fields = [], onChange }: {
    label: string;
    initialHtml: string;
    fields?: { value: string; label: string }[];
    onChange: (html: string) => void;
}) {
    const frame = useRef<HTMLIFrameElement>(null);
    const selection = useRef<Range | null>(null);
    const change = useRef(onChange);
    change.current = onChange;
    const [ready, setReady] = useState(false);
    const [rows, setRows] = useState(2);
    const [columns, setColumns] = useState(2);
    const [source] = useState(() => `<!doctype html><html lang="en"><head><meta charset="utf-8">
        <meta http-equiv="Content-Security-Policy" content="default-src 'none'; style-src 'unsafe-inline'; img-src data:">
        <style>
            html { background: #e9eef4; padding: 24px; }
            body { box-sizing: border-box; max-width: 816px; min-height: 420px; margin: auto; padding: clamp(16px, 6vw, 56px);
                background: white; color: #17243a; font: 16px/1.5 Georgia, serif; overflow-wrap: anywhere; outline: none;
                border: 1px solid #cbd5e1; box-shadow: 0 2px 6px #0001; }
            table { border-collapse: collapse; max-width: 100%; }
            td, th { border: 1px solid #94a3b8; min-width: 2em; padding: 4px 8px; }
        </style></head><body>${initialHtml || '<p><br></p>'}</body></html>`);

    function connect() {
        const doc = frame.current?.contentDocument;
        if (!doc?.body) return;
        doc.body.contentEditable = 'true';
        doc.body.setAttribute('role', 'textbox');
        doc.body.setAttribute('aria-label', label);
        doc.body.setAttribute('aria-multiline', 'true');
        doc.addEventListener('selectionchange', () => {
            const current = doc.getSelection();
            if (current?.rangeCount && doc.body.contains(current.getRangeAt(0).commonAncestorContainer)) {
                selection.current = current.getRangeAt(0).cloneRange();
            }
        });
        doc.body.addEventListener('input', () => change.current(doc.body.innerHTML));
        doc.body.addEventListener('paste', event => {
            event.preventDefault();
            doc.execCommand('insertText', false, event.clipboardData?.getData('text/plain') ?? '');
        });
        doc.body.addEventListener('drop', event => event.preventDefault());
        doc.body.addEventListener('keydown', event => {
            if (event.key === 'Tab' && !event.shiftKey) {
                const cell = doc.getSelection()?.anchorNode?.parentElement?.closest('td, th');
                const next = cell?.nextElementSibling ?? cell?.parentElement?.nextElementSibling?.firstElementChild;
                if (next) {
                    event.preventDefault();
                    doc.getSelection()?.collapse(next, 0);
                }
            }
        });
        setReady(true);
    }

    function edit(command: string, value?: string) {
        const doc = frame.current?.contentDocument;
        const current = doc?.getSelection();
        if (!doc || !current) return;
        doc.body.focus();
        const range = selection.current;
        if (range && doc.body.contains(range.commonAncestorContainer)) {
            current.removeAllRanges();
            current.addRange(range);
        } else {
            current.selectAllChildren(doc.body);
            current.collapseToEnd();
        }
        if ((command === 'insertField' || command === 'insertTable') && value) {
            const insertion = current.getRangeAt(0);
            const fragment = insertion.createContextualFragment(value);
            const last = fragment.lastChild;
            if (!last) return;
            if (command === 'insertTable') {
                let block = insertion.endContainer;
                while (block.parentNode && block.parentNode !== doc.body && block !== doc.body) block = block.parentNode;
                doc.body.insertBefore(fragment, block === doc.body ? doc.body.childNodes[insertion.endOffset] ?? null : block.nextSibling);
                current.collapse(last, 0);
            } else {
                insertion.deleteContents();
                insertion.insertNode(fragment);
                insertion.setStartAfter(last);
                insertion.collapse(true);
            }
        } else {
            doc.execCommand('styleWithCSS', false, 'true');
            doc.execCommand(command, false, value);
        }
        if (current.rangeCount) selection.current = current.getRangeAt(0).cloneRange();
        change.current(doc.body.innerHTML);
    }

    function insertTable() {
        const cells = '<td style="border:1px solid #94a3b8;padding:4px 8px;min-width:2em"><br></td>'.repeat(columns);
        edit('insertTable', `<table style="border-collapse:collapse"><tbody>${`<tr>${cells}</tr>`.repeat(rows)}</tbody></table><p><br></p>`);
    }

    return <section className="overflow-hidden rounded-lg border border-slate-300 bg-white" aria-label={label}>
        <div className="flex flex-wrap items-end gap-2 border-b border-slate-300 bg-slate-50 p-3!" role="group" aria-label="Document formatting">
            <select className={control} aria-label="Font" disabled={!ready} value="" onChange={event => edit('fontName', event.target.value)}>
                <option value="" disabled>Font</option>
                {fonts.map(font => <option key={font}>{font}</option>)}
            </select>
            <select className={control} aria-label="Font size" disabled={!ready} value="" onChange={event => edit('fontSize', event.target.value)}>
                <option value="" disabled>Size</option>
                {sizes.map((size, index) => <option key={size} value={index + 1}>{size} px</option>)}
            </select>
            {[
                ['bold', 'Bold', 'type-bold'], ['italic', 'Italic', 'type-italic'], ['underline', 'Underline', 'type-underline'],
                ['justifyLeft', 'Align left', 'text-left'], ['justifyCenter', 'Align center', 'text-center'],
                ['justifyRight', 'Align right', 'text-right'], ['justifyFull', 'Justify', 'justify'],
            ].map(([command, title, icon]) =>
                <button type="button" key={command} className={button} title={title} aria-label={title} disabled={!ready}
                    onClick={() => edit(command)}><Icon name={`bi-${icon}`} /></button>)}
            <div className="flex flex-wrap gap-2" role="group" aria-label="Table size">
                <select className={control} aria-label="Table rows" value={rows} onChange={event => setRows(Number(event.target.value))}>
                    {Array.from({ length: 10 }, (_, i) => <option key={i} value={i + 1}>{i + 1} rows</option>)}
                </select>
                <select className={control} aria-label="Table columns" value={columns} onChange={event => setColumns(Number(event.target.value))}>
                    {Array.from({ length: 8 }, (_, i) => <option key={i} value={i + 1}>{i + 1} columns</option>)}
                </select>
                <button type="button" className={button} disabled={!ready} onClick={insertTable}>
                    <Icon name="bi-table" /> Insert table
                </button>
            </div>
            {!!fields.length && <select className={control} aria-label="Insert template field" value="" disabled={!ready}
                onChange={event => edit('insertField', fields[Number(event.target.value)].value)}>
                <option value="" disabled>Insert template field</option>
                {fields.map((field, index) => <option key={index} value={index}>{field.label}</option>)}
            </select>}
        </div>
        <iframe ref={frame} title={label} sandbox="allow-same-origin" srcDoc={source} onLoad={connect}
            className="block h-[32rem] w-full" />
    </section>;
}
