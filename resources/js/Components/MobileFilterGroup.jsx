import { Search, SlidersHorizontal } from 'lucide-react';
import { router, usePage } from '@inertiajs/react';
import SearchableCombobox from './SearchableCombobox';
import SearchField from './SearchField';
import { Children, cloneElement, isValidElement, useEffect, useLayoutEffect, useRef, useState } from 'react';

// Pages supply fields in both flat and grouped layouts. Keep labelled fields
// intact, unwrap layout-only containers, and render actions in one shared row.
function filterFields(children) {
    return Children.toArray(children).flatMap((child) => {
        if (!isValidElement(child)) return [child];
        if (child.type === 'button' && child.props.type === 'submit') return [];
        if (child.type === SearchableCombobox && ['kantor', 'office', 'kode_cabang'].includes(child.props.name)
            && !child.props.required && !child.props.disabled) {
            return [cloneElement(child, { emptyLabel: 'Semua kantor / Konsolidasi' })];
        }
        if (child.type === 'div') {
            const content = Children.toArray(child.props.children);
            const isField = content.some((item) => isValidElement(item) && ['label', 'input', 'select', 'textarea'].includes(item.type));
            if (!isField) return filterFields(child.props.children);
        }
        return [child];
    });
}

export default function MobileFilterGroup({ id, activeCount = 0, children, toggleClassName = '', fieldsClassName = '' }) {
    const { additionalFilters = [], errors = {} } = usePage().props;
    const fields = filterFields(children);
    const searchFields = fields.filter((field) => isValidElement(field) && field.type === SearchField);
    const panelFields = fields.filter((field) => !isValidElement(field) || field.type !== SearchField);
    activeCount = Math.max(0, activeCount - searchFields.filter((field) => Boolean(field.props.value ?? field.props.defaultValue)).length);
    const appliedValues = JSON.stringify(additionalFilters.map(({ name, value }) => [name, value]));
    const [draftValues, setDraftValues] = useState(() => Object.fromEntries(JSON.parse(appliedValues)));
    useEffect(() => { setDraftValues(Object.fromEntries(JSON.parse(appliedValues))); }, [appliedValues]);

    function changeAdditionalFilter(name, value) {
        setDraftValues((current) => ({ ...current, [name]: value,
            ...(name === 'kantor' ? { divisi: '', filter_jabatan: '' } : {}),
            ...(name === 'divisi' ? { filter_jabatan: '' } : {}),
        }));
    }

    function optionsFor(field) {
        return field.options.filter((option) => !field.dependencies?.length || !option.scopes || option.scopes.some((scope) => field.dependencies.every((name) => !draftValues[name] || String(scope[name]) === String(draftValues[name]))));
    }
    activeCount += additionalFilters.filter((field) => String(field.value ?? '') !== '').length;
    const [open, setOpen] = useState(activeCount > 0);
    const toggleRef = useRef(null);

    function resetFilters() {
        const form = toggleRef.current?.closest('form');
        const url = new URL(window.location.href);
        const contextKeys = new Set(['tab', 'view', 'stage', 'per_page', 'uid']);
        const params = {};
        for (const [key, value] of url.searchParams) {
            if (key !== 'page') params[key] = contextKeys.has(key) ? value : '';
        }
        for (const [key, value] of new FormData(form)) {
            if (key !== 'page') params[key] = contextKeys.has(key) ? value : '';
        }
        router.get(url.pathname, params, { preserveState: false, preserveScroll: true });
    }

    useLayoutEffect(() => {
        const toggle = toggleRef.current;
        const form = toggle?.closest('form');
        const shell = form?.closest(
            'section, .simpeg-card, .simpeg-card-soft, .simpeg-form-card, .simpeg-filter-shell, .simpeg-filter-only-shell, .simpeg-audit-filter-card, .simpeg-quota-filter-card, .employees-index-filter-box, .simpeg-table-controls, .employees-index-controls',
        ) || form?.parentElement;

        if (!form || !shell) {
            return;
        }

        form.classList.add('simpeg-unified-filter-form');

        shell.classList.add('simpeg-filter-list-shell');

        // Older list pages still put the filter and table in one card wrapper.
        // Flatten only that wrapper at runtime; the table surface is styled by
        // the shared list rules on its own direct child.
        const flatten = (element, styles) => {
            Object.entries(styles).forEach(([property, value]) => {
                element.style.setProperty(property, value, 'important');
            });
        };

        flatten(shell, {
            'box-sizing': 'border-box',
            width: '100%',
            'max-width': '100%',
            'min-width': '0',
            height: 'auto',
            'min-height': '0',
            margin: '0 0 1.25rem',
            padding: '0',
            overflow: 'visible',
            border: '0',
            'border-radius': '0',
            background: 'transparent',
            'background-color': 'transparent',
            'box-shadow': 'none',
        });

        flatten(form, {
            display: 'grid',
            'grid-template-columns': searchFields.length ? 'minmax(0, 1fr) auto' : 'minmax(0, 1fr)',
            'box-sizing': 'border-box',
            width: '100%',
            'max-width': '100%',
            'min-width': '0',
            height: 'auto',
            'min-height': '0',
            margin: '0 0 1rem',
            padding: '0',
            border: '0',
            'border-radius': '0',
            background: 'transparent',
            'background-color': 'transparent',
            'box-shadow': 'none',
        });

        // Legacy selectors put the trigger in column 2. That creates an
        // implicit grid track even when the form declares only one column;
        // the panel's 1 / -1 span then stops before that extra track.
        flatten(toggle, {
            'grid-column': searchFields.length ? '2' : '1 / -1',
            'grid-row': '1',
            'justify-self': 'end',
        });
    }, [searchFields.length]);

    return (
        <>
            {searchFields.length > 0 && <div className="simpeg-list-search-toolbar">
                {searchFields.map((field) => cloneElement(field, { hideLabel: true, className: 'simpeg-list-search-field' }))}
                <button type="submit" aria-label="Cari" className="simpeg-primary simpeg-list-search-submit">
                    <Search aria-hidden="true" size={18} strokeWidth={1.8} />
                    <span>Cari</span>
                </button>
            </div>}
            <button
                type="button"
                ref={toggleRef}
                className={`simpeg-mobile-filter-toggle simpeg-filter-dropdown-trigger simpeg-unified-filter-trigger simpeg-utility ${toggleClassName}`.trim()}
                aria-expanded={open}
                aria-controls={id}
                onClick={() => setOpen((current) => !current)}
            >
                <SlidersHorizontal aria-hidden="true" className="h-4 w-4" />
                <span>Filter</span>
                {activeCount > 0 && (
                    <span
                        className="simpeg-filter-active-count"
                        style={{
                            backgroundColor: '#0D5FE0',
                            borderColor: '#0D5FE0',
                            color: '#FFFFFF',
                            WebkitTextFillColor: '#FFFFFF',
                        }}
                    >
                        {activeCount}
                    </span>
                )}
            </button>
            <div id={id} className={`simpeg-mobile-filter-fields simpeg-filter-dropdown-panel simpeg-unified-filter-panel ${open ? 'is-open' : ''} ${fieldsClassName}`.trim()}>
                <div className="simpeg-filter-fields-grid">
                    {panelFields}
                    {additionalFilters.map((field) => field.type !== 'select' ? <div key={field.name} className={field.name === 'tanggal_dari' ? 'simpeg-filter-date-start' : undefined}>
                        <label htmlFor={`${id}-${field.name}`} className="simpeg-muted mb-2 block text-xs font-bold uppercase tracking-wide">{field.label}</label>
                        <input id={`${id}-${field.name}`} name={field.name} type={field.type === 'date' ? 'date' : 'search'} defaultValue={field.value} placeholder={field.type === 'text' ? field.label : undefined} aria-invalid={Boolean(errors[field.name])} aria-describedby={errors[field.name] ? `${id}-${field.name}-error` : undefined} className="simpeg-input h-11 w-full rounded-xl border px-3 text-sm" />
                        {errors[field.name] && <p id={`${id}-${field.name}-error`} role="alert" className="mt-1 text-xs font-semibold text-red-600">{errors[field.name]}</p>}
                    </div> : <SearchableCombobox key={field.name} id={`${id}-${field.name}`} name={field.name} label={field.label} value={draftValues[field.name] ?? field.value} onChange={(value) => changeAdditionalFilter(field.name, value)}
                        emptyLabel={['kantor', 'office', 'kode_cabang'].includes(field.name) ? 'Semua kantor / Konsolidasi' : undefined}
                        options={[{ value: '', label: `Semua ${field.label.toLowerCase()}` }, ...(field.value && !field.options.some((option) => String(option.value) === String(field.value)) ? [{ value: field.value, label: field.value }] : []), ...optionsFor(field)]}
                        placeholder={`Cari ${field.label.toLowerCase()}`} emptyMessage="Pilihan tidak ditemukan." error={errors[field.name]} />)}
                </div>
                <div className="simpeg-filter-actions-row">
                    <button type="button" onClick={resetFilters} className="simpeg-utility simpeg-filter-reset">Reset filter</button>
                    <button type="submit" className="simpeg-primary simpeg-filter-submit">Terapkan</button>
                </div>
            </div>
        </>
    );
}
