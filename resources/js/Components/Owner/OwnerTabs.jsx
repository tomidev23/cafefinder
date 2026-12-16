import {
    Armchair,
    CalendarClock,
    Printer,
} from 'lucide-react';

const operationalTabs = [
    {
        id: 'tables',
        label: 'Meja & Area',
        icon: Armchair,
    },
    {
        id: 'schedule',
        label: 'Jadwal & Shift',
        icon: CalendarClock,
    },
    {
        id: 'devices',
        label: 'Perangkat Kasir',
        icon: Printer,
    },
];

export function OwnerTabs({ items, active, onSelect, className = '' }) {
    return (
        <nav aria-label="Navigasi operasional gerai" className={className}>
            <ul className="flex flex-wrap gap-x-3 gap-y-0.5 pt-2">
                {items.map((item) => {
                const Icon = item.icon;
                const isActive = item.id === active;

                return (
                    <li key={item.id}>
                        <button
                            type="button"
                            aria-current={isActive ? 'page' : undefined}
                            onClick={() => onSelect(item.id)}
                            className={`relative inline-flex min-h-10 shrink-0 items-center gap-2 whitespace-nowrap border-b-2 px-3 pb-2.5 pt-1 text-[11.5px] font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] ${
                                isActive
                                    ? 'border-[var(--cf-brand-secondary)] font-semibold text-[var(--cf-brand-primary)]'
                                    : 'border-transparent text-[var(--cf-text-secondary)] hover:text-[var(--cf-text-primary)]'
                            }`}
                        >
                            {Icon && (
                                <Icon
                                    aria-hidden="true"
                                    className={`h-3.5 w-3.5 ${
                                        isActive
                                            ? 'text-[var(--cf-brand-secondary)]'
                                            : 'text-[var(--cf-text-secondary)]'
                                    }`}
                                />
                            )}
                            {item.label}
                        </button>
                    </li>
                );
                })}
            </ul>
        </nav>
    );
}

export default function OwnerOperationalTabs({ active, onNavigate }) {
    return (
        <OwnerTabs
            items={operationalTabs}
            active={active}
            onSelect={onNavigate}
        />
    );
}
