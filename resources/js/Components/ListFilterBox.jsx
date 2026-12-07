import { usePage } from '@inertiajs/react';
import MobileFilterGroup from './MobileFilterGroup';

export default function ListFilterBox({ id }) {
    const { additionalFilters = [] } = usePage().props;
    if (!additionalFilters.length) return null;

    return <section className="simpeg-filter-only-shell mb-5" aria-label="Filter data">
        <form method="get" className="simpeg-filter-toolbar simpeg-filter-toolbar--mobile-panel">
            <MobileFilterGroup id={id} />
        </form>
    </section>;
}
