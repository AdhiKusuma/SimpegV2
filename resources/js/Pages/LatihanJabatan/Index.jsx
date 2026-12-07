import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import IconAction from '../../Components/IconAction';
import PageJumpControls from '../../Components/PageJumpControls';
import { useState } from 'react';
import LegacyPageShell from '../../Components/LegacyPageShell';
import MobileFilterGroup from '../../Components/MobileFilterGroup';
import SelectCombobox from '../../Components/SelectCombobox';

export default function LatihanJabatanIndex({ items, filters, years = [], canManage }) {
    const { flash } = usePage().props;
    const [deleteTarget, setDeleteTarget] = useState(null);
    const deleteForm = useForm({ reason: '' });
    const withUid = (url) => filters.uid ? `${url}${url.includes('?') ? '&' : '?'}uid=${encodeURIComponent(filters.uid)}` : url;

    function submit(event) {
        event.preventDefault();
        router.get('/latihan-jabatan', Object.fromEntries(new FormData(event.currentTarget).entries()), { preserveState: true, replace: true });
    }

    function submitDelete(event) {
        event.preventDefault();
        deleteForm.delete(`/latihan-jabatan/${deleteTarget.id_lat_jabatan}`, { preserveScroll: true, onSuccess: () => { setDeleteTarget(null); deleteForm.reset(); } });
    }

    return (
        <LegacyPageShell title="Latihan Jabatan">
            <Head title="Latihan Jabatan" />
            <div className="mb-6 flex flex-wrap items-end justify-between gap-4"><div><p className="mb-2 text-sm font-semibold uppercase tracking-[0.18em] text-violet-700">Riwayat Kepegawaian</p><h1 className="text-3xl font-extrabold tracking-tight text-slate-900">Latihan jabatan</h1><p className="mt-2 max-w-2xl text-slate-500">Riwayat pelatihan jabatan dengan struktur yang sama seperti aplikasi sistem.</p></div>{canManage && <Link href={withUid('/latihan-jabatan/create')} className="simpeg-action-primary inline-flex min-h-11 items-center rounded-xl px-4 py-2.5 text-sm font-bold transition focus:outline-none focus:ring-4 focus:ring-blue-600/20">+ Tambah data</Link>}</div>
            {flash?.success && <div className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800" role="status">{flash.success}</div>}
            <section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><form onSubmit={submit} className="simpeg-filter-toolbar simpeg-filter-toolbar--mobile-panel grid gap-3 border-b border-slate-100 p-4"><input type="hidden" name="uid" value={filters.uid} /><MobileFilterGroup id="latihan-mobile-filters" activeCount={Number(Boolean(filters.search)) + Number(Boolean(filters.tahun))}><div className="min-w-0"><label htmlFor="latihan-search" className="mb-2 block text-xs font-bold uppercase tracking-wide text-slate-500">Cari latihan jabatan</label><input id="latihan-search" name="search" defaultValue={filters.search} placeholder="Nama pegawai, pelatih, atau tahun" className="h-11 w-full rounded-xl border border-slate-200 px-4 text-sm outline-none focus:border-violet-700 focus:ring-4 focus:ring-violet-700/10" /></div><SelectCombobox id="latihan-year" name="tahun" label="Tahun latihan" value={filters.tahun} options={years} emptyLabel="Semua tahun" /><div className="flex flex-wrap items-end gap-2"></div></MobileFilterGroup></form><div className="overflow-x-auto"><table className="min-w-[760px] text-left"><thead className="border-b border-slate-100 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-5 py-4">Pegawai</th><th className="px-5 py-4">Nama pelatih</th><th className="px-5 py-4">Tahun</th><th className="px-5 py-4">Jumlah jam</th>{canManage && <th className="px-5 py-4 text-right">Aksi</th>}</tr></thead><tbody className="divide-y divide-slate-100">{items.data.length === 0 ? <tr><td colSpan={canManage ? 5 : 4} className="px-5 py-12 text-center text-sm text-slate-500">Belum ada data latihan jabatan yang cocok dengan filter.</td></tr> : items.data.map((item) => <tr key={item.id_lat_jabatan} className="align-top transition hover:bg-slate-50"><td className="px-5 py-4"><span className="block font-bold text-slate-800">{item.nama_pegawai || 'Pegawai tidak ditemukan'}</span><span className="mt-1 block font-mono text-xs text-slate-500">{item.id_peg || '-'}</span></td><td className="px-5 py-4 text-sm font-semibold text-slate-800">{item.nama_pelatih}</td><td className="px-5 py-4 text-sm text-slate-600">{item.tahun_lat}</td><td className="px-5 py-4 text-sm text-slate-600">{item.jml_jam} jam</td>{canManage && <td className="whitespace-nowrap px-5 py-4 text-right"><IconAction href={`/latihan-jabatan/${item.id_lat_jabatan}/edit`} label="Edit" className="mr-2" /><IconAction variant="delete" onClick={() => { setDeleteTarget(item); deleteForm.setData('reason', ''); }} label="Hapus" /></td>}</tr>)}</tbody></table></div><div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 p-4 text-sm text-slate-500"><span>Menampilkan {items.from || 0}–{items.to || 0} dari {items.total} data</span><div className="flex gap-2"><PageJumpControls paginator={items} /></div></div></section>
            {deleteTarget && <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4" role="presentation"><div className="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="delete-latihan-title"><h2 id="delete-latihan-title" className="text-lg font-extrabold text-slate-900">Hapus data latihan jabatan?</h2><p className="mt-2 text-sm text-slate-600">Data pelatihan {deleteTarget.nama_pelatih} akan disimpan ke Recycle Bin sebelum dihapus.</p><form onSubmit={submitDelete} className="mt-5"><label htmlFor="delete-latihan-reason" className="mb-2 block text-sm font-semibold text-slate-800">Alasan penghapusan</label><textarea id="delete-latihan-reason" value={deleteForm.data.reason} onChange={(event) => deleteForm.setData('reason', event.target.value)} rows="3" required className="w-full rounded-xl border border-slate-200 p-3 text-sm outline-none focus:border-red-500 focus:ring-4 focus:ring-red-500/10" placeholder="Contoh: data duplikat" />{deleteForm.errors.reason && <p className="mt-2 text-sm text-red-600" role="alert">{deleteForm.errors.reason}</p>}<div className="mt-5 flex flex-wrap justify-end gap-3"><button type="button" onClick={() => setDeleteTarget(null)} className="min-h-11 rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-bold text-slate-600">Batal</button><button type="submit" disabled={deleteForm.processing} className="min-h-11 rounded-lg bg-red-600 px-4 py-2.5 text-sm font-bold text-white hover:bg-red-700 disabled:opacity-60">{deleteForm.processing ? 'Menghapus...' : 'Ya, hapus'}</button></div></form></div></div>}
        </LegacyPageShell>
    );
}
