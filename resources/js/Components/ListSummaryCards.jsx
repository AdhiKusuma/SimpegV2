import { BarChart3, Layers3, Users } from 'lucide-react';
import { formatRupiah } from '../lib/payrollMoney';

const icons = [BarChart3, Users, Layers3];
const number = new Intl.NumberFormat('id-ID');

export default function ListSummaryCards({ cards = [] }) {
    if (!cards.length) return null;

    return <section className="simpeg-list-summary" aria-label="Ringkasan hasil sesuai filter dan cakupan akses">
        <p className="simpeg-muted simpeg-list-summary-caption">Ringkasan sesuai filter dan cakupan akses</p>
        <dl className="simpeg-list-summary-grid">
            {cards.map((card, index) => {
                const Icon = icons[index % icons.length];
                return <div key={card.label} className="simpeg-card simpeg-list-summary-card">
                    <div className="simpeg-list-summary-heading">
                        <dt className="simpeg-text">{card.label}</dt>
                        <span className="simpeg-list-summary-icon" aria-hidden="true"><Icon size={18} /></span>
                    </div>
                    <dd><span className={`simpeg-list-summary-value ${card.format === 'currency' ? 'simpeg-list-summary-value--money' : ''}`}>{card.format === 'currency' ? formatRupiah(card.value) : number.format(card.value)}</span><span className="simpeg-muted simpeg-list-summary-unit">{card.unit}</span></dd>
                    {card.description && <dd className="simpeg-muted mt-2 text-xs leading-5 break-words">{card.description}</dd>}
                </div>;
            })}
        </dl>
    </section>;
}
