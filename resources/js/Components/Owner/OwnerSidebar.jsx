import { Link } from '@inertiajs/react';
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
    Settings,
    Star,
    Store,
    UtensilsCrossed,
} from 'lucide-react';

const navGroups = [
    {
        label: 'Menu Utama',
        items: [
            { view: 'profile', label: 'Profil & Setup Kafe', icon: Store },
            { view: 'bi', label: 'Analisis BI', icon: BarChart3 },
            { action: 'orders', label: 'Manajemen Pesanan', icon: ClipboardList },
            { view: 'reservations', label: 'Reservasi', icon: CalendarClock },
            { view: 'menu', label: 'Menu Kafe', icon: UtensilsCrossed },
            { view: 'reviews', label: 'Ulasan & Reputasi', icon: Star },
            { view: 'promotions', label: 'Promosi Visibilitas', icon: Megaphone },
        ],
    },
    {
        label: 'Operasional',
        items: [
            { view: 'tables', label: 'Kelola Meja', icon: Armchair },
            { view: 'devices', label: 'Perangkat', icon: Printer },
            { view: 'cashierStaff', label: 'Staf Kasir & POS', icon: KeyRound },
            { routeName: 'pos', label: 'Terminal Kasir POS', icon: Monitor },
            { view: 'schedule', label: 'Jadwal & Shift', icon: CalendarClock },
        ],
    },
    {
        label: 'Preferensi',
        items: [
            { view: 'subscription', routeName: 'owner.subscription.dashboard', label: 'Subscription & Billing', icon: CreditCard },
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
        <section className="rounded-2xl border border-[#D8DEEF] bg-[#EFF3FF] p-4 dark:border-stone-700 dark:bg-stone-900">
            <div className="flex items-center justify-between gap-2">
                <h2 className="text-[11px] font-semibold text-[#4B4653] dark:text-stone-300">
                    Status meja saat ini
                </h2>
                {tablesTotal > 0 && (
                    <span className="text-[11px] font-bold text-[#0D7A5F]">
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
                        className="mt-2.5 h-2 overflow-hidden rounded-full bg-[#D5DDF0] dark:bg-stone-700"
                    >
                        <div
                            className="h-full rounded-full bg-[#8D4B00] transition-[width]"
                            style={{ width: `${occupancy}%` }}
                        />
                    </div>
                    <p className="mt-2.5 text-[10.5px] text-[#5F5B68] dark:text-stone-400">
                        {tablesOccupied} dari {tablesTotal} meja berstatus terisi
                    </p>
                </>
            ) : (
                <p className="mt-2 text-[10.5px] leading-4 text-[#5F5B68] dark:text-stone-400">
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
    return (
        <aside className="space-y-4 lg:sticky lg:top-23 lg:max-h-[calc(100vh-6.5rem)] lg:self-start lg:overflow-y-auto lg:pr-1">
            <div className="flex items-center gap-3 rounded-2xl border border-[#ECECF3] bg-white p-4 shadow-sm shadow-[#20263A]/3">
                <span className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-xl bg-[#FCE9D7] text-[#8D4B00]">
                    <Store aria-hidden="true" className="h-5 w-5" />
                </span>
                <div className="min-w-0">
                    <p className="truncate text-[14.5px] font-semibold text-[#231F2B]">
                        {branch.storeName || 'Profil kafe belum diatur'}
                    </p>
                    <p className="mt-1 truncate text-[11px] font-medium text-[#6F6A78]">
                        {branch.area || 'Area belum diatur'}
                    </p>
                </div>
            </div>

            <nav
                aria-label="Navigasi owner"
                className="rounded-2xl border border-[#ECECF3] bg-white p-3 shadow-sm shadow-[#20263A]/3"
            >
                {navGroups.map((group, groupIndex) => (
                    <div key={group.label} className={groupIndex > 0 ? 'mt-2' : ''}>
                        <p className="px-2 pb-2 pt-1 text-[9.5px] font-semibold uppercase tracking-[0.16em] text-[#6F6A78]">
                            {group.label}
                        </p>
                        <ul className="grid grid-cols-2 gap-1 pb-1 lg:flex lg:flex-col lg:gap-0.5 lg:pb-0">
                            {group.items.map((item) => {
                                const Icon = item.icon;
                                const isActive = item.view === activeView;
                                const sharedClass = `${navItemBase} ${
                                    isActive
                                        ? 'bg-[#FFEADB] font-semibold text-[#6F3A0E] hover:bg-[#FFE3CF]'
                                        : 'text-[#514C59] hover:bg-[#F7F7FB] hover:text-[#231F2B]'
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
                                                            ? 'text-[#8D4B00]'
                                                            : 'text-[#77727F]'
                                                    }`}
                                                />
                                                <span className="leading-4">{item.label}</span>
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
                                                            ? 'text-[#8D4B00]'
                                                            : 'text-[#77727F]'
                                                    }`}
                                                />
                                                <span className="leading-4">{item.label}</span>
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
