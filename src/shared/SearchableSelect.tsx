import { Children, isValidElement, useEffect, useId, useRef, useState, type ComponentPropsWithoutRef } from 'react';

type Props = ComponentPropsWithoutRef<'select'>;

export function SearchableSelect({ children, className, value, defaultValue, onChange, disabled, id, ...props }: Props) {
    const listId = useId();
    const select = useRef<HTMLSelectElement>(null);
    const trigger = useRef<HTMLButtonElement>(null);
    const search = useRef<HTMLInputElement>(null);
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [index, setIndex] = useState(-1);
    const [selection, setSelection] = useState(String(defaultValue ?? ''));
    const selected = String(value ?? selection);
    const options = Children.toArray(children).flatMap(child => {
        if (!isValidElement<ComponentPropsWithoutRef<'option'>>(child) || child.type !== 'option') return [];
        const label = Children.toArray(child.props.children).join('');
        return [{ value: String(child.props.value ?? label), label, disabled: child.props.disabled }];
    });
    const matches = options.filter(option => !option.disabled &&
        `${option.label} ${option.value}`.toLowerCase().includes(query.trim().toLowerCase()));

    useEffect(() => {
        if (open) search.current?.focus();
    }, [open]);
    useEffect(() => {
        if (index >= 0) document.getElementById(`${listId}-${index}`)?.scrollIntoView({ block: 'nearest' });
    }, [index, listId]);

    function show() {
        setQuery('');
        setIndex(-1);
        setOpen(true);
    }
    function close() {
        trigger.current?.focus();
        setOpen(false);
    }
    function choose(next: string) {
        const element = select.current;
        if (element && element.value !== next) {
            element.value = next;
            element.dispatchEvent(new Event('change', { bubbles: true }));
        }
        close();
    }

    return <span className="rbp-select" onBlur={event => {
        if (!event.currentTarget.contains(event.relatedTarget)) setOpen(false);
    }}>
        <button ref={trigger} id={id} type="button" role="combobox" aria-expanded={open} aria-haspopup="listbox"
            aria-controls={open ? listId : undefined} aria-required={props.required} aria-label={props['aria-label']} aria-labelledby={props['aria-labelledby']}
            disabled={disabled} className={`${className ?? 'rbp-field'} rbp-select-trigger`}
            onClick={() => open ? close() : show()} onKeyDown={event => {
                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    show();
                }
            }}>
            <span>{options.find(option => option.value === selected)?.label ?? 'Select an option'}</span>
            <i className="bi bi-chevron-down" aria-hidden="true" />
        </button>
        <select {...props} ref={select} disabled={disabled} className="rbp-select-native" tabIndex={-1} aria-hidden="true"
            value={value} defaultValue={defaultValue} onChange={event => {
                setSelection(event.target.value);
                onChange?.(event);
            }} onInvalid={event => {
                event.preventDefault();
                show();
            }}>{children}</select>
        {open && <span className="rbp-select-popup">
            <input ref={search} className="rbp-field rbp-select-search" aria-label="Search options"
                aria-controls={listId} aria-activedescendant={index < 0 ? undefined : `${listId}-${index}`} placeholder="Search options…" value={query}
                onChange={event => { setQuery(event.target.value); setIndex(-1); }}
                onKeyDown={event => {
                    if (event.key === 'Escape') {
                        event.preventDefault();
                        close();
                    } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                        event.preventDefault();
                        if (matches.length) setIndex(current => event.key === 'ArrowDown'
                            ? (current + 1) % matches.length : current <= 0 ? matches.length - 1 : current - 1);
                    } else if (event.key === 'Enter') {
                        event.preventDefault();
                        const match = matches[index < 0 ? 0 : index];
                        if (match) choose(match.value);
                    }
                }} />
            <span className="rbp-select-options" role="listbox" id={listId} aria-label="Options">
                {matches.map((option, i) => <button key={option.value} id={`${listId}-${i}`} type="button"
                    role="option" aria-selected={selected === option.value} tabIndex={-1}
                    className={i === index ? 'is-active' : ''} onMouseDown={event => event.preventDefault()}
                    onClick={() => choose(option.value)}>{option.label}</button>)}
            </span>
            {!matches.length && <span className="rbp-select-empty" role="status">No matching options</span>}
        </span>}
    </span>;
}
