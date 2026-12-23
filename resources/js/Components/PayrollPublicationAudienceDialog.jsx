import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { CalendarClock, CheckCheck, Users } from 'lucide-react';
import Modal from './PayrollMailModal';
import RecipientPicker from './PayrollRecipientPicker';
import SelectCombobox from './SelectCombobox';

async function requestJson(url, body = null, signal) {
    const response = await fetch(url, {
        method: body === null ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store', signal,
        headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '' },
        ...(body === null ? {} : { body: JSON.stringify(body) }),
    });
    const payload = await response.json().catch(() => ({}));
    if (!response.ok) throw new Error(Object.values(payload.errors || {}).flat().join(' ') || payload.message || 'Permintaan gagal. Coba muat ulang halaman.');
    return payload;
}

export default function PayrollPublicationAudienceDialog({ publication, close }) {
    const base = `/payroll/publications/${publication.id}`;
    const [options, setOptions] = useState(null);
    const [target, setTarget] = useState(publication.target_mode || 'all');
    const [values, setValues] = useState(publication.target_values || []);
    const [picker, setPicker] = useState(false);
    const [mode, setMode] = useState(publication.dialog_mode || (publication.status === 'scheduled' ? 'scheduled' : 'immediate'));
    const [date, setDate] = useState(publication.scheduled_at_input || '');
    const [preview, setPreview] = useState(null);
    const [confirmed, setConfirmed] = useState(false);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    useEffect(() => {
        const controller = new AbortController();
        requestJson(`${base}/audience`, null, controller.signal).then(setOptions).catch((failure) => { if (failure.name !== 'AbortError') setError(failure.message); });
        return () => controller.abort();
    }, [base]);
    useEffect(() => { setPreview(null); setConfirmed(false); }, [target, values, mode, date]);
    const choices = (options?.[target] || []).map((item) => ({ ...item, id: String(item.id), name: item.name || item.id }));
    const noun = target === 'offices' ? 'kantor' : target === 'positions' ? 'jabatan' : 'pegawai';
    const check = async () => {
        setBusy(true); setError('');
        try { setPreview(await requestJson(`${base}/audience/preview`, { target, values })); }
        catch (failure) { setError(failure.message); setPreview(null); }
        finally { setBusy(false); }
    };
    const submit = (event) => {
        event.preventDefault();
        if (!confirmed || !preview || busy) return;
        setBusy(true); setError('');
        router.post(`${base}/${mode === 'scheduled' ? 'schedule' : 'send'}`, { target, values, confirmed: true, preview_token: preview.token, ...(mode === 'scheduled' ? { scheduled_at: date } : {}) }, {
            preserveScroll: true, onSuccess: close,
            onError: (errors) => { setError(Object.values(errors).flat().join(' ')); setPreview(null); setConfirmed(false); },
            onFinish: () => setBusy(false),
        });
    };
    return <>
        <Modal title={`Penerima publikasi · ${publication.period}`} close={busy ? () => {} : close} size="picker">
            <form className="payroll-mail payroll-mail-panel" onSubmit={submit}>
                <p className="simpeg-muted text-sm">Publikasikan slip ke akun SIMPEG dan menu Files. Hanya pegawai pada batch ini yang dapat dipilih.</p>
                {error && <div className="payroll-mail-alert" role="alert">{error}</div>}
                {!options ? (!error && <p className="simpeg-muted text-sm" role="status">Memuat pilihan penerima…</p>) : <>
                    <SelectCombobox id="publication-target" label="Tujuan publikasi" value={target} onChange={(value) => { setTarget(value); setValues([]); if (value !== 'all') setPicker(true); }} options={[{ value: 'all', label: 'Semua pegawai pada batch' }, { value: 'offices', label: 'Pilih kantor' }, { value: 'positions', label: 'Pilih jabatan' }, { value: 'employees', label: 'Pilih pegawai' }]} />
                    {target !== 'all' && <div className="payroll-mail-selection"><div className="payroll-mail-selection-header"><span><Users size={16} /><strong>{values.length} {noun} dipilih</strong></span><button type="button" className="simpeg-utility" onClick={() => setPicker(true)}>Ubah pilihan</button></div><p>{choices.filter((item) => values.includes(item.id)).slice(0, 2).map((item) => item.name).join(', ')}{values.length > 2 && ` +${values.length - 2} lainnya`}</p></div>}
                    <SelectCombobox id="publication-mode" label="Waktu publikasi" value={mode} onChange={setMode} options={[{ value: 'immediate', label: 'Publikasikan sekarang' }, { value: 'scheduled', label: 'Jadwalkan publikasi' }]} />
                    {mode === 'scheduled' && <label>Jadwal (WIB)<input type="datetime-local" required value={date} onChange={(event) => setDate(event.target.value)} /><small>Waktu yang sudah lewat akan diproses pada putaran scheduler berikutnya.</small></label>}
                    <p className="payroll-mail-help">Pilihan dibekukan saat dikonfirmasi. Penerima yang sudah dipublikasikan tetap memiliki akses, dan notifikasi yang sudah tercatat tidak dikirim ulang.</p>
                    <button type="button" className="simpeg-utility" disabled={busy || (target !== 'all' && !values.length)} onClick={check}><CheckCheck size={15} />{busy ? 'Memeriksa…' : 'Periksa penerima'}</button>
                    {preview && <div className="payroll-mail-cleanup-preview" role="status"><strong>{preview.total} pegawai dipilih · {preview.accounts} akun terhubung</strong><p>{preview.notified} pegawai sudah memiliki notifikasi. Pegawai terpilih tanpa akun tetap dapat melihat slip setelah akunnya terhubung.</p></div>}
                    {preview?.recipients?.length > 0 && <div className="payroll-mail-scroll" style={{ maxHeight: '12rem', overflowY: 'auto' }}><table><thead><tr><th>Pegawai</th><th>Kantor</th></tr></thead><tbody>{preview.recipients.map((person) => <tr key={person.employee_id}><td><strong>{person.employee_name || person.employee_id}</strong><small>{person.employee_id}</small></td><td>{person.office_name || '—'}</td></tr>)}</tbody></table>{preview.total > preview.recipients.length && <p className="payroll-mail-help">Menampilkan {preview.recipients.length} dari {preview.total} pegawai terpilih.</p>}</div>}
                    {preview && <label className="payroll-mail-check"><input type="checkbox" checked={confirmed} onChange={(event) => setConfirmed(event.target.checked)} />Saya sudah memeriksa penerima dan waktu publikasi.</label>}
                </>}
                <div className="payroll-mail-modal-actions"><button type="button" className="simpeg-utility" disabled={busy} onClick={close}>Batal</button><button type="submit" className="simpeg-primary" disabled={busy || !confirmed || !preview || (mode === 'scheduled' && !date)}><CalendarClock size={16} />{busy ? 'Memproses…' : mode === 'scheduled' ? 'Jadwalkan publikasi' : 'Publikasikan'}</button></div>
            </form>
        </Modal>
        {picker && <RecipientPicker kind={target} options={choices} selected={values} close={() => setPicker(false)} onApply={(selected) => { setValues(selected); setPicker(false); }} />}
    </>;
}
