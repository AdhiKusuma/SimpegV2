import { Link, usePage } from '@inertiajs/react';

export default function PayrollPublicationTabs({ email = false }) {
    const permissions = usePage().props.auth?.user?.permissions || [];
    return <nav className="mb-5 flex flex-wrap gap-2" aria-label="Publikasi slip gaji">
        <Link href="/payroll/publications" className={`${email ? 'simpeg-utility' : 'simpeg-primary'} rounded-xl border px-4 py-2.5 text-sm font-semibold`} aria-current={!email ? 'page' : undefined}>Publikasi di SIMPEG</Link>
        {permissions.includes('payroll.email.send') && <Link href="/payroll/publications/email" className={`${email ? 'simpeg-primary' : 'simpeg-utility'} rounded-xl border px-4 py-2.5 text-sm font-semibold`} aria-current={email ? 'page' : undefined}>Pengiriman Email</Link>}
    </nav>;
}
