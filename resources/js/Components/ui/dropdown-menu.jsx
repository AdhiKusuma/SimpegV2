import { Children, cloneElement, createContext, useContext, useLayoutEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { cn } from '../../lib/utils';
import { floatingMenuPosition } from '../../lib/floatingMenuPosition';

const DropdownMenuContext = createContext(null);
const dropdownMenuItemClassName = 'simpeg-menu-item flex min-h-11 items-center gap-3 rounded-md px-3 text-sm font-semibold text-[var(--popover-foreground)] transition-colors hover:bg-[var(--accent)] hover:text-[var(--accent-foreground)] focus-visible:bg-[var(--accent)] focus-visible:text-[var(--accent-foreground)] focus-visible:outline-none';

export function DropdownMenu({ open, onOpenChange, children }) {
    const triggerRef = useRef(null);
    return <DropdownMenuContext.Provider value={{ open, onOpenChange, triggerRef }}>{children}</DropdownMenuContext.Provider>;
}

export function DropdownMenuTrigger({ asChild = false, children, ...props }) {
    const context = useContext(DropdownMenuContext);
    const toggle = (event) => {
        if (context) context.triggerRef.current = event.currentTarget;
        props.onClick?.(event);
        context?.onOpenChange?.(!context.open);
    };

    if (asChild) {
        const child = Children.only(children);
        return cloneElement(child, { ...props, onClick: toggle, 'aria-expanded': context?.open, 'aria-haspopup': 'menu' });
    }

    return <button data-slot="dropdown-menu-trigger" type="button" {...props} onClick={toggle} aria-expanded={context?.open} aria-haspopup="menu">{children}</button>;
}

export function DropdownMenuContent({ className, children, ...props }) {
    const context = useContext(DropdownMenuContext);
    const menuRef = useRef(null);
    const [position, setPosition] = useState(null);

    useLayoutEffect(() => {
        if (!context?.open) { setPosition(null); return undefined; }
        const trigger = context.triggerRef.current;
        const menu = menuRef.current;
        if (!trigger || !menu) return undefined;
        const theme = {};
        const computed = getComputedStyle(trigger);
        for (const property of computed) {
            if (/^--(simpeg-|popover|border|accent|foreground|background)/.test(property)) theme[property] = computed.getPropertyValue(property);
        }
        const update = () => {
            const rect = trigger.getBoundingClientRect();
            const viewport = window.visualViewport;
            const leftEdge = viewport?.offsetLeft || 0;
            const topEdge = viewport?.offsetTop || 0;
            const width = viewport?.width || window.innerWidth;
            const height = viewport?.height || window.innerHeight;
            setPosition({ ...theme, position: 'fixed', inset: 'auto',
                ...floatingMenuPosition(rect, menu.scrollHeight, { width, height, left: leftEdge, top: topEdge }),
                overflowY: 'auto', zIndex: 1100, visibility: 'visible' });
        };
        const dismiss = (event) => {
            if (!menu.contains(event.target) && !trigger.contains(event.target)) context.onOpenChange(false);
        };
        const keyboard = (event) => {
            if (event.key === 'Escape') { context.onOpenChange(false); trigger.focus(); }
            if (['ArrowDown', 'ArrowUp', 'Home', 'End'].includes(event.key)) {
                event.preventDefault();
                const items = [...menu.querySelectorAll('[role="menuitem"]:not(:disabled)')];
                const index = items.indexOf(document.activeElement);
                const next = event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : (index + (event.key === 'ArrowUp' ? -1 : 1) + items.length) % items.length;
                items[next]?.focus();
            }
            if (event.key === 'Tab') context.onOpenChange(false);
        };
        update();
        menu.querySelector('[role="menuitem"]')?.focus({ preventScroll: true });
        document.addEventListener('pointerdown', dismiss);
        document.addEventListener('keydown', keyboard);
        window.addEventListener('resize', update);
        window.addEventListener('scroll', update, true);
        window.visualViewport?.addEventListener('resize', update);
        return () => {
            document.removeEventListener('pointerdown', dismiss);
            document.removeEventListener('keydown', keyboard);
            window.removeEventListener('resize', update);
            window.removeEventListener('scroll', update, true);
            window.visualViewport?.removeEventListener('resize', update);
        };
    }, [context?.open]);

    if (!context?.open) {
        return null;
    }

    return createPortal(<div ref={menuRef} data-slot="dropdown-menu-content" className={cn('simpeg-floating-menu rounded-xl border p-2 shadow-xl', className)} role="menu" {...props} style={{ visibility: 'hidden', ...position }}>{children}</div>, document.body);
}

export function DropdownMenuItem({ asChild = false, className, children, ...props }) {
    const context = useContext(DropdownMenuContext);
    const close = (event) => {
        props.onClick?.(event);
        context?.onOpenChange?.(false);
    };

    if (asChild) {
        const child = Children.only(children);
        return cloneElement(child, { ...props, className: cn(dropdownMenuItemClassName, className, child.props.className), onClick: (event) => { child.props.onClick?.(event); close(event); }, role: 'menuitem' });
    }

    return <button data-slot="dropdown-menu-item" type="button" className={cn(`${dropdownMenuItemClassName} w-full text-left`, className)} {...props} onClick={close} role="menuitem">{children}</button>;
}

