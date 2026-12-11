import SearchField from '../../Components/SearchField';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import IconAction from '../../Components/IconAction';
import PageJumpControls from '../../Components/PageJumpControls';
import { useState } from 'react';
import LegacyPageShell from '../../Components/LegacyPageShell';
import MobileFilterGroup from '../../Components/MobileFilterGroup';
import SelectCombobox from '../../Components/SelectCombobox';

export default function BahasaIndex({ items, filters, types = [], languages = [], canManage }) {
    const { flash } = usePage().props;
    const [deleteTarget, setDeleteTarget] = useState(null);
    const deleteForm = useForm({ reason: '' });

    function submit(event) {
        event.preventDefault();
        router.get('/bahasa', Object.fromEntries(new FormData(event.currentTarget).entries()), { preserveState: true, replace: true });
    }

    function submitDelete(event) {
        event.preventDefault();
        deleteForm.delete(`/bahasa/${deleteTarget.id_bhs}`, { preserveScroll: true, onSuccess: () => { setDeleteTarget(null); deleteForm.reset(); } });
    }

    return (
        <LegacyPageShell title="Bahasa Pegawai">
            <Head title="Bahasa Pegawai" />
            <div className="mb-6 flex flex-wrap items-end justify-between gap-4"><div><p className="mb-2 text-sm font-semibold uppercase tracking-[0.18em] text-violet-700">Riwayat Kepegawaian</p><h1 className="text-3xl font-extrabold tracking-tight text-slate-900">Kemampuan bahasa</h1><p className="mt-2 max-w-2xl text-slate-500">Data bahasa dan kemampuan pegawai.</p></div>{canManage && <Link href="/bahasa/create" className="simpeg-action-primary inline-flex min-h-11 items-center rounded-xl px-4 py-2.5 text-sm font-bold shadow-sm transition focus:outline-none focus:ring-4 focus:ring-blue-600/20">+ Tambah data</Link>}</div>
            {flash?.success && <div className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800" role="status">{flash.success}</div>}
            <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><form onSubmit={submit} className="simpeg-filter-toolbar simpeg-filter-toolbar--mobile-panel grid gap-3 border-b border-slate-100 p-4"><MobileFilterGroup id="language-mobile-filters" activeCount={[filters.search, filters.jenis, filters.bahasa, filters.kemampuan].filter(Boolean).length}><SearchField id="language-search" name="search" defaultValue={filters.search} placeholder="Nama, jenis bahasa, atau kemampuan" label="Cari bahasa" className="min-w-0" /><SelectCombobox id="language-type" name="jenis" label="Jenis bahasa" value={filters.jenis} options={types} emptyLabel="Semua jenis" /><SelectCombobox id="language-name" name="bahasa" label="Bahasa" value={filters.bahasa} options={languages} emptyLabel="Semua bahasa" /><SelectCombobox id="language-ability" name="kemampuan" label="Kemampuan" value={filters.kemampuan} options={["Aktif", "Pasif"]} emptyLabel="Semua kemampuan" /><div className="flex flex-wrap items-end gap-2"></div></MobileFilterGroup></form><div className="overflow-x-auto"><table className="min-w-[760px] text-left"><thead className="border-b border-slate-100 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-5 py-4">Pegawai</th><th className="px-5 py-4">Jenis</th><th className="px-5 py-4">Bahasa</th><th className="px-5 py-4">Kemampuan bicara</th>{canManage && <th className="px-5 py-4 text-right" data-column="compact">Aksi</th>}</tr></thead><tbody className="divide-y divide-slate-100">{items.data.length === 0 ? <tr><td colSpan={canManage ? 5 : 4} className="px-5 py-12 text-center text-sm text-slate-500">Data bahasa tidak ditemukan.</td></tr> : items.data.map((item) => <tr key={item.id_bhs} className="align-top transition hover:bg-slate-50"><td className="px-5 py-4"><span className="block font-bold text-slate-800">{item.nama_pegawai}</span><span className="mt-1 block font-mono text-xs text-slate-500">{item.id_peg || '-'}</span></td><td className="px-5 py-4 text-sm text-slate-600">{item.jns_bhs || '-'}</td><td className="px-5 py-4 font-semibold text-slate-800">{item.bahasa || '-'}</td><td className="px-5 py-4"><span className={`inline-flex rounded-full px-3 py-1 text-xs font-bold ${item.kemampuan === 'Aktif' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-700'}`}>{item.kemampuan || '-'}</span></td>{canManage && <td className="whitespace-nowrap px-5 py-4 text-right"><IconAction href={`/bahasa/${item.id_bhs}/edit`} label="Edit" className="mr-2" /><IconAction variant="delete" onClick={() => { setDeleteTarget(item); deleteForm.setData('reason', ''); }} label="Hapus" /></td>}</tr>)}</tbody></table></div><div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 p-4 text-sm text-slate-500"><span>Menampilkan {items.from || 0}–{items.to || 0} dari {items.total} data</span><div className="flex gap-2"><PageJumpControls paginator={items} /></div></div></section>
            {deleteTarget && <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" role="presentation"><div className="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="delete-language-title"><h2 id="delete-language-title" className="text-lg font-extrabold text-slate-900">Hapus data bahasa?</h2><p className="mt-2 text-sm text-slate-600">Bahasa <strong>{deleteTarget.bahasa}</strong> akan disimpan ke Recycle Bin sebelum dihapus.</p><form onSubmit={submitDelete} className="mt-5"><label htmlFor="delete-language-reason" className="mb-2 block text-sm font-semibold text-slate-800">Alasan penghapusan</label><textarea id="delete-language-reason" value={deleteForm.data.reason} onChange={(event) => deleteForm.setData('reason', event.target.value)} rows="3" required className="w-full rounded-xl border border-slate-200 p-3 text-sm outline-none focus:border-red-500 focus:ring-4 focus:ring-red-500/10" placeholder="Contoh: data duplikat" />{deleteForm.errors.reason && <p className="mt-2 text-sm text-red-600" role="alert">{deleteForm.errors.reason}</p>}<div className="mt-5 flex justify-end gap-3"><button type="button" onClick={() => setDeleteTarget(null)} className="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-bold text-slate-600">Batal</button><button type="submit" disabled={deleteForm.processing} className="rounded-lg bg-red-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-red-700 disabled:opacity-60">{deleteForm.processing ? 'Menghapus...' : 'Ya, hapus'}</button></div></form></div></div>}
        </LegacyPageShell>
    );
}
