import { CreditCard } from 'lucide-react';
import { formatRupiah } from '../lib/payrollMoney';

// A future server-side API adapter supplies { status, facilities } after
// employee access checks. No endpoint or credentials are exposed here.
// Each facility: { id, product, plafond, tenor_months, realised_at, status,
// collectibility }. Missing values remain unknown, rather than zero.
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
            <p className="simpeg-muted mt-3 text-sm leading-6">{messages[status] || messages.not_connected}</p>
        </> : facilities.length === 0 ? <p className="simpeg-muted mt-4 text-sm">Tidak ada fasilitas kredit pada data yang diterima.</p> : <ul className="simpeg-employee-record-list">{facilities.map((facility, index) => <li key={facility.id || index}>
            <strong className="simpeg-text font-medium">{facility.product || 'Produk belum tercatat'}</strong>
            <dl className="simpeg-employee-credit-fields">{[
                ['Plafon', facility.plafond == null ? '—' : formatRupiah(facility.plafond)],
                ['Tenor', facility.tenor_months == null ? '—' : `${facility.tenor_months} bulan`],
                ['Tanggal realisasi', facility.realised_at || '—'],
                ['Status kredit', facility.status || '—'],
                ['Kolektibilitas', facility.collectibility ?? '—'],
            ].map(([label, value]) => <div key={label}><dt className="simpeg-muted">{label}</dt><dd className="simpeg-text">{value}</dd></div>)}</dl>
        </li>)}</ul>}
    </section>;
}
