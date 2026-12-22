import { Head, Link, router } from '@inertiajs/react';
import { Bar, BarChart, CartesianGrid, LabelList, XAxis, YAxis, Tooltip, ResponsiveContainer } from 'recharts';
import LegacyPageShell from '../../Components/LegacyPageShell';
import SelectCombobox from '../../Components/SelectCombobox';
import SearchableCombobox from '../../Components/SearchableCombobox';

const number = (value) => value == null ? '—' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 1 }).format(value);
const money = (value) => value == null ? '—' : `Rp ${number(value)}`;
const shortMoney = (value) => new Intl.NumberFormat('id-ID', { notation: 'compact', maximumFractionDigits: 1 }).format(value);

function CostTooltip({ active, payload, label }) {
    if (!active || !payload?.length) return null;
    return <div className="diklat-dashboard-tooltip"><strong>{label}</strong>{payload.map((item) => <p key={item.dataKey}>{item.name}: {money(item.value)}</p>)}</div>;
}
function Panel({ title, children }) {
    return <section className="simpeg-card diklat-dashboard-panel"><h2>{title}</h2>{children}</section>;
}
function Legend({ quarter = false }) {
    return <div className="diklat-dashboard-legend"><span><i className="is-budget" />Anggaran RBB: —</span><span><i className={quarter ? 'is-quarter' : 'is-actual'} />Realisasi pemakaian</span></div>;
}

export default function DiklatDashboard({ totals, quarters, categories, coverage, filters, years, offices, officeLocked }) {
    // RBB, JP and skill composition have no authoritative source yet.
    // Activity budgets must not be substituted for an RBB allocation.
    const quarterData = quarters.map((row) => ({ ...row, rbb: null }));
    const maxCost = Math.max(0, ...categories.map((row) => row.cost ?? 0));
    const metrics = [
        { label: `Total kegiatan ${filters.tahun}`, value: number(totals.activities), unit: 'Pelatihan', detail: 'Kegiatan teridentifikasi dari riwayat peserta.' },
        { label: 'Total partisipasi peserta', value: number(totals.participations), unit: 'Partisipasi', detail: `Rata-rata ${number(totals.average)} kegiatan per pegawai peserta.` },
        { label: 'Akumulasi jam pelatihan (JP)', value: '—', unit: 'JP', detail: 'Rata-rata — JP / SDM', tone: 'is-training-hours' },
        { label: 'Komposisi materi diklat', value: '—', unit: 'Hard Skill', detail: '— JP Hard Skill · — JP Soft Skill', tone: 'is-skill-composition' },
    ];
    const budgetMetrics = [
        { label: `Total pagu anggaran RBB ${filters.tahun}`, value: '—', detail: 'Target RBB: —' },
        { label: 'Total realisasi pemakaian', value: money(totals.cost), detail: 'Penyerapan: — · Biaya peserta yang tercatat' },
        { label: 'Sisa anggaran (pagu RBB)', value: '—', detail: 'Sisa alokasi: —' },
        { label: 'Volume & output diklat', value: `${number(totals.activities)} Diklat | — JP`, detail: `${number(totals.participations)} partisipasi · ${number(totals.employees)} pegawai peserta` },
    ];
    function submit(event) {
        event.preventDefault();
        router.get('/diklat/dashboard', Object.fromEntries(new FormData(event.currentTarget)), { preserveScroll: true, replace: true });
    }
    return <LegacyPageShell title="Dashboard Diklat">
        <Head title="Dashboard Diklat" />
        <div className="diklat-dashboard">
            <header className="diklat-dashboard-header">
                <div><p className="simpeg-muted text-sm">Pengembangan kompetensi</p><h1 className="simpeg-text">Dashboard Diklat</h1><p className="simpeg-muted">Ringkasan kegiatan dan pemakaian anggaran tahun {filters.tahun}.</p></div>
                <Link className="simpeg-config-secondary-action" href={`/diklat?tahun=${filters.tahun}${filters.kantor ? `&kantor=${encodeURIComponent(filters.kantor)}` : ''}`}>Lihat pelatihan</Link>
            </header>
            <form onSubmit={submit} className="simpeg-card diklat-dashboard-filters">
                <SelectCombobox id="training-dashboard-year" name="tahun" label="Tahun diklat" value={filters.tahun} options={years} />
                <SearchableCombobox id="training-dashboard-office" name="kantor" label="Kantor peserta" value={filters.kantor} options={offices} optionValue={(item) => item.kode} optionLabel={(item) => item.nama} placeholder="Semua kantor" disabled={officeLocked} />
                <button type="submit" className="simpeg-action-primary">Terapkan</button>
                {!officeLocked && <Link href={`/diklat/dashboard?tahun=${filters.tahun}`} className="simpeg-config-secondary-action">Reset kantor</Link>}
            </form>
            <section className="simpeg-card diklat-dashboard-stat-strip" aria-label="Ringkasan kegiatan dan jam pelatihan">
                {metrics.map(({ label, value, unit, detail, tone }) => <div key={label} className={tone || ''}><h2>{label}</h2><p className="diklat-dashboard-strip-value">{value}<span>{unit}</span></p><p className="simpeg-muted">{detail}</p></div>)}
            </section>
            <div className="diklat-dashboard-reference-body">
                <div className="diklat-dashboard-budget-grid">
                    {budgetMetrics.map(({ label, value, detail }) => <section key={label} className="simpeg-card diklat-dashboard-budget-card"><h2>{label}</h2><p className="diklat-dashboard-budget-value">{value}</p><p className="simpeg-muted">{detail}</p></section>)}
                </div>
                <div className="diklat-dashboard-charts">
                    <Panel title="Perbandingan pagu RBB vs realisasi per triwulan (TW I–IV)">
                        <div className="diklat-dashboard-chart" role="img" aria-label={`Grafik anggaran RBB dan biaya diklat per triwulan tahun ${filters.tahun}; anggaran RBB belum tersedia`}>
                            <ResponsiveContainer width="100%" height="100%"><BarChart data={quarterData} margin={{ top: 26, right: 16, bottom: 4, left: 8 }}><CartesianGrid vertical={false} strokeDasharray="3 3" /><XAxis dataKey="label" tick={{ fontSize: 11 }} tickLine={false} /><YAxis tickFormatter={shortMoney} tick={{ fontSize: 11 }} tickLine={false} width={60} /><Tooltip content={<CostTooltip />} cursor={{ fill: 'rgba(37,99,235,0.06)' }} /><Bar dataKey="rbb" name="Anggaran RBB" fill="#e3ac32" radius={[3, 3, 0, 0]} maxBarSize={44} /><Bar dataKey="cost" name="Realisasi pemakaian" fill="#0785b2" radius={[3, 3, 0, 0]} maxBarSize={44}><LabelList dataKey="cost" position="top" formatter={(value) => value == null ? '—' : `Rp ${shortMoney(value)}`} fontSize={10} fill="var(--simpeg-text)" /></Bar></BarChart></ResponsiveContainer>
                        </div>
                        <Legend quarter />
                        <details className="diklat-dashboard-chart-data"><summary>Lihat angka per triwulan</summary><ul>{quarters.map((row) => <li key={row.label}>{row.label}: RBB — · Realisasi {money(row.cost)} · {number(row.participations)} partisipasi</li>)}</ul></details>
                    </Panel>
                    <Panel title="Realisasi pemakaian berdasarkan kategori diklat">
                        <div className="diklat-dashboard-comparison-bars">
                            {categories.length ? categories.map((row) => <div className="diklat-dashboard-comparison-row" key={row.key || row.label}>
                                <span className="diklat-dashboard-category-label">{row.label}</span>
                                <div className="diklat-dashboard-category-series">
                                    <div className="diklat-dashboard-series-line"><div className="diklat-dashboard-missing-bar" /><span>—</span></div>
                                    <div className="diklat-dashboard-series-line"><div className="diklat-dashboard-bar-track"><div style={{ width: `${maxCost > 0 && row.cost != null ? row.cost / maxCost * 100 : 0}%` }} /></div><strong>{row.cost == null ? '—' : `Rp ${shortMoney(row.cost)}`}</strong></div>
                                </div>
                            </div>) : <div className="diklat-dashboard-chart-placeholder">—<p className="simpeg-muted">Belum ada kategori pada hasil filter.</p></div>}
                        </div>
                        <Legend />
                    </Panel>
                </div>
                <Panel title={`Tabel evaluasi realisasi pemakaian anggaran RBB diklat ${filters.tahun}`}>
                    <div className="diklat-dashboard-table-wrap"><table><caption className="sr-only">Evaluasi anggaran RBB dan realisasi diklat. Tanda — berarti data belum tersedia.</caption><thead><tr><th>No</th><th>Kategori / pos diklat</th><th className="is-number">Anggaran RBB {filters.tahun}</th><th className="is-number">Realisasi pemakaian</th><th className="is-number">Sisa pagu RBB</th><th className="is-number">% Realisasi</th><th>Output kegiatan</th></tr></thead><tbody>
                        {categories.length ? categories.map((row, index) => <tr key={row.key || row.label}><td>{index + 1}</td><td>{row.label}</td><td className="is-number">—</td><td className="is-number">{money(row.cost)}</td><td className="is-number">—</td><td className="is-number">—</td><td>{number(row.activities)} kegiatan · {number(row.participations)} partisipasi · — JP</td></tr>) : <tr><td colSpan={7}>Belum ada data pada tahun dan kantor terpilih.</td></tr>}
                    </tbody><tfoot><tr><th colSpan={2}>Total</th><td className="is-number">—</td><td className="is-number">{money(totals.cost)}</td><td className="is-number">—</td><td className="is-number">—</td><td>{number(totals.activities)} kegiatan · {number(totals.participations)} partisipasi · — JP</td></tr></tfoot></table></div>
                </Panel>
            </div>
            <details className="diklat-dashboard-data-notes"><summary>Keterangan & kelengkapan data</summary><div>
                <p>Tanda — menunjukkan data belum tersedia. JP, komposisi hard/soft skill, pagu RBB, sisa pagu, dan persentase penyerapan belum memiliki sumber data yang memadai.</p>
                <p>Kegiatan dihitung sekali per master atau kombinasi nama, penyelenggara, dan tanggal. Ringkasan mencakup tahun terpilih, bukan perhitungan YTD.</p>
                {coverage.budget_visible && totals.budget != null && <p>Anggaran kegiatan pada master: {money(totals.budget)}. Nilai ini tidak digunakan sebagai pagu RBB.</p>}
                {!coverage.budget_visible && <p>Anggaran master tidak dirinci per kantor karena belum ada data alokasinya.</p>}
                {coverage.unlinked > 0 && <p>{number(coverage.unlinked)} partisipasi belum tertaut ke master. Biayanya tetap masuk total dan dipisahkan dari kategori master.</p>}
                {coverage.unknown_costs > 0 && <p>{number(coverage.unknown_costs)} partisipasi belum memiliki nilai biaya; realisasi hanya menjumlahkan nilai yang tercatat.</p>}
                {coverage.missing_dates > 0 && <p>{number(coverage.missing_dates)} partisipasi tidak masuk grafik triwulan karena tanggal belum valid atau tidak sesuai tahun riwayat.</p>}
                {coverage.unidentified > 0 && <p>{number(coverage.unidentified)} partisipasi belum cukup lengkap untuk mengidentifikasi kegiatan unik.</p>}
            </div></details>
        </div>
    </LegacyPageShell>;
}
