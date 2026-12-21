import { Head, Link, useForm } from '@inertiajs/react';
import { AlertCircle, AlertTriangle, ArrowLeft, CalendarClock, Database, Download, FileSpreadsheet, LockKeyhole, Pencil, Save, UploadCloud, X } from 'lucide-react';
import { useEffect, useState } from 'react';
import LegacyPageShell from '../../Components/LegacyPageShell';
import SelectCombobox from '../../Components/SelectCombobox';

const months = ['Januari', 'Februari', 'Maret', 'April', 'Mei', 'Juni', 'Juli', 'Agustus', 'September', 'Oktober', 'November', 'Desember'];

function Step({ number, label, active }) {
    return <span className={`simpeg-import-step ${active ? 'simpeg-import-step--active' : ''}`}><span className="simpeg-import-step-number">{number}</span>{label}</span>;
}

export default function Import({ preview, filters, willRequireApproval = false, flash = {} }) {
    const upload = useForm({ tahun: filters.tahun, bulan: filters.bulan, file_xlsx: null });
    const confirm = useForm({ preview_token: preview?.token || '' });
    const [corrections, setCorrections] = useState({});
    const [repairTarget, setRepairTarget] = useState(null);
    const [repairValue, setRepairValue] = useState('');

    useEffect(() => confirm.setData('preview_token', preview?.token || ''), [preview?.token]);

    function submitPreview(event, nextCorrections = corrections) {
        event?.preventDefault();
        upload.transform((data) => ({ ...data, corrections: JSON.stringify(nextCorrections) }));
        upload.post('/payroll/import/preview', { forceFormData: true, preserveState: true, preserveScroll: true });
    }

    function openRepair(warning, fix) {
        setRepairTarget({ row: warning.row, fix });
        setRepairValue(fix.suggested_value || fix.current_value || '');
    }

    function repairAll() {
        if (repairableFixes.length === 0) return;

        const nextCorrections = { ...corrections };
        repairableFixes.forEach(({ row, fix }) => {
            if (!row || !fix?.field || !fix?.suggested_value) return;
            const rowKey = String(row);
            nextCorrections[rowKey] = {
                ...(nextCorrections[rowKey] || {}),
                [fix.field]: fix.suggested_value,
            };
        });

        setCorrections(nextCorrections);
        submitPreview(null, nextCorrections);
    }

    function saveRepair(event) {
        event.preventDefault();
        if (!repairTarget || !repairValue.trim()) return;

        const rowKey = String(repairTarget.row);
        const nextCorrections = {
            ...corrections,
            [rowKey]: {
                ...(corrections[rowKey] || {}),
                [repairTarget.fix.field]: repairValue.trim(),
            },
        };

        setCorrections(nextCorrections);
        setRepairTarget(null);
        submitPreview(null, nextCorrections);
    }

    function handleFileChange(event) {
        setCorrections({});
        upload.setData('file_xlsx', event.target.files?.[0] || null);
    }

    function submitImport(event) {
        event.preventDefault();
        const file = upload.data.file_xlsx;
        if (!file || (typeof File !== 'undefined' && !(file instanceof File))) {
            confirm.setError('file_xlsx', 'Pilih kembali file XLSX yang sama sebelum menyimpan data payroll.');
            return;
        }

        confirm.transform((data) => ({ ...data, file_xlsx: file }));
        confirm.post('/payroll/import', { forceFormData: true, preserveScroll: true });
    }

    const hasErrors = Boolean(preview?.error_count);
    const hasWarnings = Boolean(preview?.warning_count);
    const hasDuplicate = Boolean(preview?.duplicate_current || preview?.duplicate_pending);
    const repairableErrorFixes = preview?.error_fixes?.length > 0
        ? preview.error_fixes
        : (preview?.errors || []).flatMap((error) => (error.fixes || []).map((fix) => ({ row: error.row, fix })));
    const repairableWarningFixes = preview?.warning_fixes?.length > 0
        ? preview.warning_fixes
        : (preview?.warnings || []).flatMap((warning) => (warning.fixes || []).map((fix) => ({ row: warning.row, fix })));
    const repairableFixes = [...repairableErrorFixes, ...repairableWarningFixes];

    return (
        <LegacyPageShell title="Import data payroll">
            <Head title="Import data payroll" />
            <div className="simpeg-import-page payroll-import-page mx-auto max-w-[1400px]">
                <header className="simpeg-import-header">
                    <div className="simpeg-import-heading">
                        <Link href="/payroll" className="mb-5 inline-flex items-center gap-1.5 text-sm font-bold text-blue-600 transition hover:text-blue-700"><ArrowLeft className="h-4 w-4" aria-hidden="true" />Kembali ke payroll</Link>
                        <p className="simpeg-import-kicker">Penggajian</p>
                        <h1 className="simpeg-text mt-2 text-3xl font-extrabold tracking-tight sm:text-4xl">Import data payroll</h1>
                        <p className="simpeg-muted mt-3 max-w-3xl text-sm leading-6 sm:text-base">Pilih periode, unggah template payroll, lalu periksa hasil pemeriksaan sebelum menyimpan data.</p>
                    </div>
                    <div className="simpeg-import-stepper" aria-label="Tahapan import payroll">
                        <Step number="1" label="Template" active />
                        <span className="simpeg-import-step-divider" aria-hidden="true" />
                        <Step number="2" label="Unggah" active={!preview} />
                        <span className="simpeg-import-step-divider" aria-hidden="true" />
                        <Step number="3" label="Preview" active={Boolean(preview)} />
                    </div>
                </header>

                {flash.error && <div role="alert" className="flex items-start gap-2 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm font-semibold text-red-800"><AlertCircle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />{flash.error}</div>}

                <div className="grid min-w-0 items-start gap-5 lg:grid-cols-2">
                    <section className="simpeg-import-card">
                        <div className="simpeg-import-card-heading">
                            <span className="simpeg-import-card-icon"><FileSpreadsheet className="h-5 w-5" aria-hidden="true" /></span>
                            <div><p className="simpeg-import-step-label">Langkah 1</p><h2 className="simpeg-text mt-1 text-lg font-semibold">Siapkan template</h2><p className="simpeg-muted mt-1 text-sm leading-5">Unduh template, lalu lengkapi data payroll.</p></div>
                        </div>
                        <div className="simpeg-import-card-body">
                            <div className="payroll-import-download">
                                <div className="min-w-0">
                                    <p className="simpeg-text text-sm font-semibold">Template payroll</p>
                                    <p className="simpeg-muted mt-1 text-xs leading-5">XLSX · {months[Number(upload.data.bulan) - 1]} {upload.data.tahun}</p>
                                </div>
                                <a href={`/payroll/template?tahun=${upload.data.tahun}&bulan=${upload.data.bulan}`} download className="simpeg-action-primary inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl px-4 py-2 text-sm font-medium"><Download className="h-4 w-4" aria-hidden="true" />Unduh template</a>
                            </div>
                            <ol className="payroll-import-guide" aria-label="Panduan mengisi template">
                                <li><span className="payroll-import-guide-number" aria-hidden="true">1</span><div><p className="simpeg-text font-medium">Pilih pegawai di kolom C</p><p>Kantor, unit kerja, status, dan nominal master terisi dari referensi database.</p></div></li>
                                <li><span className="payroll-import-guide-number" aria-hidden="true">2</span><div><p className="simpeg-text font-medium">Isi rekening di kolom E</p><p>Diisi manual. Kode kantor rekening di D otomatis dari tiga digit awal.</p></div></li>
                                <li><span className="payroll-import-guide-number" aria-hidden="true">3</span><div><p className="simpeg-text font-medium">Periksa nominal, lalu simpan</p><p>Lengkapi data kosong dan sesuaikan nominal bulanan. Simpan XLSX di Excel agar formula terhitung.</p></div></li>
                            </ol>
                            <details className="payroll-import-details">
                                <summary>Ketentuan &amp; tanggal gajian</summary>
                                <div className="simpeg-muted space-y-2 text-xs leading-5">
                                    <p>Tanggal gajian awal tanggal 25 pada periode yang dipilih. Ubah di Referensi Pegawai!AL2 bila perlu.</p>
                                    <p>Referensi mengikuti database dan akses akun saat diunduh. Unduh ulang bila data master berubah.</p>
                                    <p>Nama sheet boleh disesuaikan; pertahankan susunan kolom dan sheet referensi. Panduan lengkap tersedia di Contoh Pengisian.</p>
                                    <p>Nominal dan rekening akan divalidasi pada preview sebelum disimpan.</p>
                                </div>
                            </details>
                        </div>
                    </section>

                    <section className="simpeg-import-card">
                        <div className="simpeg-import-card-heading">
                            <span className="simpeg-import-card-icon"><UploadCloud className="h-5 w-5" aria-hidden="true" /></span>
                            <div><p className="simpeg-import-step-label">Langkah 2</p><h2 className="simpeg-text mt-1 text-lg font-semibold">Unggah file payroll</h2><p className="simpeg-muted mt-1 text-sm leading-5">Pilih periode yang sama dengan data pada file.</p></div>
                        </div>
                        <div className="simpeg-import-card-body">
                            <form onSubmit={submitPreview} className="space-y-4">
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div>
                                        <label htmlFor="payroll-import-year" className="simpeg-muted mb-2 block text-xs font-bold uppercase tracking-wide">Tahun</label>
                                        <input id="payroll-import-year" type="number" min="2000" max="2100" required value={upload.data.tahun} onChange={(event) => upload.setData('tahun', event.target.value)} className="simpeg-input h-11 w-full rounded-xl border px-3 text-sm outline-none focus:ring-4 focus:ring-[var(--simpeg-focus-ring)]" />
                                        {upload.errors.tahun && <p role="alert" className="mt-1 text-xs text-red-600">{upload.errors.tahun}</p>}
                                    </div>
                                    <div>
                                        <label htmlFor="payroll-import-month" className="simpeg-muted mb-2 block text-xs font-bold uppercase tracking-wide">Bulan</label>
                                        <SelectCombobox id="payroll-import-month" value={upload.data.bulan} onChange={(value) => upload.setData('bulan', value)} options={months.map((month, index) => ({ value: String(index + 1), label: month }))} placeholder="Pilih bulan" required />
                                        {upload.errors.bulan && <p role="alert" className="mt-1 text-xs text-red-600">{upload.errors.bulan}</p>}
                                    </div>
                                </div>
                                <label htmlFor="payroll-file" className={`simpeg-import-dropzone ${upload.data.file_xlsx ? 'simpeg-import-dropzone--selected' : ''}`}>
                                    <span className="simpeg-import-dropzone-icon"><UploadCloud className="h-6 w-6" aria-hidden="true" /></span>
                                    <span className="min-w-0"><span className="simpeg-import-file-name simpeg-text block text-sm font-medium">{upload.data.file_xlsx?.name || 'Pilih file payroll'}</span><span className="simpeg-muted mt-1 block text-xs">{upload.data.file_xlsx ? `${(upload.data.file_xlsx.size / 1024 / 1024).toFixed(2)} MB · Siap diperiksa` : 'XLSX · Maksimal 20 MB'}</span></span>
                                    <input id="payroll-file" type="file" accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required onChange={handleFileChange} className="sr-only" />
                                </label>
                                {upload.errors.file_xlsx && <p role="alert" className="text-xs text-red-600">{upload.errors.file_xlsx}</p>}
                                <div className="payroll-import-schedule">
                                    <CalendarClock className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />
                                    <p>Slip dikirim otomatis pukul 08.00 WIB sesuai tanggal gajian, setelah payroll aktif. Tanggal diperiksa saat preview.</p>
                                </div>
                                <button type="submit" disabled={upload.processing} className="simpeg-action-primary payroll-import-submit inline-flex min-h-11 items-center justify-center gap-2 rounded-xl px-5 py-2 text-sm font-medium disabled:cursor-not-allowed disabled:opacity-60"><UploadCloud className="h-4 w-4" aria-hidden="true" />{upload.processing ? 'Memeriksa file…' : 'Periksa dan tampilkan preview'}</button>
                            </form>
                        </div>
                    </section>
                </div>

                {preview && <section className="simpeg-import-card simpeg-import-preview-card">
                    <div className="simpeg-import-preview-header">
                        <div className="min-w-0">
                            <div className="flex items-center gap-2"><span className="simpeg-import-card-icon h-9 w-9 rounded-lg"><Database className="h-4 w-4" aria-hidden="true" /></span><div><p className="simpeg-import-step-label">Langkah 3</p><h2 className="simpeg-text mt-1 text-lg font-bold">Preview validasi</h2></div></div>
                            <div className="simpeg-import-summary"><span className="simpeg-import-summary-item">{Number(preview.row_count || 0).toLocaleString('id-ID')} baris pegawai</span><span className="simpeg-import-summary-item">{Number(preview.office_count || 0).toLocaleString('id-ID')} kantor terdeteksi</span><span className={`simpeg-import-summary-item ${hasErrors ? 'border-red-200 bg-red-50 text-red-700' : hasWarnings ? 'border-amber-200 bg-amber-50 text-amber-800' : 'border-emerald-200 bg-emerald-50 text-emerald-700'}`}>{hasErrors ? `${preview.error_count} masalah` : hasWarnings ? `${preview.warning_count} peringatan` : 'Semua baris sesuai'}</span></div>
                        </div>
                        <div className="flex flex-wrap items-start justify-end gap-2">{repairableFixes.length > 0 && <button type="button" onClick={repairAll} disabled={upload.processing} className="payroll-import-reference-action inline-flex min-h-11 shrink-0 items-center gap-2 rounded-xl border border-amber-300 bg-amber-50 px-4 py-2 text-sm font-bold text-amber-900 transition hover:border-amber-500 hover:bg-amber-100 focus:outline-none focus:ring-4 focus:ring-amber-500/20 disabled:cursor-not-allowed disabled:opacity-60"><Pencil className="h-4 w-4" aria-hidden="true" />{upload.processing ? 'Memeriksa ulang…' : `Terapkan referensi (${repairableFixes.length})`}</button>}{!hasErrors && !hasDuplicate && <form onSubmit={submitImport}><input type="hidden" value={confirm.data.preview_token} readOnly />{confirm.errors.preview_token && <p role="alert" className="mb-2 text-xs text-red-600">{confirm.errors.preview_token}</p>}{confirm.errors.file_xlsx && <p role="alert" className="mb-2 text-xs text-red-600">{confirm.errors.file_xlsx}</p>}<button type="submit" disabled={confirm.processing || !preview.token || !upload.data.file_xlsx} className="simpeg-action-primary inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl px-5 py-2 text-sm font-bold disabled:cursor-not-allowed disabled:opacity-60"><Save className="h-4 w-4" aria-hidden="true" />{confirm.processing ? (willRequireApproval ? 'Mengajukan…' : 'Menyimpan…') : (willRequireApproval ? 'Ajukan untuk approval' : 'Simpan data payroll')}</button></form>}</div>
                    </div>
                    <div className="space-y-4 p-4 sm:p-5">
                        {preview.replaces_current && <div className="payroll-import-notice flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900"><AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />Periode ini sudah memiliki data aktif. Setelah disimpan, batch sebelumnya menjadi riwayat dan tidak dihapus.</div>}
                        {hasErrors && <div className="rounded-xl border border-red-200 bg-red-50 p-4"><p className="mb-3 font-semibold text-red-700">Ditemukan {preview.error_count} masalah. Periksa dan perbaiki file sebelum mengimpor.</p><ul className="max-h-72 space-y-3 overflow-y-auto text-sm text-red-800">{(preview.errors || []).map((error, index) => <li key={`${error.row ?? 'header'}-${index}`} className="rounded-lg border border-red-200/80 bg-white/40 p-3"><div><span className="font-semibold">{error.row ? `Baris ${error.row}: ` : ''}</span>{error.messages.join('; ')}</div>{error.fixes?.length > 0 && <div className="mt-2 flex flex-wrap gap-2">{error.fixes.map((fix) => <button key={`${error.row}-${fix.field}`} type="button" onClick={() => openRepair(error, fix)} className="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-red-300 bg-white px-3 py-1.5 text-xs font-bold text-red-800 transition hover:border-red-500 hover:bg-red-50 focus:outline-none focus:ring-4 focus:ring-red-500/20"><Pencil className="h-3.5 w-3.5" aria-hidden="true" />Perbaiki {fix.label}</button>)}</div>}</li>)}</ul></div>}
                        {hasWarnings && <div className="payroll-import-notice rounded-xl border border-amber-200 bg-amber-50 p-4"><div className="mb-3"><p className="flex items-start gap-2 font-semibold text-amber-900"><AlertTriangle className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />Ditemukan {preview.warning_count} peringatan referensi master. Koreksi referensi bersifat opsional. Anda tetap dapat menyimpan nominal file tanpa mengikuti referensi master.</p></div><ul className="max-h-72 space-y-3 overflow-y-auto text-sm text-amber-900">{(preview.warnings || []).map((warning, index) => <li key={`${warning.row ?? 'header'}-${index}`} className="rounded-lg border border-amber-200/80 bg-white/40 p-3"><div><span className="font-semibold">{warning.row ? `Baris ${warning.row}: ` : ''}</span>{warning.messages.join('; ')}</div>{warning.fixes?.length > 0 && <div className="mt-2 flex flex-wrap gap-2">{warning.fixes.map((fix) => <button key={`${warning.row}-${fix.field}`} type="button" onClick={() => openRepair(warning, fix)} className="inline-flex min-h-9 items-center gap-1.5 rounded-lg border border-amber-300 bg-white px-3 py-1.5 text-xs font-bold text-amber-900 transition hover:border-amber-500 hover:bg-amber-50 focus:outline-none focus:ring-4 focus:ring-amber-500/20"><Pencil className="h-3.5 w-3.5" aria-hidden="true" />Perbaiki {fix.label}</button>)}</div>}</li>)}</ul></div>}
                        {!hasErrors && hasDuplicate ? <div className="rounded-xl border border-blue-200 bg-blue-50 p-4 text-sm text-blue-900">{preview.duplicate_current ? 'File ini sama dengan data payroll aktif untuk periode tersebut. Data baru tidak dibuat.' : 'File ini sama dengan pengajuan payroll yang masih menunggu persetujuan. Pengajuan baru tidak dibuat.'}</div> : !hasErrors && !hasDuplicate && !hasWarnings ? <div className="simpeg-card-soft flex items-start gap-2 rounded-xl border p-4 text-sm"><LockKeyhole className="mt-0.5 h-4 w-4 shrink-0" aria-hidden="true" />Pratinjau hanya menampilkan jumlah baris. Nilai gaji dan rekening tetap terlindungi dan diproses setelah konfirmasi.</div> : null}
                        <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3"><div className="simpeg-card-soft rounded-xl border p-4"><p className="simpeg-muted text-xs">Periode</p><p className="simpeg-text mt-1 font-semibold">{months[Number(preview.bulan) - 1]} {preview.tahun}</p></div><div className="simpeg-card-soft rounded-xl border p-4"><p className="simpeg-muted text-xs">Pengiriman slip</p><p className="simpeg-text mt-1 font-semibold">{preview.publication_mode === 'scheduled' ? `Terjadwal${preview.scheduled_at ? ` · ${preview.scheduled_at.replace('T', ' ')}` : ''}` : 'Setelah payroll aktif'}</p></div><div className="simpeg-card-soft rounded-xl border p-4"><p className="simpeg-muted text-xs">Status approval</p><p className="simpeg-text mt-1 font-semibold">{willRequireApproval ? 'Menunggu approval' : 'Dapat langsung disimpan'}</p></div></div>
                    </div>
                </section>}
            </div>

            {repairTarget && <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/50 p-4" role="presentation" onMouseDown={(event) => { if (event.target === event.currentTarget) setRepairTarget(null); }}><section className="simpeg-import-card w-full max-w-lg p-5 shadow-2xl sm:p-6" role="dialog" aria-modal="true" aria-labelledby="payroll-repair-title"><div className="flex items-start justify-between gap-4"><div><p className="simpeg-import-step-label">Perbaikan baris {repairTarget.row}</p><h2 id="payroll-repair-title" className="simpeg-text mt-1 text-xl font-bold">Perbaiki {repairTarget.fix.label}</h2><p className="simpeg-muted mt-2 text-sm leading-5">Nilai koreksi otomatis sudah diisi. Anda dapat menyesuaikannya sebelum file diperiksa ulang.</p></div><button type="button" onClick={() => setRepairTarget(null)} className="simpeg-utility inline-flex h-10 w-10 items-center justify-center rounded-lg border" aria-label="Tutup dialog perbaikan"><X className="h-4 w-4" aria-hidden="true" /></button></div><form onSubmit={saveRepair} className="mt-6 space-y-4"><div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900"><span className="font-semibold">Nilai pada file:</span> {repairTarget.fix.current_value || 'Kosong'}<span className="mx-2 text-amber-500">→</span><span className="font-semibold">Nilai koreksi:</span> {repairTarget.fix.suggested_value}</div><div><label htmlFor="payroll-repair-value" className="simpeg-muted mb-2 block text-xs font-bold uppercase tracking-wide">Nilai yang digunakan</label><input id="payroll-repair-value" type="text" inputMode="decimal" value={repairValue} onChange={(event) => setRepairValue(event.target.value)} autoFocus required className="simpeg-input h-11 w-full rounded-xl border px-3 text-sm outline-none focus:ring-4 focus:ring-[var(--simpeg-focus-ring)]" placeholder="Contoh: 550000" /></div><div className="flex justify-end gap-3"><button type="button" onClick={() => setRepairTarget(null)} className="simpeg-utility inline-flex min-h-11 items-center rounded-xl border px-4 py-2 text-sm font-bold">Batal</button><button type="submit" disabled={upload.processing} className="simpeg-action-primary inline-flex min-h-11 items-center gap-2 rounded-xl px-4 py-2 text-sm font-bold disabled:cursor-not-allowed disabled:opacity-60"><Pencil className="h-4 w-4" aria-hidden="true" />{upload.processing ? 'Memeriksa ulang…' : 'Perbaiki dan periksa ulang'}</button></div></form></section></div>}
        </LegacyPageShell>
    );
}
