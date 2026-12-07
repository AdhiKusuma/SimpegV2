import { useId, useState } from 'react';
import { Check, ChevronDown } from 'lucide-react';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from './ui/dropdown-menu';

export default function PageSizeSelect({ value, onChange, options = [10, 20, 25, 50], label = 'Jumlah data per halaman', visibleLabel = 'Tampilkan' }) {
    const sizes = [...new Set([...options, Number(value)].filter((size) => Number.isInteger(size) && size > 0))].sort((a, b) => a - b);
    const id = useId();
    const [open, setOpen] = useState(false);
    return (
        <div className="simpeg-page-size">
            <span id={`${id}-label`} title={label}>{visibleLabel}</span>
            <div className="simpeg-page-size__control">
                <DropdownMenu open={open} onOpenChange={setOpen}>
                    <DropdownMenuTrigger asChild><button type="button" className="simpeg-page-size-trigger" aria-labelledby={`${id}-label`}>{value}<ChevronDown size={16} aria-hidden="true" /></button></DropdownMenuTrigger>
                    <DropdownMenuContent aria-label={label}>
                        {sizes.map((size) => <DropdownMenuItem key={size} aria-current={Number(value) === size ? 'true' : undefined} onClick={() => onChange(size)}>{size}{Number(value) === size && <Check size={16} aria-hidden="true" />}</DropdownMenuItem>)}
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>
    );
}
