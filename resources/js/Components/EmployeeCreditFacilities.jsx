import { CreditCard } from 'lucide-react';
import { formatRupiah } from '../lib/payrollMoney';

const dateLabel = (value) => /^\d{4}-\d{2}-\d{2}$/.test(value || '') ? value.split('-').reverse().join('-') : '—';

// Receives only the server-normalized, authorized employee's facilities.
export default function EmployeeCreditFacilities({ data }) {
    const status = data?.status || 'not_connected';
    const facilities = status === 'ready' && Array.isArray(data?.facilities) ? data.facilities : [];
    const messages = {
        not_connected: 'Data fasilitas kredit akan ditampilkan setelah layanan kredit terhubung.',
        loading: 'Sedang memuat fasilitas kredit pegawai…',
        error: 'Data fasilitas kredit belum dapat dimuat. Silakan coba kembali nanti.',
    };
    return <section className="simpeg-profile-panel simpeg-employee-credit-panel p-4 sm:p-6" aria-labelledby="employee-credit-title" aria-busy={status === 'loading'}>
        <div className="simpeg-employee-panel-title"><CreditCard size={19} aria-hidden="true" /><h2 id="employee-credit-title" className="simpeg-text text-lg font-medium">Fasilitas kredit pegawai</h2></div>
        {status !== 'ready' ? <>
            <p className="simpeg-employee-credit-state" role="status">{status === 'loading' ? 'Memuat data' : status === 'error' ? 'Belum tersedia' : 'Belum terhubung'}</p>
            <p className="simpeg-muted mt-3 text-sm leading-6">{status === 'error' && data?.error_code === 'access_denied' ? 'Layanan kredit menolak akses. Periksa izin dan token integrasi API.' : messages[status] || messages.not_connected}</p>
        </> : <>
            <p className="simpeg-muted mt-3 text-sm">{data?.snapshot_date ? `Data per ${dateLabel(data.snapshot_date)}` : 'Tanggal data belum tersedia'}{data?.fallback_used && ' · Menggunakan data cadangan'}</p>
            {facilities.length === 0 ? <p className="simpeg-muted mt-4 text-sm">Tidak ada fasilitas kredit pada data yang diterima.</p> : <div className="mt-4 overflow-x-auto rounded-xl border border-[var(--simpeg-border)]"><table className="w-full text-left text-sm"><thead><tr>{['Fasilitas', 'Plafon', 'Tenor', 'Baki debet', 'Realisasi', 'Kolektibilitas'].map((label) => <th key={label} className="whitespace-nowrap p-3 font-medium simpeg-muted">{label}</th>)}</tr></thead><tbody>{facilities.map((facility, index) => <tr key={index} className="border-t border-[var(--simpeg-border)]">
                <td className="min-w-40 p-3 simpeg-text font-medium">{facility.product || '—'}</td>
                <td className="whitespace-nowrap p-3 simpeg-text">{facility.plafond == null ? '—' : formatRupiah(facility.plafond)}</td>
                <td className="whitespace-nowrap p-3 simpeg-text">{facility.tenor_months == null ? '—' : `${facility.tenor_months} bulan`}</td>
                <td className="whitespace-nowrap p-3 simpeg-text">{facility.outstanding == null ? '—' : formatRupiah(facility.outstanding)}</td>
                <td className="whitespace-nowrap p-3 simpeg-text">{dateLabel(facility.realised_at)}</td>
                <td className="whitespace-nowrap p-3 simpeg-text">{facility.collectibility || '—'}{facility.collectibility_code && <span className="simpeg-muted"> ({facility.collectibility_code})</span>}</td>
            </tr>)}</tbody></table></div>}
        </>}
    </section>;
}
