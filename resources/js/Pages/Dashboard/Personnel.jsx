import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { Bar, BarChart, CartesianGrid, Label, Legend, Line, LineChart, Pie, PieChart, ReferenceLine, XAxis, YAxis } from 'recharts';
import LegacyPageShell from '../../Components/LegacyPageShell';
import SelectCombobox from '../../Components/SelectCombobox';
import EmployeeHistoryDialog from '../../Components/EmployeeHistoryDialog';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '../../Components/ui/card';
import { ChartContainer, ChartTooltip, ChartTooltipContent } from '../../Components/ui/chart';

const n = (value) => value == null ? '—' : new Intl.NumberFormat('id-ID', { maximumFractionDigits: 1 }).format(value);
const ink = (name) => `var(--personnel-${name})`;
const colors = ['blue', 'teal', 'amber', 'violet', 'cyan', 'slate'].map(ink);
const unitColors = { 'Kantor Pusat': ink('blue'), 'Kantor Cabang & Kas': ink('teal'), 'Kantor Wilayah': ink('amber') };
const statusColors = { Tetap: ink('teal'), Kontrak: ink('blue'), THL: ink('amber'), Outsourcing: ink('violet'), 'Calon Pegawai': ink('cyan'), Lainnya: ink('slate') };
const educationColors = { 'SD / SMP': ink('slate'), 'SMA / SMK': ink('amber'), Diploma: ink('cyan'), S1: ink('blue'), 'S2 / S3': ink('violet'), 'Belum tercatat': ink('muted') };
const functionColors = { 'Fungsi Bisnis': ink('teal'), 'Fungsi Operasional': ink('blue'), 'Non Staf': ink('amber'), 'Belum terklasifikasi': ink('slate') };
const exitColors = { 'Pengunduran Diri': ink('amber'), Pensiun: ink('violet'), 'Pensiun Dini': ink('cyan'), PTDH: ink('coral'), 'Pemberhentian Lainnya': ink('slate'), 'Meninggal Dunia': ink('muted') };
const centralColor = (row) => row.label.startsWith('Pusat · ') ? unitColors['Kantor Pusat'] : unitColors['Kantor Wilayah'];
const functionKeys = ['Fungsi Bisnis', 'Fungsi Operasional', 'Non Staf', 'Belum terklasifikasi'];
const yearOptions = Array.from({ length: 101 }, (_, i) => ({ value: String(2100 - i), label: String(2100 - i) }));
const sorted = (data) => [...data].sort((a, b) => (b.value ?? b.total) - (a.value ?? a.total));
const trendConfig = { incoming: { label: 'Pegawai masuk', color: ink('teal') }, outgoing: { label: 'Pegawai keluar', color: ink('coral') } };

function Panel({ title, subtitle, children }) {
    return <Card className="personnel-chart-panel"><CardHeader className="personnel-card-header"><CardTitle>{title}</CardTitle>{subtitle && <CardDescription>{subtitle}</CardDescription>}</CardHeader><CardContent className="personnel-card-content">{children}</CardContent></Card>;
}
function Group({ title, subtitle, children, triple = false }) {
    const section = useRef(null);
    const [visible, setVisible] = useState(false);
    useEffect(() => {
        if (typeof IntersectionObserver === 'undefined') { setVisible(true); return undefined; }
        const observer = new IntersectionObserver(([entry]) => {
            if (entry.isIntersecting) { setVisible(true); observer.disconnect(); }
        }, { rootMargin: '250px' });
        if (section.current) observer.observe(section.current);
        return () => observer.disconnect();
    }, []);
    return <section ref={section} className="personnel-section"><header><h2>{title}</h2><p className="simpeg-muted">{subtitle}</p></header>{visible ? <div className={triple ? 'personnel-three-grid' : 'personnel-two-grid'}>{children}</div> : <div className="personnel-chart-placeholder simpeg-muted" role="status">Grafik dimuat saat bagian ini terlihat.</div>}</section>;
}
function ChartDetails({ title, headers, rows }) {
    if (!rows.length) return null;
    return <EmployeeHistoryDialog title={title} trigger="Lihat rincian angka"><div className="personnel-table-wrap personnel-detail-table"><table><caption className="sr-only">{title}</caption><thead><tr>{headers.map((header) => <th key={header} scope="col">{header}</th>)}</tr></thead><tbody>{rows.map((row, index) => <tr key={index}>{row.map((value, i) => <td key={i}>{value}</td>)}</tr>)}</tbody></table></div></EmployeeHistoryDialog>;
}
function PersonnelTooltip({ percent = false, ...props }) {
    return <ChartTooltipContent {...props} hideLabel indicator="dot" className="personnel-chart-tooltip" formatter={(value, name, item) => <div className="personnel-tooltip-row"><span className="personnel-tooltip-dot" style={{ background: item.payload?.fill || item.color }} /><span className="personnel-tooltip-label">{item.payload?.label && item.dataKey === 'value' ? item.payload.label : name}</span><strong>{percent ? `${n(item.payload?.[`${item.dataKey}_count`])} pegawai (${n(value)}%)` : n(value)}</strong></div>} />;
}
function Donut({ data, title, showDetails = true, palette = {} }) {
    const total = data.reduce((sum, row) => sum + row.value, 0);
    const chartData = data.map((row, i) => ({ ...row, fill: palette[row.label] || colors[i % colors.length] }));
    const config = { value: { label: 'Pegawai' } };
    return <div><div className="personnel-donut" role="img" aria-label={`${title}: ${data.map((row) => `${row.label} ${row.value}`).join(', ') || 'Belum ada data'}`}>
        {total > 0 ? <ChartContainer config={config} className="personnel-chart-frame"><PieChart><Pie isAnimationActive={false} data={chartData} nameKey="label" dataKey="value" innerRadius="62%" outerRadius="84%" paddingAngle={2} strokeWidth={3}><Label content={({ viewBox }) => viewBox && 'cx' in viewBox ? <text x={viewBox.cx} y={viewBox.cy} textAnchor="middle" dominantBaseline="middle"><tspan x={viewBox.cx} y={viewBox.cy - 8} className="personnel-donut-number">{n(total)}</tspan><tspan x={viewBox.cx} y={viewBox.cy + 16} className="personnel-donut-caption">{title}</tspan></text> : null} /></Pie><ChartTooltip cursor={false} offset={16} wrapperStyle={{ zIndex: 50 }} content={<PersonnelTooltip />} /></PieChart></ChartContainer> : <p className="personnel-empty simpeg-muted">Belum ada data.</p>}
    </div><ul className="personnel-legend">{data.map((row, i) => <li key={row.label}><i style={{ background: palette[row.label] || colors[i % colors.length] }} /><span>{row.label}: <strong>{n(row.value)}</strong> ({total ? n(row.value / total * 100) : 0}%)</span></li>)}</ul>{showDetails && <ChartDetails title={`Rincian ${title}`} headers={['Kelompok', 'Pegawai', 'Persentase']} rows={data.map((row) => [row.label, n(row.value), `${total ? n(row.value / total * 100) : 0}%`])} />}</div>;
}
function AttendancePlaceholder() {
    return <section className="personnel-attendance-ratio" aria-labelledby="personnel-attendance-ratio-title">
        <h4 id="personnel-attendance-ratio-title">Rasio kehadiran hari ini</h4>
        <div className="personnel-attendance-ring" role="img" aria-label="Rasio kehadiran hari ini belum tersedia. Data hadir dan tidak hadir belum terhubung.">
            <svg viewBox="0 0 160 160" aria-hidden="true"><circle cx="80" cy="80" r="62" fill="none" stroke="var(--simpeg-border)" strokeWidth="20" /><text x="80" y="76" textAnchor="middle" dominantBaseline="middle" className="personnel-donut-number">—</text><text x="80" y="100" textAnchor="middle" className="personnel-donut-caption">Kehadiran</text></svg>
        </div>
        <dl className="personnel-attendance-legend"><div><dt><i className="is-present" />Hadir</dt><dd>— pegawai</dd></div><div><dt><i className="is-absent" />Tidak hadir</dt><dd>— pegawai</dd></div></dl>
        <p className="simpeg-muted personnel-subtitle">Menunggu integrasi absensi. Cuti/izin ditampilkan terpisah.</p>
    </section>;
}
function OfficeAxisTick({ x, y, payload }) {
    const original = String(payload.value);
    const label = original.replace(/^Kantor Pusat · /, '').replace(/^Kantor Wilayah · /, '').replace(/^Kantor Wilayah /, 'Kanwil ');
    const words = label.split(/\s+/);
    const lines = [''];
    words.forEach((word) => {
        const last = lines.length - 1;
        if ((lines[last] + ' ' + word).trim().length > 23 && lines[last]) lines.push(word);
        else lines[last] = (lines[last] + ' ' + word).trim();
    });
    const visible = lines.slice(0, 2);
    if (lines.length > 2) visible[1] = visible[1].slice(0, 21) + '…';
    return <text x={x - 8} y={y} textAnchor="end" fill="var(--simpeg-muted)" fontSize={10}><title>{original}</title>{visible.map((line, i) => <tspan key={i} x={x - 8} dy={i === 0 ? (visible.length === 1 ? '0.35em' : '-0.2em') : '1.2em'}>{line}</tspan>)}</text>;
}
function Bars({ data, keys = ['value'], percent = false, average = false, order = true, title = 'Rincian data grafik', palette = {}, color = ink('blue'), colorBy, legend = [] }) {
    const rows = (order ? sorted(data) : data).map((row) => {
        if (!percent) return keys.length === 1 ? { ...row, fill: colorBy ? colorBy(row) : color } : row;
        const copy = { ...row };
        keys.forEach((key) => { copy[`${key}_count`] = row[key]; copy[key] = row.total ? row[key] / row.total * 100 : 0; });
        return copy;
    });
    const config = Object.fromEntries(keys.map((key) => [key, { label: key === 'value' ? 'Pegawai' : key }]));
    const mean = rows.length ? rows.reduce((sum, row) => sum + (row.value || 0), 0) / rows.length : 0;
    return <>{rows.length ? <div className="personnel-bars-scroll"><div style={{ height: Math.max(288, rows.length * 44 + 42), minWidth: 0, width: '100%' }} role="img" aria-label={rows.map((row) => `${row.label}: ${keys.map((key) => `${key} ${n(row[key])}${percent ? '%' : ''}`).join(', ')}`).join('; ')}><ChartContainer config={config} className="personnel-chart-frame"><BarChart data={rows} layout="vertical" margin={{ top: 10, bottom: 12, left: 0, right: 18 }}><CartesianGrid horizontal={false} stroke="var(--simpeg-border)" /><XAxis type="number" domain={percent ? [0, 100] : [0, 'auto']} ticks={percent ? [0, 25, 50, 75, 100] : undefined} allowDecimals={percent} tick={{ fontSize: 10 }} tickLine={false} axisLine={false} tickFormatter={(value) => `${n(value)}${percent ? '%' : ''}`} /><YAxis dataKey="label" type="category" width={132} tick={<OfficeAxisTick />} tickLine={false} axisLine={false} interval={0} /><ChartTooltip cursor={{ fill: 'var(--simpeg-border)', opacity: 0.25 }} wrapperStyle={{ zIndex: 50 }} content={<PersonnelTooltip percent={percent} />} />{keys.map((key, i) => <Bar isAnimationActive={false} key={key} dataKey={key} name={key === 'value' ? 'Pegawai' : key} stackId="employees" fill={keys.length === 1 ? color : (palette[key] || colors[i % colors.length])} radius={keys.length === 1 ? 4 : 0} maxBarSize={21} />)}{average && <ReferenceLine x={mean} stroke={ink('coral')} strokeWidth={1.5} strokeDasharray="4 4" />}</BarChart></ChartContainer></div></div> : <p className="personnel-empty simpeg-muted">Belum ada data.</p>}
        {keys.length > 1 && <ul className="personnel-legend is-inline">{keys.map((key, i) => <li key={key}><i style={{ background: palette[key] || colors[i % colors.length] }} />{key}</li>)}</ul>}
        {keys.length === 1 && legend.length > 0 && <ul className="personnel-legend is-inline">{legend.map(([label, swatch]) => <li key={label}><i style={{ background: swatch }} />{label}</li>)}</ul>}
        {average && rows.length > 0 && <p className="personnel-subtitle simpeg-muted">Garis putus-putus: rata-rata {n(mean)} pegawai per cabang.</p>}
        <ChartDetails title={title} headers={['Kelompok', ...keys.map((key) => key === 'value' ? 'Pegawai' : key)]} rows={data.map((row) => [row.label, ...keys.map((key) => n(row[key]))])} />
    </>;
}

export default function Personnel({ summary, trend, incomingStatus, exitTypes, leaveCounts, scopes, officeStatus, statusKeys, central, branches, education, educationKeys, positionCounts, functions, functionPositions, branchFunctions, filters, offices, dashboardLocked, asOf }) {
    const { auth = {} } = usePage().props;
    const permissions = auth.user?.permissions || [];
    const changeFilter = (key, value) => router.get('/kepegawaian/dashboard', { ...filters, [key]: value }, { preserveState: true, preserveScroll: true, replace: true });
    const cards = [
        ['Pegawai aktif', summary.active, 'Kondisi terkini', scopes.map((row) => `${row.label}: ${n(row.value)}`).join(' · ')],
        ['Pegawai masuk', summary.incoming, `Tahun ${filters.year}`, incomingStatus.map((row) => `${row.label}: ${n(row.value)}`).join(' · ')],
        ['Pegawai keluar', summary.outgoing, `Tahun ${filters.year}`, exitTypes.map((row) => `${row.label}: ${n(row.value)}`).join(' · ')],
        ['Mutasi & rotasi', summary.transitions, `Transisi jabatan ${filters.year}`, 'Perubahan jabatan atau unit setelah riwayat pertama.'],
        ['Alert pra-pensiun', summary.pre_retirement, 'Pegawai aktif usia ≥55 tahun', 'Berdasarkan tanggal lahir.'],
        ['Pensiun bulan ini', summary.retirement_month, `Bulan ${new Date().getMonth() + 1}, tahun ${filters.year}`, 'Sesuai tanggal pensiun terjadwal.'],
        ['Tingkat kehadiran hari ini', summary.attendance, 'Data absensi belum terhubung', 'Tidak dihitung dari data payroll.'],
        ['Cuti tahunan & block leave', summary.leave, 'Pegawai cuti hari ini', 'Berdasarkan tanggal cuti tersimpan.'],
        ['Dinas luar / diklat', summary.duty, 'Status harian belum tersedia', 'Riwayat diklat bukan presensi harian.'],
        ['Sakit / izin khusus', summary.sick, 'Pegawai izin hari ini', 'Berdasarkan jenis cuti tersimpan.'],
    ];
    return <LegacyPageShell title="Dashboard Kepegawaian"><Head title="Dashboard Kepegawaian" /><div className="personnel-dashboard">
        <header className="simpeg-dashboard-toolbar"><div className="simpeg-dashboard-heading"><h1 className="simpeg-text">Dashboard Kepegawaian</h1><p className="simpeg-muted">Ringkasan kepegawaian dan aktivitas organisasi.</p></div><div className="simpeg-dashboard-toolbar-actions"><Link href="/pegawai" className="simpeg-config-secondary-action">Data pegawai</Link>{permissions.includes('reports.nominative') && <Link href="/laporan/nominatif" className="simpeg-config-secondary-action">Laporan</Link>}</div><div className="simpeg-dashboard-toolbar-filters"><SelectCombobox id="personnel-scope" label={dashboardLocked ? 'Wilayah akun' : 'Wilayah'} value={filters.unit_kerja || ''} options={offices} optionValue={(office) => office.kode} optionLabel={(office) => office.nama} emptyLabel={dashboardLocked ? undefined : 'Konsolidasi'} placeholder="Konsolidasi" onChange={(value) => changeFilter('unit_kerja', value)} disabled={dashboardLocked} /><SelectCombobox id="personnel-year" label="Tahun ringkasan" value={String(filters.year)} options={yearOptions} onChange={(value) => changeFilter('year', value)} /></div></header>
        <section className="personnel-summary-grid" aria-label="Ringkasan kepegawaian">{cards.map(([label, value, detail, hint]) => <div key={label} className="simpeg-card personnel-summary"><h2>{label}</h2><p><strong>{n(value)}</strong><span>{detail}</span></p><small className="simpeg-muted">{hint || 'Tidak ada catatan pada hasil filter.'}</small></div>)}</section>
        <p className="simpeg-muted personnel-subtitle">Data aktif, usia, cuti, dan sebaran memakai kondisi {asOf}; tahun {filters.year} berlaku untuk pegawai masuk/keluar, transisi jabatan, dan jadwal pensiun. Tanda —: sumber data belum tersedia.</p>
        <div className="personnel-top-charts">
            <Panel title="Tren pegawai masuk & keluar" subtitle={`Per bulan pada tahun ${filters.year}`}><div className="personnel-line-chart"><ChartContainer config={trendConfig} className="personnel-chart-frame"><LineChart data={trend} margin={{ left: -20, top: 12, right: 15, bottom: 5 }}><CartesianGrid vertical={false} stroke="var(--simpeg-border)" /><XAxis dataKey="label" tick={{ fontSize: 10 }} axisLine={false} tickLine={false} /><YAxis tick={{ fontSize: 10 }} allowDecimals={false} axisLine={false} tickLine={false} /><ChartTooltip wrapperStyle={{ zIndex: 50 }} content={<PersonnelTooltip />} /><Legend wrapperStyle={{ fontSize: 11 }} /><Line isAnimationActive={false} type="monotone" dataKey="incoming" name="Pegawai masuk" stroke="var(--color-incoming)" strokeWidth={2} dot={false} activeDot={{ r: 4 }} /><Line isAnimationActive={false} type="monotone" dataKey="outgoing" name="Pegawai keluar" stroke="var(--color-outgoing)" strokeWidth={2} dot={false} activeDot={{ r: 4 }} /></LineChart></ChartContainer></div><ChartDetails title={`Tren pegawai tahun ${filters.year}`} headers={['Bulan', 'Pegawai masuk', 'Pegawai keluar']} rows={trend.map((row) => [row.label, n(row.incoming), n(row.outgoing)])} /></Panel>
            <Panel title="Komposisi pegawai masuk / keluar"><div className="personnel-mini-donuts"><Donut palette={statusColors} data={incomingStatus} title="Masuk" showDetails={false} /><Donut palette={exitColors} data={exitTypes} title="Keluar" showDetails={false} /></div><ChartDetails title="Rincian pegawai masuk dan keluar" headers={['Pergerakan', 'Kelompok', 'Pegawai']} rows={[...incomingStatus.map((row) => ['Masuk', row.label, n(row.value)]), ...exitTypes.map((row) => ['Keluar', row.label, n(row.value)])]} /></Panel>
            <Panel title="Kehadiran & status kerja harian"><AttendancePlaceholder /><dl className="personnel-daily-status">{leaveCounts.map((row) => <div key={row.label}><dt>{row.label}</dt><dd>{n(row.value)} pegawai</dd></div>)}</dl><ChartDetails title="Kehadiran dan status kerja hari ini" headers={['Status', 'Jumlah pegawai']} rows={[["Hadir", '—'], ['Tidak hadir', '—'], ...leaveCounts.map((row) => [row.label, n(row.value)])]} /></Panel>
        </div>
        <Group title="Statistik sebaran SDM per unit kerja" subtitle={`Kondisi terkini · ${n(summary.active)} pegawai aktif dalam cakupan filter`}>
            <Panel title="1. Proporsi SDM per kategori unit kerja"><Donut palette={unitColors} data={scopes} title="Total SDM" /></Panel>
            <Panel title="2. Komposisi status kepegawaian per unit kerja (%)"><Bars title="Status kepegawaian per unit kerja" data={officeStatus} keys={statusKeys} palette={statusColors} percent /></Panel>
            <Panel title="3. Rincian kantor wilayah & unit kantor pusat"><Bars title="Kantor wilayah dan unit pusat" data={central} colorBy={centralColor} legend={[["Unit pusat", unitColors['Kantor Pusat']], ["Kantor wilayah", unitColors['Kantor Wilayah']]]} /></Panel>
            <Panel title={`4. Distribusi SDM per kantor cabang (${branches.length} cabang)`}><Bars title="Distribusi pegawai per cabang" data={branches} color={ink('teal')} average /></Panel>
        </Group>
        <Group title="Sebaran jenjang pendidikan berdasarkan level jabatan" subtitle="Pendidikan tertinggi yang tercatat, satu kali per pegawai aktif.">
            <Panel title="1. Proporsi pendidikan per level jabatan (%)"><Bars title="Pendidikan per level jabatan" data={education} keys={educationKeys} palette={educationColors} percent order={false} /></Panel>
            <Panel title="2. Jumlah pegawai per level jabatan"><Bars title="Jumlah pegawai per level jabatan" data={positionCounts} color={ink('violet')} order={false} /></Panel>
        </Group>
        <Group title="Statistik kepegawaian kantor cabang berdasarkan fungsi" subtitle="Kantor cabang dan kas dalam cakupan filter. Kelompok fungsi mengikuti pemetaan jabatan; yang belum terpetakan ditampilkan terpisah." triple>
            <Panel title="1. Proporsi fungsi kepegawaian"><Donut palette={functionColors} data={functions} title="Pegawai cabang" /></Panel>
            <Panel title="2. Rincian pegawai per jabatan & fungsi"><Bars title="Pegawai per jabatan dan fungsi" data={functionPositions} colorBy={(row) => functionColors[row.function] || ink('slate')} legend={Object.entries(functionColors)} /></Panel>
            <Panel title="3. Distribusi fungsi per kantor cabang"><Bars title="Fungsi pegawai per cabang" data={branchFunctions} keys={functionKeys} palette={functionColors} /></Panel>
        </Group>
    </div></LegacyPageShell>;
}
