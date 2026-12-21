import { Link, usePage } from '@inertiajs/react';
import {
    Armchair,
    BarChart3,
    CalendarClock,
    ClipboardList,
    CreditCard,
    KeyRound,
    Monitor,
    Megaphone,
    Printer,
    QrCode,
    Settings,
    Star,
    Store,
    UtensilsCrossed,
} from 'lucide-react';

export const ownerNavigationGroups = [
    {
        label: 'Ikhtisar',
        items: [
            { view: 'bi', label: 'Analisis BI', icon: BarChart3 },
        ],
    },
    {
        label: 'Pengelolaan Kafe',
        items: [
            { view: 'profile', label: 'Profil & Setup Kafe', icon: Store },
            { view: 'menu', label: 'Menu Kafe', icon: UtensilsCrossed },
            { view: 'tables', label: 'Meja & Area', icon: Armchair },
            { view: 'schedule', label: 'Jam Operasional & Shift', icon: CalendarClock },
        ],
    },
    {
        label: 'Operasional',
        items: [
            { action: 'orders', label: 'Pesanan Masuk', icon: ClipboardList },
            { view: 'reservations', label: 'Reservasi', icon: CalendarClock },
            { view: 'cashierStaff', label: 'Staf Kasir & POS', icon: KeyRound },
            { view: 'devices', label: 'Perangkat Terdaftar', icon: Printer },
            { routeName: 'pos', label: 'Terminal Kasir POS', icon: Monitor },
        ],
    },
    {
        label: 'Pertumbuhan & Monetisasi',
        items: [
            { view: 'reviews', label: 'Ulasan & Reputasi', icon: Star },
            { view: 'promotions', label: 'Promosi Visibilitas', icon: Megaphone },
            { view: 'payments', label: 'Pengaturan Pembayaran', icon: QrCode },
            { view: 'subscription', routeName: 'owner.subscription.dashboard', label: 'Subscription & Billing', icon: CreditCard },
        ],
    },
    {
        label: 'Akun',
        items: [
            { routeName: 'profile.edit', label: 'Pengaturan', icon: Settings },
        ],
    },
];

const navItemBase =
    'relative flex w-full min-w-0 shrink-0 items-center gap-2.5 rounded-xl px-3 py-2.5 text-left text-[12.5px] font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00] lg:px-3.5 lg:text-[13px]';

function TableStatusCard({ branch }) {
    const tablesTotal = branch.tablesTotal ?? 0;
    const tablesOccupied = branch.tablesOccupied ?? 0;
    const occupancy = tablesTotal > 0
        ? Math.round((tablesOccupied / tablesTotal) * 100)
        : 0;

    return (
        <section className="cf-card-surface p-4">
            <div className="flex items-center justify-between gap-2">
                <h2 className="text-[11px] font-semibold text-[var(--cf-text-primary)]">
                    Ringkasan status meja
                </h2>
                {tablesTotal > 0 && (
                    <span className="text-[11px] font-bold text-[var(--cf-success)]">
                        {occupancy}% terisi
                    </span>
                )}
            </div>
            {tablesTotal > 0 ? (
                <>
                    <div
                        role="progressbar"
                        aria-label="Persentase meja berstatus terisi"
                        aria-valuemin={0}
                        aria-valuemax={100}
                        aria-valuenow={occupancy}
                        className="mt-2.5 h-2 overflow-hidden rounded-full bg-[var(--cf-surface-muted)]"
                    >
                        <div
                            className="h-full rounded-full bg-[var(--cf-brand-secondary)] transition-[width]"
                            style={{ width: `${occupancy}%` }}
                        />
                    </div>
                    <p className="mt-2.5 text-[10.5px] text-[var(--cf-text-secondary)]">
                        {tablesOccupied} dari {tablesTotal} meja tercatat berstatus terisi
                    </p>
                </>
            ) : (
                <p className="mt-2 text-[10.5px] leading-4 text-[var(--cf-text-secondary)]">
                    Belum ada meja terdaftar.
                </p>
            )}
        </section>
    );
}

export default function OwnerSidebar({
    branch,
    activeView = 'bi',
    onNavigate,
    onOpenOrders,
}) {
    const { url = '' } = usePage();
    const currentPath = url.split(/[?#]/, 1)[0];

    const isRouteActive = (routeName) => {
        if (!routeName) {
            return false;
        }

        return currentPath === new URL(route(routeName), 'http://localhost').pathname;
    };

    return (
        <aside className="space-y-4 lg:sticky lg:top-23 lg:max-h-[calc(100vh-6.5rem)] lg:self-start lg:overflow-y-auto lg:pr-1">
            <div className="cf-card-surface flex items-center gap-3 p-4">
                <span className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#FCE9D7] text-[#8D4B00]">
                    <Store aria-hidden="true" className="h-5 w-5" />
                </span>
                <div className="min-w-0">
                    <p className="truncate text-[14.5px] font-semibold text-[var(--cf-text-primary)]">
                        {branch.storeName || 'Profil kafe belum diatur'}
                    </p>
                    <p className="mt-1 truncate text-[11px] font-medium text-[var(--cf-text-secondary)]">
                        {branch.area || 'Area belum diatur'}
                    </p>
                </div>
            </div>

            <nav
                aria-label="Navigasi owner"
                className="cf-card-surface p-3"
            >
                {ownerNavigationGroups.map((group, groupIndex) => (
                    <div key={group.label} className={groupIndex > 0 ? 'mt-2' : ''}>
                        <p className="px-2 pb-2 pt-1 text-[9.5px] font-semibold uppercase tracking-[0.16em] text-[var(--cf-text-secondary)]">
                            {group.label}
                        </p>
                        <ul className="grid grid-cols-2 gap-1 pb-1 lg:flex lg:flex-col lg:gap-0.5 lg:pb-0">
                            {group.items.map((item) => {
                                const Icon = item.icon;
                                const isActive = item.view === activeView || isRouteActive(item.routeName);
                                const sharedClass = `${navItemBase} ${
                                    isActive
                                        ? 'bg-[#F7EDE4] font-semibold text-[var(--cf-brand-primary)] hover:bg-[#F3E5D8]'
                                        : 'text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] hover:text-[var(--cf-text-primary)]'
                                }`;

                                return (
                                    <li key={item.label}>
                                        {item.routeName ? (
                                            <Link
                                                href={route(item.routeName)}
                                                aria-current={isActive ? 'page' : undefined}
                                                className={sharedClass}
                                            >
                                                <Icon
                                                    aria-hidden="true"
                                                    className={`h-4 w-4 shrink-0 ${
                                                        isActive
                                                            ? 'text-[var(--cf-brand-secondary)]'
                                                            : 'text-[var(--cf-text-secondary)]'
                                                    }`}
                                                />
                                                <span className="min-w-0 break-words leading-4">{item.label}</span>
                                            </Link>
                                        ) : (
                                            <button
                                                type="button"
                                                aria-current={isActive ? 'page' : undefined}
                                                onClick={() => {
                                                    if (item.action === 'orders') {
                                                        onOpenOrders();
                                                        return;
                                                    }

                                                    onNavigate(item.view);
                                                }}
                                                className={sharedClass}
                                            >
                                                {isActive && (
                                                    <span
                                                        aria-hidden="true"
                                                        className="absolute bottom-2 left-0 top-2 hidden w-0.75 rounded-full bg-[#8D4B00] lg:block"
                                                    />
                                                )}
                                                <Icon
                                                    aria-hidden="true"
                                                    className={`h-4 w-4 shrink-0 ${
                                                        isActive
                                                            ? 'text-[var(--cf-brand-secondary)]'
                                                            : 'text-[var(--cf-text-secondary)]'
                                                    }`}
                                                />
                                                <span className="min-w-0 break-words leading-4">{item.label}</span>
                                            </button>
                                        )}
                                    </li>
                                );
                            })}
                        </ul>
                    </div>
                ))}
            </nav>

            <TableStatusCard branch={branch} />
        </aside>
    );
}
