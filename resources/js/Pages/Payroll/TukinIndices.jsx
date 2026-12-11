import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import LegacyPageShell from '../../Components/LegacyPageShell';

export default function TukinIndices({ period, branches = [] }) {
    const { flash = {} } = usePage().props;
    const [selectedPeriod, setSelectedPeriod] = useState(`${period.tahun}-${String(period.bulan).padStart(2, '0')}`);
    const [search, setSearch] = useState('');
    const form = useForm({
        tahun: period.tahun,
        bulan: period.bulan,
        indices: branches.map((branch) => ({ branch_code: branch.code, percentage: branch.percentage ?? '' })),
    });
    const periodLabel = new Date(period.tahun, period.bulan - 1, 1).toLocaleDateString('id-ID', { month: 'long', year: 'numeric' });
    const payrollUrl = `/payroll?tahun=${period.tahun}&bulan=${period.bulan}`;
    function changePeriod(event) {
        event.preventDefault();
        const [tahun, bulan] = selectedPeriod.split('-');
        router.get('/payroll/tukin-indices', { tahun, bulan }, { preserveState: false });
    }
    function save(event) {
        event.preventDefault();
        const cleared = branches.find((branch, index) => branch.percentage !== null && form.data.indices[index]?.percentage === '');
        if (cleared) {
            form.setError('indices', `Isi indeks ${cleared.name}; gunakan 0 jika indeksnya nol.`);
            return;
        }
        form.clearErrors();
        form.transform((data) => ({ ...data, indices: data.indices.filter((row) => row.percentage !== '') }))
            .put('/payroll/tukin-indices', { preserveScroll: true });
    }
    return <LegacyPageShell title="Indeks Tukin">
        <Head title="Indeks Tukin" />
        <div className="mx-auto w-full space-y-5">
            <div className="flex flex-wrap items-end justify-between gap-4">
                <div><p className="simpeg-muted text-sm">Penggajian</p><h1 className="simpeg-text mt-1 text-2xl font-medium">Indeks Tukin per cabang</h1><p className="simpeg-muted mt-2 text-sm">Persentase untuk export Slip Tukin (2 sheet), tersimpan terpisah setiap bulan.</p></div>
                <Link href={payrollUrl} className="simpeg-utility rounded-xl border px-4 py-3 text-sm">Kembali ke payroll</Link>
            </div>
            <form onSubmit={changePeriod} className="simpeg-card flex flex-wrap items-end gap-3 rounded-2xl border p-4">
                <label className="simpeg-text grid gap-2 text-sm">Periode<input type="month" required min="2000-01" max="2100-12" value={selectedPeriod} onChange={(event) => setSelectedPeriod(event.target.value)} className="simpeg-input min-h-11 rounded-xl border px-3" /></label>
                <button type="submit" className="simpeg-utility min-h-11 rounded-xl border px-4 text-sm">Tampilkan</button>
                <p className="simpeg-muted text-sm">Simpan perubahan sebelum berpindah periode.</p>
            </form>
            {flash.success && <p role="status" className="simpeg-card rounded-xl border p-4 text-sm">{flash.success}</p>}
            <section className="simpeg-card rounded-2xl border p-4 sm:p-5">
                <div className="flex flex-wrap items-center justify-between gap-3"><div><h2 className="simpeg-text font-medium">{periodLabel}</h2><p className="simpeg-muted mt-1 text-sm">Masukkan 95 untuk 95%. Rentang 0–105%, maksimal dua desimal.</p></div><label className="grid gap-1 text-sm"><span className="sr-only">Cari cabang</span><input type="search" placeholder="Cari nama atau kode cabang" value={search} onChange={(event) => setSearch(event.target.value)} className="simpeg-input min-h-11 rounded-xl border px-3" /></label></div>
                <p className="simpeg-muted mt-3 text-sm leading-6">Tukin Real = Tukin penuh × (75% + 25% × indeks). Sheet 75% tetap menggunakan 75% dari Tukin penuh. Kantor kas mengikuti indeks cabang induknya.</p>
                <form onSubmit={save} className="mt-5">
                    {Object.keys(form.errors).length > 0 && <div role="alert" className="mb-4 rounded-xl border border-red-200 bg-red-50 p-3 text-sm text-red-700">{Object.values(form.errors).map((error, index) => <p key={index}>{error}</p>)}</div>}
                    <div className="grid gap-x-6 sm:grid-cols-2 xl:grid-cols-3">
                        {branches.map((branch, index) => `${branch.code} ${branch.name}`.toLowerCase().includes(search.toLowerCase()) ? <label key={branch.code} className="simpeg-text flex items-center justify-between gap-4 border-b border-[var(--simpeg-border)] py-3 text-sm">
                            <span className="min-w-0"><span className="block font-medium">{branch.name}</span><span className="simpeg-muted text-xs">Cabang {branch.code}</span></span>
                            <span className="flex shrink-0 items-center gap-2"><input aria-label={`Indeks ${branch.name} (%)`} type="number" inputMode="decimal" step="0.01" min="0" max="105" required={branch.percentage !== null} placeholder="—" value={form.data.indices[index]?.percentage ?? ''} onChange={(event) => form.setData('indices', form.data.indices.map((row, rowIndex) => rowIndex === index ? { ...row, percentage: event.target.value } : row))} className="simpeg-input min-h-11 w-24 rounded-xl border px-3 text-right tabular-nums" /><span className="simpeg-muted">%</span></span>
                        </label> : null)}
                    </div>
                    <div className="mt-5 flex flex-wrap items-center justify-between gap-3"><p className="simpeg-muted text-xs">Cabang yang belum diisi tidak mengambil nilai bulan lain. Export akan meminta indeks jika dibutuhkan.</p><button type="submit" disabled={form.processing || !form.data.indices.some((row) => row.percentage !== '')} className="simpeg-primary min-h-11 rounded-xl px-5 text-sm disabled:opacity-50">{form.processing ? 'Menyimpan…' : 'Simpan indeks'}</button></div>
                </form>
            </section>
        </div>
    </LegacyPageShell>;
}
