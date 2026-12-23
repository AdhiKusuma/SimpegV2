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
        <div className="simpeg-employee-panel-heading"><span className="simpeg-employee-panel-icon" aria-hidden="true"><CreditCard size={18} /></span><h2 id="employee-credit-title" className="simpeg-text">Fasilitas kredit pegawai</h2></div>
        {status !== 'ready' ? <>
            <p className="simpeg-employee-credit-state" role="status">{status === 'loading' ? 'Memuat data' : status === 'error' ? 'Belum tersedia' : 'Belum terhubung'}</p>
            <p className="simpeg-muted mt-3 text-sm leading-6">{status === 'error' && data?.error_code === 'access_denied' ? 'Layanan kredit menolak akses. Periksa izin dan token integrasi API.' : messages[status] || messages.not_connected}</p>
        </> : <>
            <p className="simpeg-muted mt-3 text-sm">{data?.snapshot_date ? `Data per ${dateLabel(data.snapshot_date)}` : 'Tanggal data belum tersedia'}{data?.fallback_used && ' · Menggunakan data cadangan'}</p>
            {facilities.length === 0 ? <p className="simpeg-muted mt-4 text-sm">Tidak ada fasilitas kredit pada data yang diterima.</p> : <ul className="simpeg-employee-credit-list" aria-label="Daftar fasilitas kredit">{facilities.map((facility, index) => <li key={index} className="simpeg-employee-credit-item">
                <div className="simpeg-employee-credit-item-heading">
                    <h3 className="simpeg-text font-medium">{facility.product || 'Nama fasilitas belum tersedia'}</h3>
                    <span className="simpeg-employee-credit-collectibility"><span className="simpeg-muted">Kolektibilitas</span><strong className="simpeg-text">{facility.collectibility || '—'}{facility.collectibility_code && ` (${facility.collectibility_code})`}</strong></span>
                </div>
                <dl className="simpeg-employee-credit-amounts">{[
                    ['Plafon', facility.plafond],
                    ['Baki debet', facility.outstanding],
                ].map(([label, value]) => <div key={label}><dt className="simpeg-muted">{label}</dt><dd className="simpeg-text">{value == null ? '—' : formatRupiah(value)}</dd></div>)}</dl>
                <dl className="simpeg-employee-credit-terms">
                    <div><dt className="simpeg-muted">Tenor</dt><dd className="simpeg-text">{facility.tenor_months == null ? '—' : `${facility.tenor_months} bulan`}</dd></div>
                    <div><dt className="simpeg-muted">Tanggal realisasi</dt><dd className="simpeg-text">{dateLabel(facility.realised_at)}</dd></div>
                </dl>
            </li>)}</ul>}
        </>}
    </section>;
}
