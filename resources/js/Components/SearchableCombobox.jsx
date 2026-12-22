import { useEffect, useMemo, useRef, useState } from 'react';
import { Check, ChevronDown, Search, X } from 'lucide-react';
import { createPortal } from 'react-dom';

const defaultOptionValue = (option) => option.value ?? option;
const defaultOptionLabel = (option) => option.label ?? option;

export default function SearchableCombobox({
    id,
    name,
    label,
    value = '',
    options: sourceOptions = [],
    onChange,
    optionValue: sourceOptionValue = defaultOptionValue,
    optionLabel: sourceOptionLabel = defaultOptionLabel,
    optionDescription: sourceOptionDescription,
    emptyLabel,
    placeholder = 'Cari pilihan',
    emptyMessage = 'Pilihan tidak ditemukan.',
    required = false,
    disabled = false,
    error,
    description,
    className = '',
    searchable = true,
    maxOptions = Infinity,
}) {
    const options = useMemo(() => emptyLabel === undefined || required || disabled ? sourceOptions : [
        { __comboboxAll: true },
        ...sourceOptions.filter((option) => String(sourceOptionValue(option)) !== ''),
    ], [sourceOptions, sourceOptionValue, emptyLabel, required, disabled]);
    const optionValue = (option) => option?.__comboboxAll ? '' : sourceOptionValue(option);
    const optionLabel = (option) => option?.__comboboxAll ? emptyLabel : sourceOptionLabel(option);
    const optionDescription = sourceOptionDescription
        ? (option) => option?.__comboboxAll ? '' : sourceOptionDescription(option)
        : undefined;
    const [internalValue, setInternalValue] = useState(String(value ?? ''));
    const [query, setQuery] = useState('');
    const [isOpen, setIsOpen] = useState(false);
    const [activeIndex, setActiveIndex] = useState(0);
    const anchorRef = useRef(null);
    const menuRef = useRef(null);
    const [menuPosition, setMenuPosition] = useState(null);
    const isControlled = onChange !== undefined;
    const selectedValue = String(isControlled ? value ?? '' : internalValue);
    const selected = options.find((option) => String(optionValue(option)) === selectedValue);
    const filteredOptions = useMemo(() => options.filter((option) => {
        const text = `${optionLabel(option)} ${optionValue(option)} ${optionDescription ? optionDescription(option) : ''}`.toLowerCase();
        return text.includes(query.trim().toLowerCase());
    }).slice(0, maxOptions + (options[0]?.__comboboxAll ? 1 : 0)), [options, optionLabel, optionValue, query, maxOptions]);

    useEffect(() => {
        if (!isControlled) setInternalValue(String(value ?? ''));
    }, [value, isControlled]);

    useEffect(() => {
        setActiveIndex(0);
    }, [query, options]);

    useEffect(() => {
        if (!isOpen || !anchorRef.current) {
            setMenuPosition(null);
            return undefined;
        }

        function updateMenuPosition() {
            const rect = anchorRef.current?.getBoundingClientRect();
            if (!rect) return;

            const viewportPadding = 12;
            const menuGap = 8;
            const viewport = window.visualViewport;
            const viewportTop = viewport?.offsetTop || 0;
            const viewportBottom = viewportTop + (viewport?.height || window.innerHeight);
            const inDialog = anchorRef.current?.closest('dialog[open]');
            const bottomNav = inDialog ? null : document.querySelector('.simpeg-mobile-bottom-nav');
            const bottomNavRect = bottomNav?.getBoundingClientRect();
            const usableBottom = bottomNavRect?.height > 0
                ? Math.min(viewportBottom, bottomNavRect.top)
                : viewportBottom;
            const menuMaxHeight = Math.min(256, Math.max(64, usableBottom - viewportTop - (viewportPadding * 2)));
            const stickyHeader = inDialog ? null : document.querySelector('.simpeg-header');
            const stickyHeaderRect = stickyHeader?.getBoundingClientRect();
            const protectedTop = stickyHeaderRect && stickyHeaderRect.top <= viewportPadding
                ? Math.max(viewportTop + viewportPadding, stickyHeaderRect.bottom + 4)
                : viewportTop + viewportPadding;
            const spaceBelow = usableBottom - Math.max(rect.bottom, protectedTop) - viewportPadding;
            const spaceAbove = Math.max(0, rect.top - protectedTop);
            const estimatedMenuHeight = Math.min(menuMaxHeight, Math.max(96, (filteredOptions.length * 48) + 8));
            const showAbove = spaceBelow < estimatedMenuHeight && spaceAbove > spaceBelow;
            const availableHeight = Math.max(64, Math.min(estimatedMenuHeight, showAbove ? spaceAbove : spaceBelow));
            const top = showAbove
                ? Math.max(protectedTop, rect.top - menuGap - availableHeight)
                : Math.max(protectedTop, Math.min(usableBottom - viewportPadding - availableHeight, Math.max(rect.bottom + menuGap, protectedTop)));
            const width = Math.min(rect.width, window.innerWidth - (viewportPadding * 2));
            const left = Math.min(Math.max(viewportPadding, rect.left), window.innerWidth - viewportPadding - width);

            setMenuPosition({ position: 'fixed', top, left, width, maxHeight: availableHeight, zIndex: 1000 });
        }

        function closeOnPageScroll(event) {
            if (menuRef.current?.contains(event.target)) return;
            setIsOpen(false);
        }

        updateMenuPosition();
        window.addEventListener('resize', updateMenuPosition);
        window.visualViewport?.addEventListener('resize', updateMenuPosition);
        window.visualViewport?.addEventListener('scroll', updateMenuPosition);
        window.addEventListener('scroll', closeOnPageScroll, true);

        return () => {
            window.removeEventListener('resize', updateMenuPosition);
            window.visualViewport?.removeEventListener('resize', updateMenuPosition);
            window.visualViewport?.removeEventListener('scroll', updateMenuPosition);
            window.removeEventListener('scroll', closeOnPageScroll, true);
        };
    }, [isOpen, filteredOptions.length]);

    function setSelectedValue(nextValue) {
        if (!isControlled) {
            setInternalValue(nextValue);
        }
        onChange?.(nextValue);
    }

    function openList() {
        setQuery('');
        setIsOpen(true);
        setActiveIndex(0);
    }

    function chooseOption(option) {
        const nextValue = String(optionValue(option));
        setSelectedValue(nextValue);
        setQuery(String(optionLabel(option)));
        setIsOpen(false);
        setActiveIndex(0);
    }

    function handleChange(event) {
        const nextQuery = event.target.value;
        setQuery(nextQuery);
        setIsOpen(true);
        setActiveIndex(0);
    }

    function handleKeyDown(event) {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setIsOpen(true);
            setActiveIndex((index) => Math.min(index + 1, Math.max(filteredOptions.length - 1, 0)));
        }

        if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveIndex((index) => Math.max(index - 1, 0));
        }

        if (event.key === 'Enter' && isOpen) {
            event.preventDefault();
            if (filteredOptions[activeIndex]) chooseOption(filteredOptions[activeIndex]);
        }

        if (event.key === 'Escape') {
            if (isOpen) {
                event.preventDefault();
                event.stopPropagation();
            }
            setIsOpen(false);
            setQuery(selected ? String(optionLabel(selected)) : '');
        }
    }

    return (
        <div className={className}>
            {label && <label htmlFor={id} className={`simpeg-muted mb-2 block text-xs font-bold uppercase tracking-wide ${error ? 'simpeg-label-error' : ''}`}>
                {label}{required && <span className="text-red-600"> *</span>}
                {error && <span className="ml-2 inline-flex rounded-full bg-red-100 px-2 py-0.5 text-[10px] font-extrabold uppercase tracking-wide text-red-700">Perlu diperiksa</span>}
            </label>}
            <div ref={anchorRef} className="relative">
                {searchable ? <>
                    <Search aria-hidden="true" className="simpeg-subtle pointer-events-none absolute left-3 top-1/2 z-10 h-4 w-4 -translate-y-1/2" />
                    <input
                        id={id}
                        role="combobox"
                        aria-autocomplete="list"
                        aria-controls={`${id}-options`}
                        aria-expanded={isOpen}
                        aria-invalid={Boolean(error)}
                        autoComplete="off"
                        disabled={disabled}
                        required={required}
                        value={isOpen ? query : selected ? String(optionLabel(selected)) : ''}
                        onFocus={openList}
                        onChange={handleChange}
                        onKeyDown={handleKeyDown}
                        onBlur={() => window.setTimeout(() => setIsOpen(false), 150)}
                        placeholder={placeholder}
                        className={`simpeg-input h-11 w-full rounded-xl border pl-10 pr-20 text-sm font-normal outline-none transition focus:border-[var(--simpeg-primary)] focus:ring-4 focus:ring-[var(--simpeg-focus-ring)] disabled:cursor-not-allowed disabled:opacity-60 ${error ? 'simpeg-input-error border-red-500 focus:border-red-600 focus:ring-red-600/20' : ''}`}
                    />
                    <button type="button" aria-label={`Buka daftar ${label || 'pilihan'}`} disabled={disabled} onMouseDown={(event) => event.preventDefault()} onClick={() => (isOpen ? setIsOpen(false) : openList())} className="simpeg-utility absolute right-1 top-1/2 inline-flex h-9 w-9 -translate-y-1/2 items-center justify-center rounded-lg border-0 shadow-none focus:outline-none focus:ring-2 focus:ring-[var(--simpeg-focus-ring)] disabled:cursor-not-allowed disabled:opacity-50">
                        <ChevronDown aria-hidden="true" className={`h-4 w-4 transition-transform ${isOpen ? 'rotate-180' : ''}`} />
                    </button>
                </> : <button
                    id={id}
                    type="button"
                    role="combobox"
                    aria-controls={`${id}-options`}
                    aria-expanded={isOpen}
                    aria-invalid={Boolean(error)}
                    disabled={disabled}
                    onClick={() => (isOpen ? setIsOpen(false) : openList())}
                    onKeyDown={(event) => {
                        if (event.key === ' ') {
                            event.preventDefault();
                            if (isOpen && filteredOptions[activeIndex]) chooseOption(filteredOptions[activeIndex]);
                            else openList();
                        } else if (event.key === 'Enter' && !isOpen) {
                            event.preventDefault();
                            openList();
                        } else {
                            handleKeyDown(event);
                        }
                    }}
                    onBlur={() => window.setTimeout(() => setIsOpen(false), 150)}
                    className={`simpeg-input flex h-11 w-full items-center justify-between rounded-xl border px-3 text-left text-sm font-normal outline-none transition focus:border-[var(--simpeg-primary)] focus:ring-4 focus:ring-[var(--simpeg-focus-ring)] disabled:cursor-not-allowed disabled:opacity-60 ${error ? 'simpeg-input-error border-red-500 focus:border-red-600 focus:ring-red-600/20' : ''}`}
                >
                    <span className={`truncate font-normal ${selected ? 'simpeg-text' : 'simpeg-subtle'}`}>{selected ? String(optionLabel(selected)) : placeholder}</span>
                    <ChevronDown aria-hidden="true" className={`simpeg-subtle h-4 w-4 shrink-0 transition-transform ${isOpen ? 'rotate-180' : ''}`} />
                </button>}
                {isOpen && menuPosition && createPortal(
                    <div ref={menuRef} id={`${id}-options`} role="listbox" style={menuPosition} className="simpeg-combobox-menu max-h-64 overflow-y-auto rounded-xl border p-1 shadow-xl" onMouseDown={(event) => event.preventDefault()}>
                        {filteredOptions.length > 0 ? filteredOptions.map((option, index) => {
                            const optionId = String(optionValue(option));
                            const optionName = String(optionLabel(option));

                            return <button key={optionId} type="button" role="option" aria-selected={optionId === selectedValue} onClick={() => chooseOption(option)} className={`simpeg-combobox-option flex w-full items-start gap-3 rounded-lg px-3 py-2.5 text-left text-sm font-normal transition ${index === activeIndex ? 'simpeg-combobox-option-active' : ''}`}>
                                <span className="min-w-0 flex-1"><span className="simpeg-text block truncate font-normal">{optionName}</span>{optionDescription && <span className="simpeg-muted mt-0.5 block truncate text-xs font-normal">{optionDescription(option)}</span>}</span>
                                {optionId === selectedValue && <Check aria-hidden="true" className="simpeg-text mt-0.5 h-4 w-4 shrink-0" />}
                            </button>;
                        }) : <p className="simpeg-muted px-3 py-3 text-sm">{emptyMessage}</p>}
                    </div>,
                    anchorRef.current?.closest('dialog[open]') || document.body,
                )}
            </div>
            {!required && !disabled && selectedValue !== '' && searchable && <button type="button" aria-label={`Hapus pilihan ${label || 'filter'}`} onClick={() => { setSelectedValue(''); setQuery(''); setIsOpen(false); }} className="simpeg-utility mt-1 inline-flex min-h-8 items-center gap-1 rounded-lg px-2 text-xs"><X className="h-3 w-3" aria-hidden="true" />Hapus pilihan</button>}
            {name && <input type="hidden" name={name} value={selectedValue} disabled={disabled} />}
            {description && <p className="mt-1 text-xs text-slate-500">{description}</p>}
            {error && <p id={`${id}-error`} className="simpeg-field-error mt-1 text-xs font-semibold" role="alert">{error}</p>}
        </div>
    );
}

export function EmployeeCombobox({ employees = [], value = '', onChange, disabled = false, error, required = true, label = 'Pegawai', className = '', id = 'id_peg', placeholder = 'Cari nama atau ID pegawai' }) {
    return <SearchableCombobox
        id={id}
        name={id}
        label={label}
        value={value}
        options={employees}
        optionValue={(employee) => employee.id_peg}
        optionLabel={(employee) => employee.nama || 'Tanpa nama'}
        optionDescription={(employee) => `ID: ${employee.id_peg}`}
        placeholder={placeholder}
        emptyMessage="Pegawai tidak ditemukan."
        required={required}
        onChange={onChange}
        disabled={disabled}
        error={error}
        className={className}
    />;
}
