import { Head, router } from '@inertiajs/react';
import ExportDropdown from '../../Components/ExportDropdown';
import LegacyPageShell from '../../Components/LegacyPageShell';
import ListSummaryCards from '../../Components/ListSummaryCards';
import MobileFilterGroup from '../../Components/MobileFilterGroup';
import SearchableCombobox from '../../Components/SearchableCombobox';

export default function Formation({ rows, totals, offices, filters }) {
    function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        router.get('/laporan/formasi', Object.fromEntries(form.entries()), { preserveState: true, replace: true });
    }

    const exportQuery = new URLSearchParams(Object.entries(filters).filter(([, value]) => value));
    const officeOptions = [{ kode: '', nama: 'Semua kantor / global' }, ...(offices.length > 1 ? [{ kode: 'PUSAT', nama: 'Kantor pusat dan kanwil' }] : []), ...offices];

    return (
        <LegacyPageShell title="Laporan Formasi Pegawai">
            <div className="simpeg-report-page">
            <Head title="Laporan Formasi Pegawai" />
            <div className="mb-6 flex flex-wrap items-end justify-between gap-4">
                <div>
                    <p className="mb-2 text-sm font-semibold uppercase tracking-[0.18em] text-blue-600">Laporan Kepegawaian</p>
                    <h1 className="text-3xl font-extrabold tracking-tight text-slate-900">Laporan formasi pegawai</h1>
                    <p className="mt-2 text-slate-500">Perbandingan kuota jabatan, pegawai yang sudah terisi, dan kebutuhan formasi.</p>
                </div>
                <ExportDropdown items={[{ href: `/laporan/formasi/export?${exportQuery.toString()}`, label: 'Export XLSX' }, { href: `/laporan/formasi/export?type=pdf&${exportQuery.toString()}`, label: 'Cetak / simpan PDF', target: '_blank' }]} />
            </div>

            <section className="simpeg-filter-only-shell simpeg-formation-filter" aria-label="Filter laporan formasi">
                <form onSubmit={submit} className="simpeg-filter-toolbar simpeg-filter-toolbar--mobile-panel grid min-w-0 gap-4 lg:items-end">
                    <MobileFilterGroup id="formation-mobile-filters" activeCount={Number(Boolean(filters.kode_cabang))}>
                        <SearchableCombobox id="formation-office" name="kode_cabang" label="Kantor cabang" value={filters.kode_cabang} options={officeOptions} optionValue={(office) => office.kode} optionLabel={(office) => office.nama} placeholder="Cari kantor cabang" emptyMessage="Kantor tidak ditemukan." disabled={offices.length === 1} className="min-w-0" />

                    </MobileFilterGroup>

                </form>
            </section>
            <ListSummaryCards cards={[
                { label: 'Kuota formasi', value: totals.kuota, unit: 'posisi' },
                { label: 'Formasi terisi', value: totals.terisi, unit: 'posisi' },
                { label: 'Sisa formasi', value: totals.sisa, unit: 'posisi' },
            ]} />


            <section className="simpeg-report-table overflow-hidden rounded-2xl border border-slate-200 bg-white shadow-sm">
                <div className="overflow-x-auto">
                    <table className="simpeg-formation-table min-w-[760px] w-full text-left">
                        <thead className="border-b border-slate-100 text-xs uppercase tracking-wide text-slate-500">
                            <tr><th className="px-5 py-4 text-center font-semibold">No</th><th className="px-5 py-4 font-semibold">Jabatan</th><th className="px-5 py-4 text-center font-semibold">Kuota</th><th className="px-5 py-4 text-center font-semibold">Terisi</th><th className="px-5 py-4 text-center font-semibold">Sisa</th><th className="px-5 py-4 font-semibold">Status formasi</th></tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100">
                            {rows.length === 0 ? <tr><td colSpan="6" className="px-5 py-12 text-center text-sm text-slate-500">Data formasi belum tersedia.</td></tr> : rows.map((row, index) => <tr key={`${row.sumber}-${row.nama_jabatan}-${row.kuota}-${index}`} data-balance={row.sisa > 0 ? 'under' : row.sisa < 0 ? 'over' : 'filled'} className={`align-top transition hover:bg-slate-50 ${row.sumber === 'NonMaster' ? 'bg-amber-50/50' : ''}`}>
                                <td className="px-5 py-4 text-center text-sm text-slate-500">{index + 1}.</td>
                                <td className="formation-position px-5 py-4 font-semibold text-slate-800">{row.nama_jabatan}{row.sumber === 'NonMaster' && <span className="formation-nonmaster" title="Jabatan tidak terdaftar di master">Non-master</span>}</td>
                                <td className="px-5 py-4 text-center text-sm font-bold text-slate-700">{row.kuota}</td>
                                <td className="px-5 py-4 text-center text-sm font-bold text-slate-700"><div className="formation-occupancy" title={`${row.terisi} terisi dari ${row.kuota} kuota`}><span className="formation-filled-count">{row.terisi}</span>{row.kuota > 0 && <span className="formation-meter" aria-hidden="true"><span style={{ width: `${row.persentase}%` }} /></span>}</div></td>
                                <td className="formation-balance px-5 py-4 text-center text-sm">{row.sisa < 0 ? `+${Math.abs(row.sisa)}` : row.sisa}</td>
                                <td className="px-5 py-4"><span className="formation-status"><span className="formation-status-dot" aria-hidden="true" />{row.status}</span></td>
                            </tr>)}
                        </tbody>
                        <tfoot className="border-t border-slate-100 bg-slate-50 font-bold text-slate-700">
                            <tr><td colSpan="2" className="px-5 py-4 text-right uppercase">Grand total</td><td className="px-5 py-4 text-center">{totals.kuota}</td><td className="px-5 py-4 text-center">{totals.terisi}</td><td className="px-5 py-4 text-center">{totals.sisa < 0 ? `+${Math.abs(totals.sisa)}` : totals.sisa}</td><td className="px-5 py-4" /></tr>
                        </tfoot>
                    </table>
                </div>
            </section>
            </div>
        </LegacyPageShell>
    );
}
