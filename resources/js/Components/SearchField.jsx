import { Search, X } from 'lucide-react';
import { useId } from 'react';

export default function SearchField({ id, label, hideLabel = false, className = '', onClear, ...inputProps }) {
    const generatedId = useId();
    const inputId = id || generatedId;

    return <div className={`simpeg-mobile-filter-search min-w-0 ${className}`.trim()}>
        <label htmlFor={inputId} className={hideLabel ? 'sr-only' : 'simpeg-muted mb-2 block text-xs font-medium'}>{label}</label>
        <div className="simpeg-search-control">
            <Search aria-hidden="true" size={18} strokeWidth={1.8} />
            <input {...inputProps} id={inputId} type="search" spellCheck={false} className="simpeg-search-input" />
            {onClear && inputProps.value && <button type="button" className="simpeg-search-clear" aria-label={`Hapus ${label.toLowerCase()}`} onClick={onClear}><X aria-hidden="true" size={16} /></button>}
        </div>
    </div>;
}
