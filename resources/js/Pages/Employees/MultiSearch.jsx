import { Head, Link, router, usePage } from '@inertiajs/react';
import { ChevronDown, Download, Filter, RotateCcw, Save, Search, X } from 'lucide-react';
import { Fragment, useEffect, useRef, useState } from 'react';
import LegacyPageShell from '../../Components/LegacyPageShell';
import SelectCombobox from '../../Components/SelectCombobox';
import SearchableCombobox from '../../Components/SearchableCombobox';
import SearchField from '../../Components/SearchField';
import PageJumpControls from '../../Components/PageJumpControls';
import PayrollMailModal from '../../Components/PayrollMailModal';

const empty = { name: '', identity: '', unit_category: '', office_code: '', position: '', status: '', age: '', tenure: '', education: '', certification: '', discipline: '' };
const count = (v) => new Intl.NumberFormat('id-ID').format(v || 0);
const rupiah = (v) => v == null ? '—' : `Rp ${new Intl.NumberFormat('id-ID').format(v)}`;
const date = (v) => /^\d{4}-\d{2}-\d{2}/.test(v || '') ? v.slice(0, 10).split('-').reverse().join('-') : '—';
const paramsFor = (values) => new URLSearchParams(Object.entries(values).filter(([, v]) => v !== '' && v != null));

function FamilyPreview({ id, person, data, loading, error, close }) {
    return <section id={id} className="employee-combination-preview" aria-live="polite" aria-label={`Keluarga dan kerabat ${person.nama}`}><header><div><h2>Data keluarga & kekerabatan</h2><p>{`${person.nama} · ${person.id_peg}`}</p></div><button type="button" className="simpeg-utility" onClick={close} aria-label="Tutup pratinjau"><X size={17} /></button></header>
        {loading ? <p className="employee-combination-note" role="status">Memuat data keluarga…</p> : error ? <p className="employee-combination-note" role="alert">{error}</p> : <div className="employee-combination-family-grid"><div><h3>Data keluarga</h3><div className="employee-combination-scroll"><table><thead><tr>{['No', 'Nama lengkap', 'Hubungan', 'NIK', 'Jenis kelamin', 'Pendidikan', 'Pekerjaan'].map((v) => <th key={v}>{v}</th>)}</tr></thead><tbody>{data?.family?.length ? data.family.map((p, i) => <tr key={i}><td>{i + 1}</td><td>{p.nama || '—'}</td><td>{p.relationship}</td><td>{p.nik || '—'}</td><td>{p.jk === 'L' ? 'Laki-laki' : p.jk === 'P' ? 'Perempuan' : p.jk || '—'}</td><td>{p.pendidikan || '—'}</td><td>{p.pekerjaan || '—'}</td></tr>) : <tr><td colSpan={7}>Belum ada data keluarga.</td></tr>}</tbody></table></div></div><div><h3>Hubungan kekerabatan di BKK Jateng</h3><div className="employee-combination-scroll"><table><thead><tr>{['Nama kerabat', 'Hubungan', 'Unit kerja', 'Jabatan', 'Status'].map((v) => <th key={v}>{v}</th>)}</tr></thead><tbody><tr><td colSpan={5}>Belum ada sumber data hubungan kekerabatan.</td></tr></tbody></table></div></div></div>}
    </section>;
}

export default function MultiSearch({ employees, filters, options, summary, trainingHoursAvailable, creditAvailable, criteriaStorageKey }) {
    const { errors = {} } = usePage().props;
    const [draft, setDraft] = useState({ ...empty, ...filters });
    const [busy, setBusy] = useState(false);
    const [notice, setNotice] = useState('');
    const [saved, setSaved] = useState(null);
    const [preview, setPreview] = useState(null);
    const [previewPerson, setPreviewPerson] = useState(null);
    const [previewLoading, setPreviewLoading] = useState(false);
    const [previewError, setPreviewError] = useState('');
    const [credit, setCredit] = useState(null);
    const previewRequest = useRef(null);
    const creditRequest = useRef(null);
    useEffect(() => { setDraft({ ...empty, ...filters }); setPreviewPerson(null); previewRequest.current?.abort(); }, [filters]);
    useEffect(() => {
        try { const value = JSON.parse(localStorage.getItem(criteriaStorageKey) || 'null'); if (value && typeof value === 'object') setSaved(value); } catch { /* Storage may be disabled. */ }
        return () => { previewRequest.current?.abort(); creditRequest.current?.abort(); };
    }, [criteriaStorageKey]);
    const field = (key, value) => setDraft((v) => ({ ...v, [key]: value, ...(key === 'unit_category' ? { office_code: '' } : {}) }));
    const run = (values = draft) => router.get('/pegawai', { ...values, view: 'advanced' }, { onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    const save = () => { try { localStorage.setItem(criteriaStorageKey, JSON.stringify(draft)); setSaved({ ...draft }); setNotice('Kriteria disimpan di browser ini untuk akun Anda.'); } catch { setNotice('Penyimpanan browser tidak tersedia.'); } };
    const select = (key, label, choices, extra = {}) => <SelectCombobox id={`multi-${key}`} label={label} value={draft[key] || ''} onChange={(v) => field(key, v)} options={choices} emptyLabel="Semua" {...extra} />;
    function closeFamily() {
        if (previewPerson) document.getElementById(`family-trigger-${encodeURIComponent(previewPerson.id_peg)}`)?.focus();
        previewRequest.current?.abort();
        setPreviewPerson(null);
        setPreview(null);
        setPreviewLoading(false);
    }
    async function showFamily(person) {
        if (previewPerson?.id_peg === person.id_peg) { closeFamily(); return; }
        previewRequest.current?.abort();
        const controller = new AbortController(); previewRequest.current = controller;
        setPreviewPerson(person); setPreview(null); setPreviewError(''); setPreviewLoading(true);
        try { const res = await fetch(`/pegawai/pencarian/${encodeURIComponent(person.id_peg)}/preview`, { headers: { Accept: 'application/json' }, signal: controller.signal }); if (!res.ok) throw new Error(); const data = await res.json(); if (!controller.signal.aborted) setPreview(data); }
        catch (e) { if (e.name !== 'AbortError') setPreviewError('Data keluarga belum dapat dimuat. Silakan coba lagi.'); }
        finally { if (!controller.signal.aborted) setPreviewLoading(false); }
    }
    async function showCredit(person) {
        creditRequest.current?.abort(); const controller = new AbortController(); creditRequest.current = controller;
        setCredit({ person, loading: true });
        try { const res = await fetch(`/pegawai/pencarian/${encodeURIComponent(person.id_peg)}/credit`, { headers: { Accept: 'application/json' }, signal: controller.signal }); if (!res.ok) throw new Error(); const data = await res.json(); if (!controller.signal.aborted) setCredit({ person, data }); }
        catch (e) { if (e.name !== 'AbortError') setCredit({ person, error: true }); }
    }
    const reset = () => run({ ...empty, training_year: filters.training_year, per_page: filters.per_page });
    const closeCredit = () => { creditRequest.current?.abort(); setCredit(null); };
    const cards = [['Pegawai aktif dalam akses', summary.total], ['Hasil pencarian', summary.matched], ['Bersertifikat dalam hasil', summary.certified], ['Tanpa catatan sanksi aktif dalam hasil', summary.clear]];
    return <LegacyPageShell title="Pencarian Kombinasi Pegawai"><Head title="Pencarian Kombinasi Pegawai" /><div className="employee-combination">
        <header className="employee-combination-heading"><div><p className="simpeg-muted">DATA PEGAWAI</p><h1>Pencarian kombinasi pegawai</h1><p className="simpeg-muted">Gabungkan kriteria untuk menemukan pegawai sesuai kebutuhan.</p></div><Link className="simpeg-utility" href="/pegawai">Kembali ke data pegawai</Link></header>
        <form className="employee-combination-filters" onSubmit={(e) => { e.preventDefault(); run(); }}><header><Filter size={17} /><h2>Panel pencarian multi-kriteria</h2></header>
            <div className="employee-combination-filter-grid">
                <SearchField id="multi-name" label="Nama pegawai" value={draft.name} onChange={(e) => field('name', e.target.value)} placeholder="Nama pegawai" />
                {select('unit_category', 'Kategori unit kerja', ['Kantor Pusat', 'Kantor Wilayah', 'Kantor Cabang & Kas', 'Belum terpetakan'])}
                <SearchableCombobox id="multi-position" label="Jabatan / posisi" options={options.positions} value={draft.position} onChange={(v) => field('position', v)} emptyLabel="Semua jabatan" placeholder="Cari jabatan" />
                {select('discipline', 'Status sanksi disiplin', [{ value: 'none', label: 'Tanpa catatan sanksi aktif' }, { value: 'has', label: 'Ada catatan sanksi aktif' }])}
                <SearchField id="multi-identity" label="ID pegawai / NIK" value={draft.identity} onChange={(e) => field('identity', e.target.value)} placeholder="ID pegawai atau NIK" />
                <SearchableCombobox id="multi-office" label="Unit / kantor" options={options.offices.filter((o) => !draft.unit_category || o.category === draft.unit_category)} value={draft.office_code} onChange={(v) => field('office_code', v)} emptyLabel="Semua kantor dalam akses" placeholder="Cari kantor" />
                {select('status', 'Status kepegawaian', options.statuses)}
                {select('certification', 'Sertifikasi kompetensi', [{ value: 'has', label: 'Ada catatan sertifikasi' }, { value: 'ojk_lsp', label: 'Nama sertifikasi memuat OJK / LSP' }, { value: 'none', label: 'Belum ada catatan sertifikasi' }])}
                {select('age', 'Rentang usia', [{ value: 'under30', label: 'Di bawah 30 tahun' }, { value: '30_39', label: '30–39 tahun' }, { value: '40_49', label: '40–49 tahun' }, { value: '50_59', label: '50–59 tahun' }, { value: '60plus', label: '60 tahun ke atas' }])}
                {select('tenure', 'Masa kerja', [1, 3, 5, 10, 20].map((v) => ({ value: String(v), label: `Minimal ${v} tahun` })))}
                {select('education', 'Pendidikan terakhir', options.education)}
                <div className="employee-combination-jp"><label htmlFor="multi-jp">Jam pelatihan (JP {draft.training_year})</label><input id="multi-jp" disabled value="Sumber JP belum tersedia" readOnly /><small>Data JP belum tercatat di database.</small></div>
            </div>
            {Object.keys(errors).length > 0 && <p role="alert" className="employee-combination-note">{Object.values(errors).join(' ')}</p>}
            <footer><p><strong>AND</strong> Semua kriteria harus terpenuhi.</p><div><button className="simpeg-utility" type="button" onClick={reset} disabled={busy}><RotateCcw size={15} />Reset</button><button className="simpeg-primary" type="submit" disabled={busy}><Search size={15} />{busy ? 'Mencari…' : 'Cari pegawai'}</button><a className="simpeg-utility" href={`/pegawai/pencarian/export?${paramsFor(filters)}`}><Download size={15} />Export XLSX</a><button className="simpeg-utility" type="button" onClick={save}><Save size={15} />Simpan kriteria</button>{saved && <button className="simpeg-utility" type="button" onClick={() => { setDraft({ ...empty, ...saved }); setNotice('Kriteria tersimpan dimuat. Klik Cari pegawai untuk menerapkan.'); }}>Muat kriteria</button>}</div></footer>
        </form>
        {notice && <p className="employee-combination-note" role="status">{notice}</p>}
        <div className="employee-combination-summary">{cards.map(([label, value]) => <div key={label}><p>{label}</p><strong>{count(value)} <span>pegawai</span></strong></div>)}</div>
        <section className="employee-combination-results"><header><div><h2>Hasil pencarian kombinasi</h2><p>{count(employees.total)} pegawai ditemukan · sesuai cakupan akses akun.</p></div><SelectCombobox id="multi-per-page" label="Tampilkan" value={String(filters.per_page)} options={[10, 20, 30, 50].map(String)} onChange={(v) => run({ ...filters, per_page: v })} /></header>
            <div className="employee-combination-scroll"><table><colgroup>{[3, 6, 12, 8, 11, 10, 6, 5, 5, 10, 8, 7, 9].map((width, i) => <col key={i} style={{ width: `${width}%` }} />)}</colgroup><thead><tr>{['No', 'ID pegawai', 'Nama lengkap', 'Kategori unit', 'Unit / kantor kerja', 'Jabatan', 'Status kerja', 'Pendidikan', `Total JP ${filters.training_year}`, 'Sertifikasi', 'Sanksi aktif', 'Fasilitas kredit', 'Aksi'].map((v) => <th key={v} scope="col">{v}</th>)}</tr></thead><tbody>{employees.data.length ? employees.data.map((p, i) => <Fragment key={p.id_peg}><tr className={previewPerson?.id_peg === p.id_peg ? 'employee-combination-selected-row' : undefined}><td>{employees.from + i}</td><td className="employee-combination-id">{p.id_peg}</td><td><strong>{p.nama}</strong></td><td>{p.unit_category}</td><td>{p.nama_kantor || '—'}{p.division && <small>{p.division}</small>}</td><td>{p.position}</td><td>{p.status_kepeg || '—'}</td><td>{p.education || '—'}</td><td>{trainingHoursAvailable ? p.training_hours ?? '—' : '—'}</td><td>{p.certifications.length ? <span title={p.certifications.join(' · ')}>{p.certifications[0]}{p.certifications.length > 1 && <small>+{p.certifications.length - 1} lainnya</small>}</span> : 'Belum tercatat'}</td><td><span className={`employee-combination-badge${Number(p.discipline_count) ? ' is-warning' : ''}`}>{Number(p.discipline_count) ? `${p.discipline_count} catatan` : 'Tanpa catatan aktif'}</span></td><td>{creditAvailable ? <button type="button" className="simpeg-utility" onClick={() => showCredit(p)}>Lihat kredit</button> : '—'}</td><td><div className="employee-combination-actions"><Link className="simpeg-utility" href={`/pegawai/${encodeURIComponent(p.id_peg)}`}>Profil 360°</Link><button className="simpeg-utility employee-combination-expand" type="button" aria-expanded={previewPerson?.id_peg === p.id_peg} id={`family-trigger-${encodeURIComponent(p.id_peg)}`} aria-controls={`family-preview-${encodeURIComponent(p.id_peg)}`} onClick={() => showFamily(p)}><ChevronDown size={14} aria-hidden="true" />KK & kerabat</button></div></td></tr>{previewPerson?.id_peg === p.id_peg && <tr className="employee-combination-expanded-row"><td colSpan={13}><FamilyPreview id={`family-preview-${encodeURIComponent(p.id_peg)}`} person={p} data={preview} loading={previewLoading} error={previewError} close={closeFamily} /></td></tr>}</Fragment>) : <tr><td colSpan={13} className="employee-combination-empty">Tidak ada pegawai yang memenuhi kombinasi kriteria ini.</td></tr>}</tbody></table></div>
            <footer><span>Menampilkan {employees.from || 0}–{employees.to || 0} dari {count(employees.total)} pegawai</span><PageJumpControls paginator={employees} label="pegawai" /></footer>
        </section>
        <p className="employee-combination-note">Sertifikasi mengikuti catatan database, bukan verifikasi eksternal. Sanksi aktif dihitung dari tanggal SK dan pemulihan. Data kredit dimuat hanya saat diminta.</p>
        {credit && <PayrollMailModal title={`Fasilitas kredit · ${credit.person.nama}`} close={closeCredit}><div className="employee-combination-credit">{credit.loading ? <p role="status">Memuat fasilitas kredit…</p> : credit.error || credit.data?.status !== 'ready' ? <p>Data kredit belum dapat dimuat. Silakan coba kembali.</p> : <>{credit.data.snapshot_date && <p>Data per {date(credit.data.snapshot_date)}</p>}{credit.data.facilities.length ? credit.data.facilities.map((f, i) => <article key={i}><h3>{f.product || 'Fasilitas kredit'}</h3><dl>{[['Plafon', rupiah(f.plafond)], ['Baki debet', rupiah(f.outstanding)], ['Tenor', f.tenor_months == null ? '—' : `${f.tenor_months} bulan`], ['Realisasi', date(f.realised_at)], ['Kolektibilitas', f.collectibility || '—']].map(([label, v]) => <div key={label}><dt>{label}</dt><dd>{v}</dd></div>)}</dl></article>) : <p>Tidak ada fasilitas kredit pada data yang diterima.</p>}</>}</div></PayrollMailModal>}
    </div></LegacyPageShell>;
}
