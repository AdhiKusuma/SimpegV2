import SearchField from '../../Components/SearchField';
import { Head, Link, router, usePage } from '@inertiajs/react';
import PageJumpControls from '../../Components/PageJumpControls';
import { useRef, useState } from 'react';
import ExportDropdown from '../../Components/ExportDropdown';
import IconAction from '../../Components/IconAction';
import LegacyPageShell from '../../Components/LegacyPageShell';
import ListSummaryCards from '../../Components/ListSummaryCards';
import MobileFilterGroup from '../../Components/MobileFilterGroup';
import SearchableCombobox from '../../Components/SearchableCombobox';
import SelectCombobox from '../../Components/SelectCombobox';

const ALL_DIVISIONS = '__all__';

export default function EmployeesIndex({ employees, offices, divisions, positions, employmentStatuses, years, filters, canManage, summaryCards = [], positionCards = [], overviewCards = [] }) {
    const { flash } = usePage().props;
    const [officeValue, setOfficeValue] = useState(String(filters.kantor || ''));
    const [divisionValue, setDivisionValue] = useState(String(filters.divisi || ''));
    const [positionValue, setPositionValue] = useState(String(filters.jabatan || ''));
    const [divisionOptions, setDivisionOptions] = useState(divisions || []);
    const [positionOptions, setPositionOptions] = useState(positions || []);
    const [loadingOptions, setLoadingOptions] = useState(false);
    const [positionSearch, setPositionSearch] = useState('');
    const showTable = Boolean(filters.jabatan || filters.view === 'list');
    const overviewTotal = overviewCards[0]?.value || 0;
    const visiblePositionCards = positionCards.filter((card) => card.label.toLocaleLowerCase('id-ID').includes(positionSearch.trim().toLocaleLowerCase('id-ID')));
    function positionUrl(position = '') {
        const params = new URLSearchParams();
        Object.entries(filters).forEach(([key, value]) => { if (value && !['jabatan', 'view', 'page'].includes(key)) params.set(key, value); });
        if (position) params.set('jabatan', position);
        return `/pegawai?${params.toString()}`;
    }
    const optionRequest = useRef(null);
    const withFilters = (url) => {
        const params = new URLSearchParams();
        Object.entries(filters).forEach(([key, value]) => { if (value) params.set(key, value); });
        const query = params.toString();
        return query ? `${url}?${query}` : url;
    };

    async function changeOffice(nextOffice) {
        setOfficeValue(nextOffice);
        setDivisionValue('');
        setPositionValue('');
        setDivisionOptions([]);
        setPositionOptions([]);
        optionRequest.current?.abort();

        const controller = new AbortController();
        optionRequest.current = controller;
        setLoadingOptions(true);

        try {
            const params = new URLSearchParams({ kantor: nextOffice, tab: filters.tab });
            const response = await fetch(`/pegawai/filter-options?${params}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            });

            if (!response.ok) throw new Error('Filter options request failed');
            const options = await response.json();
            setDivisionOptions(options.divisions || []);
            setPositionOptions(options.positions || []);
        } catch (error) {
            if (error.name !== 'AbortError') {
                setDivisionOptions([]);
                setPositionOptions([]);
            }
        } finally {
            if (!controller.signal.aborted) setLoadingOptions(false);
        }
    }

    async function changeDivision(nextDivision) {
        setDivisionValue(nextDivision);
        setPositionValue('');
        setPositionOptions([]);
        optionRequest.current?.abort();

        const controller = new AbortController();
        optionRequest.current = controller;
        setLoadingOptions(true);

        try {
            const params = new URLSearchParams({ kantor: officeValue, divisi: nextDivision, tab: filters.tab });
            const response = await fetch(`/pegawai/filter-options?${params}`, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: controller.signal,
            });

            if (!response.ok) throw new Error('Position options request failed');
            const options = await response.json();
            setPositionOptions(options.positions || []);

        } catch (error) {
            if (error.name !== 'AbortError') setPositionOptions([]);
        } finally {
            if (!controller.signal.aborted) setLoadingOptions(false);
        }
    }

    const divisionChoices = [{ value: ALL_DIVISIONS, label: 'Semua unit / divisi' }, ...divisionOptions];

    function submit(event) {
        event.preventDefault();
        const form = new FormData(event.currentTarget);
        if (showTable || form.get('search')) form.set('view', 'list');
        router.get('/pegawai', Object.fromEntries(form.entries()), { preserveState: false, replace: true });
    }

    return (
        <LegacyPageShell title="Data Pegawai">
            <Head title="Data Pegawai" />
            <div className="employees-index-header mb-6">
                <div className="employees-index-heading">
                    <p className="mb-2 text-sm font-semibold uppercase tracking-[0.18em] text-blue-600">Data Pegawai</p>
                    <h1 className="text-3xl font-extrabold tracking-tight text-slate-900">Kelola data pegawai</h1>
                    <p className="mt-2 text-slate-500">Kelola data pegawai, jabatan, status aktif, dan histori purna.</p>
                </div>
                <div className="employees-index-export-box" aria-label="Aksi data pegawai">
                    <ExportDropdown items={[
                        { href: withFilters('/pegawai/export/import'), label: 'Export pegawai (format import)' },
                        { href: withFilters('/pegawai/export'), label: 'Export XLSX' },
                        { href: withFilters('/pegawai/export/detail'), label: 'Export detail XLSX' },
                        { href: withFilters('/pegawai/export/pdf'), label: 'Cetak / simpan PDF', target: '_blank' },
                    ]} />
                    {canManage && <div className="employees-index-action-group">
                        <div className="employees-index-action-buttons">
                            <Link href="/pegawai/create" className="employees-index-action simpeg-action-primary inline-flex min-h-11 items-center rounded-xl px-4 py-2 text-sm font-bold transition focus:outline-none focus:ring-4 focus:ring-blue-600/20">Tambah pegawai</Link>
                            <Link href={`/pegawai/import?tab=${encodeURIComponent(filters.tab || 'active')}`} className="employees-index-action employees-index-action--import inline-flex min-h-11 items-center rounded-xl border px-4 py-2 text-sm font-bold transition focus:outline-none focus:ring-4">Import XLSX</Link>
                        </div>
                    </div>}
                </div>
            </div>
            {flash?.success && <div className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800" role="status">{flash.success}</div>}

            <div className="simpeg-filter-shell">
                    <form id="employees-filter-form" onSubmit={submit} className="relative z-20 simpeg-filter-toolbar simpeg-filter-toolbar--mobile-panel simpeg-table-filter-form">
                        <MobileFilterGroup id="employees-mobile-filters" activeCount={Number(Boolean(filters.search)) + Number(Boolean(officeValue)) + Number(Boolean(divisionValue)) + Number(Boolean(positionValue)) + Number(Boolean(filters.year)) + Number(Boolean(filters.status_kepeg))}>
                            <SearchField id="search" name="search" defaultValue={filters.search} placeholder="Cari nama atau ID pegawai" label="Cari nama / ID pegawai" />
                            <div className="employees-index-filter-content">
                                <div className="employees-index-filter-grid">
                                    <SearchableCombobox id="kantor" name="kantor" label="Kantor / Area" value={officeValue} onChange={changeOffice} options={offices} optionValue={(office) => office.kode_kantor_detail} optionLabel={(office) => office.nama_kantor || office.kode_kantor_detail} optionDescription={(office) => office.level || (/wilayah/i.test(office.nama_kantor || '') ? 'KANWIL' : '')} placeholder="Cari kantor atau area" maxOptions={offices.length} />
                                    <SearchableCombobox id="employee-division" name="divisi" label="Divisi / Unit Kerja" value={divisionValue} onChange={changeDivision} options={divisionChoices} optionDescription={(option) => option.description || ''} placeholder={loadingOptions ? 'Memuat unit kerja…' : 'Pilih unit/divisi'} disabled={loadingOptions} description={divisionOptions.length === 0 && !loadingOptions ? 'Belum ada unit/divisi dalam cakupan ini.' : undefined} />
                                    <SearchableCombobox id="employee-position" name="jabatan" label="Jabatan" value={positionValue} onChange={setPositionValue} options={positionOptions} placeholder={loadingOptions ? 'Memuat jabatan…' : 'Cari jabatan'} disabled={loadingOptions} />
                                    <SelectCombobox id="employee-start-year" name="year" label="Tahun mulai kerja" value={filters.year} options={years} emptyLabel="Semua tahun" />
                                    <SelectCombobox id="employee-employment-status" name="status_kepeg" label="Status kepegawaian" value={filters.status_kepeg} options={employmentStatuses} emptyLabel="Semua status" />

                                </div>
                            </div>
                        </MobileFilterGroup>
                        <input type="hidden" name="tab" value={filters.tab} />
                    </form>
            </div>

            {!showTable && <div className="employees-position-overview">
                <ListSummaryCards cards={overviewCards} />
            </div>}
            {!showTable && <section aria-labelledby="employee-positions-title" className="mb-6">
                <div className="mb-4 flex flex-wrap items-end justify-between gap-3">
                    <div><h2 id="employee-positions-title" className="simpeg-text text-lg font-semibold">Daftar jabatan pegawai</h2><p className="simpeg-muted mt-1 text-sm">{positionCards.length} jabatan sesuai filter dan cakupan akses. Pilih jabatan untuk melihat pegawai.</p></div>
                    <SearchField id="employee-position-card-search" label="Cari jabatan" value={positionSearch} onChange={(event) => setPositionSearch(event.target.value)} placeholder="Nama jabatan" className="w-full sm:max-w-xs" />
                </div>
                <div className="employees-position-card-grid">
                    {visiblePositionCards.map((card) => <Link key={card.label} href={positionUrl(card.label)} className="employees-position-card simpeg-card rounded-xl border p-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-600">
                        <div className="employees-position-card-heading"><h3 className="simpeg-text text-sm font-semibold">{card.label}</h3>{card.tag && <span className="employees-position-tag">{card.tag}</span>}</div>
                        <div className="mt-4 flex flex-wrap items-baseline justify-between gap-2"><strong className="simpeg-text text-2xl tabular-nums">{Number(card.total).toLocaleString('id-ID')}</strong><span className="simpeg-muted text-xs">{overviewTotal ? (card.total / overviewTotal * 100).toLocaleString('id-ID', { maximumFractionDigits: 2 }) : 0}% pegawai</span></div>
                        <div className="mt-3 space-y-1"><p className="simpeg-muted text-xs">{card.scope_status}</p><p className="simpeg-muted text-xs">{card.office_summary}</p></div>
                        <p className="simpeg-muted mt-3 text-xs">Lihat daftar pegawai →</p>
                    </Link>)}
                </div>
                {!visiblePositionCards.length && <p className="simpeg-card simpeg-muted rounded-xl border p-6 text-center text-sm">Tidak ada jabatan yang sesuai pencarian dan filter.</p>}
            </section>}
            {showTable && <>
            <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                <div><Link href={positionUrl()} className="simpeg-utility inline-flex min-h-11 items-center rounded-xl border px-4 text-sm">← Semua jabatan</Link><h2 className="simpeg-text mt-3 text-lg font-semibold">{filters.jabatan || 'Daftar pegawai'}</h2></div>
            </div>
            <ListSummaryCards cards={summaryCards} />
            <section className="employees-index-page">
                <div className="employees-index-table-card"><div className="employees-index-table-scroll simpeg-table-scroll overflow-x-auto"><table className="min-w-full text-left"><thead className="border-b border-slate-100 text-xs uppercase tracking-wide text-slate-500"><tr><th className="px-5 py-4" data-column="compact">No</th><th className="px-5 py-4">Pegawai</th><th className="px-5 py-4">TTL</th><th className="px-5 py-4">Jabatan</th><th className="px-5 py-4">Unit Kerja</th><th className="px-5 py-4">Status</th><th className="px-5 py-4">Masa Kerja</th><th className="px-5 py-4">Masa Jabatan</th><th className="px-5 py-4">Mulai</th><th className="px-5 py-4">Kontak</th><th className="px-5 py-4 text-right" data-column="compact">Aksi</th></tr></thead><tbody className="divide-y divide-slate-100">{employees.data.length === 0 ? <tr><td colSpan="11" className="px-5 py-12 text-center text-sm text-slate-500">Data tidak ditemukan.</td></tr> : employees.data.map((employee, index) => <tr key={JSON.stringify([employee.id_peg, employee.jabatan, employee.kantor, employee.divisi])} className="align-top transition hover:bg-slate-50"><td className="px-5 py-4 text-sm simpeg-muted">{(employees.from || 1) + index}</td><td className="px-5 py-4"><div className="flex flex-wrap items-center gap-x-2 gap-y-1"><span className="font-bold text-slate-800">{employee.nama || '-'}</span><span className="inline-block shrink-0 whitespace-nowrap rounded bg-slate-100 px-2 py-1 font-mono text-xs text-slate-500">{employee.id_peg}</span></div></td><td className="px-5 py-4 text-sm text-slate-600">{employee.ttl || '-'}</td><td className="px-5 py-4"><span className="block text-sm font-semibold text-slate-800">{employee.jabatan || 'Belum ada jabatan'}</span></td><td className="px-5 py-4"><span className="mt-1 block text-xs font-semibold text-blue-600">{employee.kantor || '-'}</span>{employee.divisi && <span className="mt-1 block text-xs text-slate-400">{employee.divisi}</span>}</td><td className="px-5 py-4 text-sm simpeg-text">{employee.status_kepeg || '-'}</td><td className="px-5 py-4 text-sm simpeg-text">{employee.masa_kerja || '-'}</td><td className="employees-position-tenure px-5 py-4 text-sm"><span className="employees-position-tenure-value simpeg-text">{employee.masa_jabatan && employee.masa_jabatan !== '-' ? employee.masa_jabatan : 'Belum tercatat'}</span>{employee.tmt_jabatan && employee.masa_jabatan !== '-' && <span className="employees-position-tenure-date simpeg-muted">{employee.masa_jabatan === 'Belum dimulai' ? 'Mulai' : 'Sejak'} {employee.tmt_jabatan}</span>}</td><td className="whitespace-nowrap px-5 py-4 text-sm text-slate-600">{employee.tmt_kerja || '-'}</td><td className="px-5 py-4 text-sm text-slate-600">{employee.telp || '-'}</td><td className="px-5 py-4"><div className="flex justify-end gap-2"><IconAction variant="view" href={`/pegawai/${encodeURIComponent(employee.id_peg)}?tab=${encodeURIComponent(filters.tab || 'active')}`} label="Detail pegawai" />{canManage && <IconAction href={`/pegawai/${employee.id_peg}/edit`} label="Edit data pegawai" />}</div></td></tr>)}</tbody></table></div></div>
                <div className="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 p-4 text-sm text-slate-500"><span>Menampilkan {employees.from || 0}–{employees.to || 0} dari {employees.total} data</span><div className="flex gap-2"><PageJumpControls paginator={employees} /></div></div>
            </section>
            </>}
        </LegacyPageShell>
    );
}
