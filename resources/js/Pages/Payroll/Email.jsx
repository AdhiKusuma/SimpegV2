import { Head, router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { ArrowUpRight, CheckCheck, ChevronDown, Clock3, FileText, History, Mail, PencilLine, RefreshCw, Search, Send, ShieldCheck, Trash2, Users, X } from 'lucide-react';
import LegacyPageShell from '../../Components/LegacyPageShell';
import PayrollPublicationTabs from '../../Components/PayrollPublicationTabs';
import PayrollEmailEditor from '../../Components/PayrollEmailEditor';
import SelectCombobox from '../../Components/SelectCombobox';

const base = '/payroll/publications/email';
const labels = { queued: 'Dalam antrean', paused: 'Dijeda', cancelled: 'Dibatalkan', completed: 'Selesai diproses', pending: 'Menunggu', processing: 'Diproses', accepted: 'Diterima SMTP', failed: 'Gagal', skipped: 'Dilewati', uncertain: 'Perlu diperiksa', bounced: 'Gagal diantar', delayed: 'Pengantaran tertunda' };
const month = (n) => new Intl.DateTimeFormat('id-ID', { month: 'long' }).format(new Date(2026, Number(n) - 1, 1));

async function jsonRequest(url, payload = null) {
    const response = await fetch(url, {
        method: payload === null ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
        ...(payload === null ? {} : { body: JSON.stringify(payload) }),
    });
    if (!response.ok) {
        const error = await response.json().catch(() => ({}));
        throw new Error(Object.values(error.errors || {}).flat().join(' ') || error.message || 'Permintaan gagal. Muat ulang halaman lalu coba lagi.');
    }
    return response.json();
}
function Modal({ title, children, close, size = 'form' }) {
    const ref = useRef(null);
    useEffect(() => {
        const previousFocus = document.activeElement;
        ref.current?.showModal();
        const previous = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        return () => { document.body.style.overflow = previous; previousFocus?.focus?.(); };
    }, []);
    return createPortal(<dialog className={`payroll-mail-modal payroll-mail-modal--${size}`} ref={ref} onCancel={(event) => { event.preventDefault(); close(); }} aria-label={title}>
        <header><h2>{title}</h2><button type="button" onClick={close} aria-label="Tutup"><X size={22} /></button></header>{children}
    </dialog>, document.body);
}
function Recipients({ rows }) {
    return <div className="payroll-mail-scroll"><table><thead><tr><th>Pegawai</th><th>Kantor</th><th>Email</th><th>Status</th></tr></thead><tbody>
        {rows.map((row, index) => <tr key={row.id || row.entry_id || index}><td><strong>{row.employee_name}</strong><small>{row.employee_id}</small></td><td>{row.office_name || '—'}</td><td>{row.email || '—'}</td><td><span className={`payroll-mail-status is-${row.status}`}>{labels[row.status] || row.status}</span>{row.note && <small>{row.note}</small>}</td></tr>)}
        {!rows.length && <tr><td colSpan={4}>Belum ada slip yang sudah dipublikasikan pada pilihan ini. Periksa periode, cakupan penerima, atau menu Publikasi di SIMPEG.</td></tr>}
    </tbody></table></div>;
}

function HistoryCleanup({ batch, close }) {
    const [days, setDays] = useState('90');
    const [uncertainConfirmed, setUncertainConfirmed] = useState(false);
    const special = Boolean(batch?.special);
    const [preview, setPreview] = useState(null);
    const [confirmed, setConfirmed] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const selection = { days: batch?.id ? 0 : Number(days), batch_id: batch?.id || null, include_uncertain: special };
    const check = async () => {
        setBusy(true); setError(''); setConfirmed(false); setUncertainConfirmed(false);
        try { setPreview(await jsonRequest(`${base}/history/preview`, selection)); }
        catch (failure) { setError(failure.message); }
        finally { setBusy(false); }
    };
    const submit = (event) => {
        event.preventDefault();
        if (!confirmed || !preview?.batch_count || (special && !uncertainConfirmed)) return;
        setBusy(true); setError('');
        router.post(`${base}/history/clear`, { ...selection, confirmed: true, uncertain_confirmed: uncertainConfirmed, preview_token: preview.token }, {
            preserveScroll: true, onSuccess: close,
            onError: (errors) => { setError(Object.values(errors).flat().join(' ')); setPreview(null); setConfirmed(false); },
            onFinish: () => setBusy(false),
        });
    };
    return <Modal title={batch?.id ? `${special ? 'Hapus khusus' : 'Hapus riwayat'} batch #${batch.id}` : 'Bersihkan riwayat email'} close={close}>
        <form className="payroll-mail payroll-mail-panel payroll-mail-cleanup" onSubmit={submit}>
            <p>Hanya detail riwayat email yang dihapus. Slip, data payroll, dan catatan pencegah kirim ganda tetap disimpan.</p>
            {!batch?.id && <SelectCombobox id="email-history-age" label="Riwayat lebih lama dari" value={days} onChange={(value) => { setDays(value); setPreview(null); setConfirmed(false); }} options={[30, 90, 180, 365].map((value) => ({ value: String(value), label: `${value} hari` }))} required />}
            <p className="payroll-mail-help">{special ? 'Hasil SMTP belum pasti. Menghapus riwayat tidak membatalkan email yang mungkin sudah terkirim. Penanda pegawai/periode tetap disimpan untuk mencegah kirim ulang.' : 'Antrean aktif, pengantaran tertunda, kegagalan yang bisa dicoba ulang, hasil belum pasti, dan percobaan dalam 5 menit terakhir dilindungi.'}</p>
            {error && <div role="alert" className="payroll-mail-alert">{error}</div>}
            <button type="button" className="simpeg-utility" disabled={busy} onClick={check}>{busy ? 'Memeriksa...' : 'Periksa riwayat'}</button>
            {preview && <div className="payroll-mail-cleanup-preview" role="status"><strong>{preview.batch_count} batch · {preview.recipient_count} rincian penerima</strong><p>{preview.batch_count ? `${preview.accepted_count} catatan pengiriman yang diterima SMTP akan tetap dilindungi dari kirim ganda.` : 'Tidak ada riwayat yang memenuhi syarat pembersihan.'}</p>{preview.uncertain_count > 0 && <p>{preview.uncertain_count} hasil belum pasti akan tetap dilindungi dari kirim ganda.</p>}{preview.remaining_batches > 0 && <p>{preview.remaining_batches} batch lainnya dapat dibersihkan pada eksekusi berikutnya.</p>}</div>}
            {preview?.batch_count > 0 && <label className="payroll-mail-check"><input type="checkbox" checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)} />Saya memahami detail riwayat yang dihapus tidak dapat dikembalikan.</label>}
            {special && preview?.batch_count > 0 && <label className="payroll-mail-check"><input type="checkbox" checked={uncertainConfirmed} onChange={(event) => setUncertainConfirmed(event.target.checked)} />Saya memahami status pengiriman belum pasti dan penghapusan tidak mengirim ulang email.</label>}
            <div className="payroll-mail-modal-actions"><button type="button" className="simpeg-utility" onClick={close}>Batal</button><button type="submit" className="payroll-mail-danger" disabled={busy || !confirmed || !preview?.batch_count || (special && !uncertainConfirmed)}><Trash2 size={15} />{special ? 'Hapus khusus' : batch?.id ? 'Hapus riwayat' : 'Bersihkan riwayat'}</button></div>
        </form>
    </Modal>;
}

function RecipientPicker({ kind, options, selected, onApply, close }) {
    const [draft, setDraft] = useState(() => new Set(selected));
    const [query, setQuery] = useState('');
    const [selectedOnly, setSelectedOnly] = useState(false);
    const [page, setPage] = useState(1);
    const noun = kind === 'offices' ? 'kantor' : kind === 'positions' ? 'jabatan' : 'pegawai';
    const filtered = options.filter((item) => (!selectedOnly || draft.has(item.id)) && `${item.name} ${item.id}`.toLowerCase().includes(query.trim().toLowerCase()));
    const pages = Math.max(1, Math.ceil(filtered.length / 30));
    const currentPage = Math.min(page, pages);
    const shown = filtered.slice((currentPage - 1) * 30, currentPage * 30);
    const toggle = (id) => setDraft((current) => { const next = new Set(current); if (next.has(id)) next.delete(id); else next.add(id); return next; });
    return <Modal size="picker" title={`Pilih ${noun} penerima`} close={close}>
        <div className="payroll-mail payroll-mail-picker">
            <div className="payroll-mail-picker-search"><Search size={17} aria-hidden="true" /><input aria-label={`Cari ${noun}`} autoFocus value={query} onChange={(event) => { setQuery(event.target.value); setPage(1); }} placeholder={kind === 'offices' ? 'Cari nama atau kode kantor...' : kind === 'positions' ? 'Cari nama jabatan aktif...' : 'Cari nama atau ID pegawai...'} /></div>
            <div className="payroll-mail-picker-toolbar"><span>{draft.size} dipilih <span aria-hidden="true">·</span> {filtered.length} hasil</span><label className="payroll-mail-check"><input type="checkbox" checked={selectedOnly} onChange={(event) => { setSelectedOnly(event.target.checked); setPage(1); }} />Hanya yang dipilih</label></div>
            <div className="payroll-mail-picker-list" role="group" aria-label={`Daftar ${noun}`}>
                {shown.map((item) => <label className={`payroll-mail-picker-option${draft.has(item.id) ? ' is-selected' : ''}`} key={item.id}><input type="checkbox" checked={draft.has(item.id)} onChange={() => toggle(item.id)} /><span><strong>{item.name}</strong><small>{kind === 'positions' ? `${item.total} pegawai dalam cakupan akses` : `${kind === 'offices' ? 'Kode' : 'ID'}: ${item.id}`}</small></span>{draft.has(item.id) && <CheckCheck size={16} aria-hidden="true" />}</label>)}
                {!shown.length && <div className="payroll-mail-picker-empty"><Users size={23} aria-hidden="true" /><p>{selectedOnly && !query ? `Belum ada ${noun} dipilih.` : `${kind === 'offices' ? 'Kantor' : kind === 'positions' ? 'Jabatan' : 'Pegawai'} tidak ditemukan.`}</p></div>}
            </div>
            {filtered.length > 30 && <div className="payroll-mail-picker-pagination"><button type="button" disabled={currentPage === 1} onClick={() => setPage(currentPage - 1)}>Sebelumnya</button><span>{currentPage} / {pages}</span><button type="button" disabled={currentPage === pages} onClick={() => setPage(currentPage + 1)}>Berikutnya</button></div>}
            <footer className="payroll-mail-picker-footer"><button type="button" className="payroll-mail-picker-clear" disabled={!draft.size} onClick={() => setDraft(new Set())}>Kosongkan</button><div><button type="button" className="simpeg-utility" onClick={close}>Batal</button><button type="button" className="simpeg-primary" onClick={() => onApply(options.filter((item) => draft.has(item.id)).map((item) => item.id))}>Gunakan pilihan ({draft.size})</button></div></footer>
        </div>
    </Modal>;
}

export default function PayrollEmail({ template: saved, defaultTemplate, tokens, periods, offices, employees, positions = [], batches, smtpReady, canManageTemplate, canClearHistory = false, historyRetentionDays = 90, bounceMonitor = {} }) {
    const { errors, flash } = usePage().props;
    const [template, setTemplate] = useState(saved);
    const [period, setPeriod] = useState(periods.length ? `${periods[0].tahun}-${periods[0].bulan}` : '');
    const [target, setTarget] = useState('all');
    const [officeIds, setOfficeIds] = useState([]);
    const [employeeIds, setEmployeeIds] = useState([]);
    const [positionIds, setPositionIds] = useState([]);
    const [pickerOpen, setPickerOpen] = useState(false);
    const [resend, setResend] = useState(false);
    const [reason, setReason] = useState('');
    const [preview, setPreview] = useState(null);
    const [page, setPage] = useState(1);
    const [busy, setBusy] = useState(false);
    const [localError, setLocalError] = useState('');
    const [confirmed, setConfirmed] = useState(false);
    const [htmlOpen, setHtmlOpen] = useState(false);
    const [editorOpen, setEditorOpen] = useState(false);
    const [testOpen, setTestOpen] = useState(false);
    const [testEmail, setTestEmail] = useState('');
    const [detail, setDetail] = useState(null);
    const [cleanupTarget, setCleanupTarget] = useState(null);
    const [requesting, setRequesting] = useState(false);
    const [year, selectedMonth] = period.split('-').map(Number);
    const payload = { tahun: year, bulan: selectedMonth, target, offices: officeIds, employees: employeeIds, positions: positionIds, resend, resend_reason: reason, template };
    useEffect(() => { setPreview(null); setConfirmed(false); setPage(1); }, [template, period, target, officeIds, employeeIds, positionIds, resend, reason]);
    useEffect(() => {
        const queued = batches.some((batch) => batch.status === 'queued');
        const monitoring = bounceMonitor.enabled && batches.some((batch) => batch.counts.accepted || batch.counts.delayed || batch.counts.uncertain);
        if (!queued && !monitoring) return undefined;
        const timer = window.setInterval(() => { if (!document.hidden && !requesting) router.reload({ only: ['batches', 'bounceMonitor'], preserveScroll: true }); }, queued ? 20000 : 60000);
        return () => window.clearInterval(timer);
    }, [batches, requesting, bounceMonitor.enabled]);
    const action = (url, data, method = 'post') => {
        setRequesting(true);
        router[method](url, data, { preserveScroll: true, onFinish: () => setRequesting(false), onSuccess: () => { setPreview(null); setConfirmed(false); } });
    };
    const loadPreview = async () => {
        setBusy(true); setLocalError('');
        try { setPreview(await jsonRequest(`${base}/preview`, payload)); setPage(1); }
        catch (error) { setLocalError(error.message); }
        finally { setBusy(false); }
    };
    const loadDetail = async (id, number = 1) => {
        setLocalError('');
        try { setDetail(await jsonRequest(`${base}/${id}?page=${number}`)); }
        catch (error) { setLocalError(error.message); }
    };
    const choices = target === 'offices' ? offices.map((office) => ({ id: String(office.code), name: office.name })) : target === 'positions' ? positions : employees.map((employee) => ({ id: String(employee.id), name: employee.name || employee.id }));
    const picked = target === 'offices' ? officeIds : target === 'positions' ? positionIds : employeeIds;
    const updatePicked = target === 'offices' ? setOfficeIds : target === 'positions' ? setPositionIds : setEmployeeIds;
    const selectedChoices = choices.filter((item) => picked.includes(item.id));
    const pickerNoun = target === 'offices' ? 'kantor' : target === 'positions' ? 'jabatan' : 'pegawai';

    return <LegacyPageShell title="Pengiriman Email Slip Gaji"><Head title="Pengiriman Email Slip Gaji" />
        <PayrollPublicationTabs email />
        <div className="payroll-mail">
            <header className="payroll-mail-heading payroll-mail-page-header"><div className="payroll-mail-title"><span className="payroll-mail-title-icon"><Mail size={23} strokeWidth={1.7} /></span><div><h1>Pengiriman slip gaji</h1><p className="simpeg-muted">Slip pribadi, terkirim langsung ke email pegawai.</p></div></div><span className="payroll-mail-rate"><Clock3 size={14} />Maks. 50 email / 5 menit</span></header>
            {(localError || Object.keys(errors || {}).length > 0) && <div role="alert" className="payroll-mail-alert">{localError || Object.values(errors).join(' ')}</div>}
            {flash?.success && <p role="status" className="payroll-mail-notice">{flash.success}</p>}
            <section className="simpeg-card payroll-mail-workspace" aria-label="Siapkan pengiriman slip gaji">
                <div className="payroll-mail-workspace-header"><div><span className="payroll-mail-workspace-dot" aria-hidden="true" /><h2>Pengiriman baru</h2></div><span className={`payroll-mail-connection${smtpReady ? ' is-ready' : ''}`}><span aria-hidden="true" />{smtpReady ? 'Email siap digunakan' : 'SMTP belum dikonfigurasi'}</span></div>
            <div className="payroll-mail-grid">
                <section className="payroll-mail-panel payroll-mail-recipient-panel"><h2><span className="payroll-mail-step">1</span>Penerima & periode</h2><div className="payroll-mail-fields">
                    <SelectCombobox id="payroll-email-period" label="Periode payroll" value={period} onChange={setPeriod} options={periods.map((p) => ({ value: `${p.tahun}-${p.bulan}`, label: `${month(p.bulan)} ${p.tahun}` }))} placeholder="Pilih periode" required />
                    <SelectCombobox id="payroll-email-target" label="Tujuan pengiriman" value={target} onChange={(value) => { setTarget(value); if (value !== 'all') setPickerOpen(true); }} options={[{ value: 'all', label: 'Semua pegawai' }, { value: 'offices', label: 'Pilih kantor' }, { value: 'employees', label: 'Pilih pegawai' }, { value: 'positions', label: 'Pilih jabatan' }]} required /></div>
                    {target !== 'all' && <div className="payroll-mail-selection">
                        <div className="payroll-mail-selection-header"><span><Users size={16} aria-hidden="true" /><strong>{picked.length ? `${picked.length} ${pickerNoun} dipilih` : `Pilih ${pickerNoun} penerima`}</strong></span><button type="button" className="simpeg-utility" onClick={() => setPickerOpen(true)}>{picked.length ? 'Ubah pilihan' : `Pilih ${pickerNoun}`}<ArrowUpRight size={13} /></button></div>
                        {selectedChoices.length ? <div className="payroll-mail-selection-names">{selectedChoices.slice(0, 2).map((item) => <span key={item.id} title={`${item.name} · ${item.id}`}>{item.name}</span>)}{selectedChoices.length > 2 && <button type="button" onClick={() => setPickerOpen(true)}>+{selectedChoices.length - 2} lainnya</button>}</div> : <p>Belum ada pilihan. Cari dan centang {pickerNoun} melalui tombol di atas.</p>}
                    </div>}
                    <p className="payroll-mail-help"><ShieldCheck size={14} />{target === 'positions' ? 'Mengikuti jabatan aktif terbaru, cakupan akses, dan slip periode terpilih.' : 'Mengikuti cakupan akses dan email pada master pegawai.'}</p>
                    <details className="payroll-mail-advanced"><summary>Pengiriman ulang<ChevronDown size={13} /></summary><div><label className="payroll-mail-check"><input type="checkbox" checked={resend} onChange={(e) => setResend(e.target.checked)} />Izinkan kirim ulang periode yang sama</label>
                    {resend && <label>Alasan kirim ulang<input value={reason} maxLength={300} onChange={(e) => setReason(e.target.value)} placeholder="Contoh: koreksi slip setelah konfirmasi pegawai" /><small>Periksa status SMTP terlebih dahulu agar pegawai tidak menerima email ganda.</small></label>}</div></details>
                </section>
                <section className="payroll-mail-panel payroll-mail-template-panel">
                    <div className="payroll-mail-heading"><h2><span className="payroll-mail-step">2</span>Template email</h2><span className="payroll-mail-subtle-badge"><FileText size={13} />PDF slip gaji</span></div>
                    <div className="payroll-mail-template-summary"><span className="payroll-mail-eyebrow">PESAN UNTUK PEGAWAI</span><h3>{template.subject}</h3><p>{template.body.replace(/<br\s*\/?>(?=.)|<\/p>/gi, ' ').replace(/<[^>]*>/g, '').replace(/&nbsp;/g, ' ')}</p><div className="payroll-mail-template-bottom"><span><FileText size={14} />PDF otomatis · Tombol SIMPEG {template.button_enabled ? 'aktif' : 'nonaktif'}</span><button type="button" className="simpeg-utility" onClick={() => setEditorOpen(true)}><PencilLine size={15} />Edit template<ArrowUpRight size={14} /></button></div></div>
                    <div className="payroll-mail-actions payroll-mail-template-actions">{canManageTemplate && <button disabled={requesting} type="button" className="simpeg-utility" onClick={() => action(`${base}/template`, { template }, 'put')}>Simpan sebagai default</button>}<button type="button" className="simpeg-utility" onClick={() => setTestOpen(true)}><Send size={14} />Email uji</button></div>
                </section>
            </div>
            <section className="payroll-mail-panel payroll-mail-review"><div className="payroll-mail-heading"><div><h2><CheckCheck size={17} />Siap diperiksa</h2><p className="simpeg-muted text-sm">{smtpReady ? 'Periksa penerima dan pesan sebelum mengirim.' : 'Anda dapat menyiapkan pesan dan memeriksa penerima sebelum SMTP diaktifkan.'}</p></div><button type="button" className="simpeg-primary" disabled={busy || !period || requesting} onClick={loadPreview}><CheckCheck size={16} />{busy ? 'Memeriksa...' : 'Periksa penerima'}</button></div>
                {preview && <><div className="payroll-mail-heading"><p><strong>{preview.ready}</strong> siap · <strong>{preview.recipients.length - preview.ready}</strong> dilewati · estimasi minimal {Math.ceil(preview.ready / 10)} menit</p><button type="button" className="simpeg-utility" onClick={() => setHtmlOpen(true)}>Pratinjau email</button></div><Recipients rows={preview.recipients.slice((page - 1) * 50, page * 50)} /><div className="payroll-mail-actions"><button type="button" disabled={page <= 1} onClick={() => setPage(page - 1)}>Sebelumnya</button><span>Halaman {page} / {Math.max(1, Math.ceil(preview.recipients.length / 50))}</span><button type="button" disabled={page * 50 >= preview.recipients.length} onClick={() => setPage(page + 1)}>Berikutnya</button></div>
                <div className="payroll-mail-send-row"><label className="payroll-mail-check"><input type="checkbox" checked={confirmed} onChange={(e) => setConfirmed(e.target.checked)} />Saya sudah memeriksa penerima, periode, dan isi email.</label><button type="button" className="simpeg-primary" disabled={!smtpReady || !confirmed || !preview.ready || requesting} onClick={() => action(base, { ...payload, confirmed: true, preview_token: preview.token })}>Masukkan {preview.ready} email ke antrean</button></div></>}
            </section>
            </section>
            <section className="simpeg-card payroll-mail-panel payroll-mail-history"><div className="payroll-mail-heading"><h2><History size={18} />Riwayat pengiriman<span className="payroll-mail-history-count">{batches.length}</span></h2><div className="payroll-mail-actions">{canClearHistory && <button type="button" className="simpeg-utility" onClick={() => setCleanupTarget({})}><Trash2 size={14} />Bersihkan riwayat</button>}<button type="button" className="simpeg-utility" onClick={() => router.reload({ only: ['batches', 'bounceMonitor'] })}><RefreshCw size={16} />Perbarui</button></div></div><p className="payroll-mail-history-note">Riwayat terminal lebih dari {historyRetentionDays} hari dibersihkan otomatis. Status “Diterima SMTP” belum menjamin masuk inbox.</p><p className="payroll-mail-history-note" role="status">{!bounceMonitor.enabled ? 'Pemantauan laporan gagal antar belum diaktifkan.' : bounceMonitor.state?.error_code ? 'Pemantauan gagal antar bermasalah. Periksa koneksi IMAP pada server.' : bounceMonitor.state?.succeeded_at ? `Laporan gagal antar terakhir diperiksa: ${bounceMonitor.state.succeeded_at} (waktu server). Buka Rincian untuk melihat penyebab.` : 'Pemantauan gagal antar menunggu sinkronisasi pertama.'}</p>
            {batches.length > 0 ? <div className="payroll-mail-scroll"><table><thead><tr><th>Batch / Periode</th><th>Status</th><th>Progres</th><th>Tindakan</th></tr></thead><tbody>{batches.map((batch) => <tr key={batch.id}><td><strong>#{batch.id}{batch.is_test ? ' · Email uji' : ''}</strong><small>{month(batch.bulan)} {batch.tahun} · {batch.created_at}</small></td><td>{labels[batch.status]}</td><td><div className="payroll-mail-counts">{Object.entries(batch.counts).map(([status, total]) => <span key={status} className={`payroll-mail-status is-${status}`}>{labels[status]}: {total}</span>)}</div></td><td><div className="payroll-mail-actions"><button type="button" onClick={() => loadDetail(batch.id)}>Rincian</button>{canClearHistory && batch.can_clear_history && <button type="button" className="payroll-mail-delete-history" onClick={() => setCleanupTarget(batch)} title="Hapus detail riwayat batch ini" aria-label={`Hapus riwayat batch #${batch.id}`}><Trash2 size={15} /></button>}{canClearHistory && batch.can_clear_uncertain && <button type="button" className="payroll-mail-delete-history" onClick={() => setCleanupTarget({ ...batch, special: true })}><Trash2 size={15} />Hapus khusus</button>}{batch.status === 'queued' && <button type="button" disabled={requesting} onClick={() => action(`${base}/${batch.id}/action`, { action: 'pause' })}>Jeda</button>}{batch.status === 'paused' && <button type="button" disabled={requesting} onClick={() => action(`${base}/${batch.id}/action`, { action: 'resume' })}>Lanjutkan</button>}{['queued', 'paused'].includes(batch.status) && <button type="button" disabled={requesting} onClick={() => { if (window.confirm('Batalkan email yang belum dikirim pada batch ini?')) action(`${base}/${batch.id}/action`, { action: 'cancel' }); }}>Batalkan</button>}{batch.counts.failed > 0 && batch.status !== 'cancelled' && <button type="button" disabled={requesting} onClick={() => action(`${base}/${batch.id}/action`, { action: 'retry' })}>Ulangi yang gagal</button>}</div></td></tr>)}</tbody></table></div> : <div className="payroll-mail-empty"><span><Send size={20} strokeWidth={1.5} /></span><div><h3>Belum ada pengiriman</h3><p>Batch dan progres email akan muncul di sini setelah Anda mengirim.</p></div></div>}</section>
        </div>
        {cleanupTarget && <HistoryCleanup batch={cleanupTarget} close={() => setCleanupTarget(null)} />}
        {pickerOpen && target !== 'all' && <RecipientPicker kind={target} options={choices} selected={picked} close={() => setPickerOpen(false)} onApply={(ids) => { updatePicked(ids); setPickerOpen(false); }} />}
        {editorOpen && <PayrollEmailEditor template={template} tokens={tokens} defaultTemplate={defaultTemplate} onApply={(value) => { setTemplate(value); setEditorOpen(false); }} onClose={() => setEditorOpen(false)} />}
        {htmlOpen && preview && <Modal size="preview" title={preview.subject} close={() => setHtmlOpen(false)}><iframe className="payroll-mail-preview" title="Pratinjau template email" sandbox="" srcDoc={preview.html} /></Modal>}
        {testOpen && <Modal title="Kirim email uji template" close={() => setTestOpen(false)}><form className="payroll-mail payroll-mail-panel" onSubmit={(e) => { e.preventDefault(); action(`${base}/test`, { email: testEmail, template, confirmed: true }); setTestOpen(false); }}><p>Mengirim data contoh tanpa PDF atau data gaji pegawai. Email uji juga mengikuti batas antrean global.</p><label>Email tujuan uji<input type="email" required value={testEmail} onChange={(e) => setTestEmail(e.target.value)} /></label><div className="payroll-mail-modal-actions"><button className="simpeg-utility" type="button" onClick={() => setTestOpen(false)}>Batal</button><button className="simpeg-primary" disabled={!smtpReady || requesting} type="submit"><Send size={15} />Kirim email uji</button></div></form></Modal>}
        {detail && <Modal size="table" title={`Rincian batch #${detail.batch.id}`} close={() => setDetail(null)}><div className="payroll-mail payroll-mail-panel">{detail.batch.resend_reason && <p>Alasan kirim ulang: {detail.batch.resend_reason}</p>}<Recipients rows={detail.recipients.data} /><div className="payroll-mail-actions"><button type="button" disabled={detail.recipients.current_page <= 1} onClick={() => loadDetail(detail.batch.id, detail.recipients.current_page - 1)}>Sebelumnya</button><span>{detail.recipients.current_page} / {detail.recipients.last_page}</span><button type="button" disabled={detail.recipients.current_page >= detail.recipients.last_page} onClick={() => loadDetail(detail.batch.id, detail.recipients.current_page + 1)}>Berikutnya</button></div></div></Modal>}
    </LegacyPageShell>;
}
