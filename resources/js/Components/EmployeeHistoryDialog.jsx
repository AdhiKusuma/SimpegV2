import { useEffect, useId, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { X } from 'lucide-react';

export default function EmployeeHistoryDialog({ title, trigger, children }) {
    const [open, setOpen] = useState(false);
    const dialog = useRef(null);
    const titleId = useId();

    useEffect(() => {
        if (!open) return undefined;
        dialog.current?.showModal();
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        return () => {
            dialog.current?.close();
            document.body.style.overflow = overflow;
        };
    }, [open]);

    return <>
        <button type="button" className="simpeg-employee-history-trigger simpeg-utility" onClick={() => setOpen(true)} aria-haspopup="dialog">{trigger}</button>
        {open && createPortal(<dialog ref={dialog} className="simpeg-employee-history-dialog" aria-labelledby={titleId} onClose={() => setOpen(false)} onCancel={() => setOpen(false)} onClick={(event) => {
            if (event.target !== event.currentTarget) return;
            const rect = event.currentTarget.getBoundingClientRect();
            if (event.clientX < rect.left || event.clientX > rect.right || event.clientY < rect.top || event.clientY > rect.bottom) setOpen(false);
        }}>
            <header className="simpeg-employee-history-dialog-header"><h2 id={titleId}>{title}</h2><button type="button" onClick={() => setOpen(false)} aria-label="Tutup riwayat" autoFocus><X size={20} aria-hidden="true" /></button></header>
            <div className="simpeg-employee-history-dialog-body">{children}</div>
        </dialog>, document.body)}
    </>;
}
