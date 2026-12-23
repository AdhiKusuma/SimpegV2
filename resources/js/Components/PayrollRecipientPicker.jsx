import { useState } from 'react';
import { ArrowUpRight, CheckCheck, Search, Users } from 'lucide-react';
import Modal from './PayrollMailModal';

export default function PayrollRecipientPicker({ kind, options, selected, onApply, close }) {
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

