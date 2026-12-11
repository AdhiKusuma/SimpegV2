import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import IconAction from '../../Components/IconAction';
import PageJumpControls from '../../Components/PageJumpControls';
import { useState } from 'react';
import ExportDropdown from '../../Components/ExportDropdown';
import LegacyPageShell from '../../Components/LegacyPageShell';
import ListSummaryCards from '../../Components/ListSummaryCards';
import MobileFilterGroup from '../../Components/MobileFilterGroup';
import SelectCombobox from '../../Components/SelectCombobox';
import SearchableCombobox from '../../Components/SearchableCombobox';

export default function SertifikasiIndex({ items, years, types, offices, filters, canManage, summaryCards = [] }) {
    const { flash } = usePage().props;
    const [deleteTarget, setDeleteTarget] = useState(null);
    const deleteForm = useForm({ reason: '' });
    const withFilters = (url) => {
        const params = new URLSearchParams();
        Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
        const query = params.toString();
        return query ? `${url}?${query}` : url;
    };

    function filter(event) {
        event.preventDefault();
        router.get('/sertifikasi', Object.fromEntries(new FormData(event.currentTarget).entries()), { preserveState: true, replace: true });
    }

    function destroy(event) {
        event.preventDefault();
        deleteForm.delete(`/sertifikasi/${deleteTarget.id_sertif}`, { preserveScroll: true, onSuccess: () => { setDeleteTarget(null); deleteForm.reset(); } });
    }

    return <LegacyPageShell title="Daftar Sertifikasi"><Head title="Daftar Sertifikasi" /><div className="mb-6 flex flex-wrap items-end justify-between gap-4"><div><p className="mb-2 text-sm font-semibold uppercase tracking-[0.18em] text-blue-600">Kompetensi Pegawai</p><h1 className="text-3xl font-extrabold tracking-tight text-slate-900">Daftar sertifikasi</h1><p className="mt-2 text-slate-500">Pantau sertifikat dan masa berlaku kompetensi pegawai.</p></div><div className="flex flex-wrap gap-2"><ExportDropdown items={[{ href: withFilters('/sertifikasi/export'), label: 'Export XLSX' }]} />{canManage && <Link href="/sertifikasi/import" className="rounded-xl border border-blue-200 px-4 py-2.5 text-sm font-bold text-blue-700 transition hover:bg-blue-50">Import XLSX</Link>}{canManage && <Link href="/sertifikasi/create" className="simpeg-action-primary rounded-xl px-4 py-2.5 text-sm font-bold transition focus:outline-none focus:ring-4 focus:ring-blue-600/20">+ Tambah Data</Link>}</div></div>{flash?.success && <div className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800" role="status">{flash.success}</div>}<section className="overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm"><form onSubmit={filter} className="simpeg-filter-toolbar simpeg-filter-toolbar--mobile-panel grid gap-4 border-b border-slate-100 p-4 lg:grid-cols-[140px_1fr_220px_1fr_auto] lg:items-end">
                    <MobileFilterGroup id="certification-mobile-filters" activeCount={Number(Boolean(filters.search)) + [filters.tahun, filters.sertifikasi, filters.kantor].filter((value) => value && value !== 'Semua').length}>
                        <div className="simpeg-mobile-filter-search"><label htmlFor="cert-search" className="mb-2 block text-xs font-bold uppercase tracking-wide text-slate-500">Pencarian</label><input id="cert-search" name="search" defaultValue={filters.search} placeholder="Nama, sertifikasi, penyelenggara, nomor" className="h-11 w-full rounded-xl border border-slate-200 px-4 text-sm" /></div>
                        <SelectCombobox id="cert-year" name="tahun" label="Tahun" value={filters.tahun} options={years} emptyLabel="Semua" />
                        <SearchableCombobox id="cert-type" name="sertifikasi" label="Jenis sertifikasi" value={filters.sertifikasi} options={types} placeholder="Cari jenis sertifikasi" emptyMessage="Jenis sertifikasi tidak ditemukan." />
                        <SearchableCombobox id="cert-office" name="kantor" label="Unit kerja" value={filters.kantor} options={offices} optionValue={(office) => office.kode} optionLabel={(office) => office.nama} placeholder="Cari unit kerja" emptyMessage="Unit kerja tidak ditemukan." />

                    </MobileFilterGroup>

                </form>
            </section>
            <ListSummaryCards cards={summaryCards} />
            <section className="simpeg-card overflow-hidden rounded-2xl border shadow-sm"><div className="overflow-x-auto"><table className="simpeg-certification-table min-w-full text-left"><thead className="border-b border-slate-100 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-5 py-4">Pegawai</th><th className="px-5 py-4">Sertifikasi</th><th className="px-5 py-4">Penyelenggara / tanggal</th><th className="px-5 py-4">Jabatan / unit kerja</th><th className="px-5 py-4" data-column="compact">Status</th>{canManage && <th className="px-5 py-4 text-right" data-column="compact">Aksi</th>}</tr></thead><tbody className="divide-y divide-slate-100">{items.data.length === 0 ? <tr><td colSpan={canManage ? 6 : 5} className="px-5 py-12 text-center text-sm text-slate-500">Data sertifikasi tidak ditemukan.</td></tr> : items.data.map((item) => <tr key={item.id_sertif} className="align-top hover:bg-slate-50"><td className="px-5 py-4"><span className="block font-bold text-slate-800">{item.nama_pegawai || '-'}</span><span className="mt-1 font-mono text-xs text-slate-500">{item.id_peg || '-'}</span></td><td className="px-5 py-4"><span className="block font-semibold text-slate-800">{item.sertifikasi}</span><span className="mt-1 block text-xs text-slate-500">{item.sertifikat || '-'}</span></td><td className="px-5 py-4 text-sm text-slate-600"><span className="block">{item.penyelenggara || '-'}</span><span className="mt-1 block text-xs text-slate-400">{item.tgl_sertifikat || '-'}</span></td><td className="px-5 py-4 text-sm text-slate-600"><div className="flex min-w-[220px] flex-col gap-1.5"><div className="flex items-center gap-2">{item.kode_cabang && <span className="inline-flex shrink-0 rounded-full bg-blue-50 px-2.5 py-1 font-mono text-xs font-bold text-blue-700">{item.kode_cabang}</span>}<span className="font-semibold leading-5 text-slate-700">{item.jabatan || '-'}</span></div><span className="text-xs text-slate-500">{item.nama_kantor || 'Unit kerja belum tercatat'}</span></div></td><td className="px-5 py-4"><div className="simpeg-certification-status"><span className={`inline-flex rounded-full px-3 py-1 text-xs font-medium ${item.status === 'Expired' ? 'bg-red-50 text-red-700' : 'bg-emerald-50 text-emerald-700'}`}>{item.status}</span>{item.tgl_expired && <span className="simpeg-certification-expiry">Hingga {item.tgl_expired}</span>}</div></td>{canManage && <td className="whitespace-nowrap px-5 py-4 text-right"><IconAction href={`/sertifikasi/${item.id_sertif}/edit`} label="Edit" className="mr-2" /><IconAction variant="delete" onClick={() => { setDeleteTarget(item); deleteForm.setData('reason', ''); }} label="Hapus" /></td>}</tr>)}</tbody></table></div><div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 p-4 text-sm text-slate-500"><span>Menampilkan {items.from || 0}–{items.to || 0} dari {items.total} data</span><div className="flex gap-2"><PageJumpControls paginator={items} /></div></div></section>{deleteTarget && <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/40 p-4"><div className="w-full max-w-md rounded-2xl bg-white p-6 shadow-2xl" role="dialog" aria-modal="true" aria-labelledby="delete-cert-title"><h2 id="delete-cert-title" className="text-lg font-extrabold text-slate-900">Hapus data sertifikasi?</h2><p className="mt-2 text-sm text-slate-600">Data <strong>{deleteTarget.sertifikasi}</strong> akan disimpan ke Recycle Bin.</p><form onSubmit={destroy} className="mt-5"><label htmlFor="delete-cert-reason" className="mb-2 block text-sm font-semibold text-slate-800">Alasan penghapusan</label><textarea id="delete-cert-reason" value={deleteForm.data.reason} onChange={(event) => deleteForm.setData('reason', event.target.value)} rows="3" required className="w-full rounded-xl border border-slate-200 p-3 text-sm" />{deleteForm.errors.reason && <p className="mt-2 text-sm text-red-600">{deleteForm.errors.reason}</p>}<div className="mt-5 flex justify-end gap-3"><button type="button" onClick={() => setDeleteTarget(null)} className="rounded-lg border border-slate-300 px-4 py-2.5 text-sm font-bold text-slate-600">Batal</button><button type="submit" disabled={deleteForm.processing} className="rounded-lg bg-red-600 px-4 py-2.5 text-sm font-bold text-white">{deleteForm.processing ? 'Menghapus...' : 'Ya, Hapus'}</button></div></form></div></div>}</LegacyPageShell>;
}
