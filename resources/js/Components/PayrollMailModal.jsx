import { useEffect, useRef } from 'react';
import { createPortal } from 'react-dom';
import { X } from 'lucide-react';

export default function PayrollMailModal({ title, children, close, size = 'form' }) {
    const ref = useRef(null);
    useEffect(() => {
        const previousFocus = document.activeElement;
        ref.current?.showModal();
        const previous = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        return () => { document.body.style.overflow = previous; previousFocus?.focus?.(); };
    }, []);
    return createPortal(<dialog className={`payroll-mail-modal payroll-mail-modal--${size}`} ref={ref} onCancel={(event) => { event.preventDefault(); close(); }} aria-label={title}>
        <header><h2>{title}</h2><button type="button" onClick={close} aria-label="Tutup"><X size={22} /></button></header>{children}
    </dialog>, document.body);
}
