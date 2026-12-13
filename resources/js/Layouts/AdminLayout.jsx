import { useState } from 'react';
import { Head, Link, usePage } from '@inertiajs/react';
import {
    Activity,
    BadgeDollarSign,
    Building2,
    CalendarDays,
    ChartNoAxesCombined,
    ChevronRight,
    ClipboardList,
    FileText,
    LayoutDashboard,
    LogOut,
    Menu,
    Settings,
    ShieldCheck,
    Users,
    Wallet,
    X,
} from 'lucide-react';

const navigationGroups = [
    {
        title: 'Ruang kerja',
        items: [
            { label: 'Overview', icon: LayoutDashboard, route: 'admin.index', href: '/admin', enabled: true },
        ],
    },
    {
        title: 'Pengelolaan',
        items: [
            { label: 'Users', icon: Users, route: 'admin.users.index', href: '/admin/users', enabled: true },
            { label: 'Cafes', icon: Building2, route: 'admin.cafes.index', href: '/admin/cafes', enabled: true },
        ],
    },
    {
        title: 'Pemantauan',
        items: [
            { label: 'Transactions', icon: ClipboardList, route: 'admin.transactions.index', href: '/admin/transactions', enabled: true },
            { label: 'POS Sessions', icon: Wallet, route: 'admin.pos-sessions.index', href: '/admin/pos-sessions', enabled: true },
            { label: 'Reservations', icon: CalendarDays, route: 'admin.reservations.index', href: '/admin/reservations', enabled: true },
            { label: 'Reviews', icon: FileText, route: 'admin.reviews.index', href: '/admin/reviews', enabled: true },
            { label: 'Reports', icon: ChartNoAxesCombined, route: 'admin.reports.index', href: '/admin/reports', enabled: true },
        ],
    },
    {
        title: 'Monetisasi & platform',
        items: [
            { label: 'Monetization Overview', icon: ChartNoAxesCombined, route: 'admin.monetization.index', href: '/admin/monetization', enabled: true },
            { label: 'Subscriptions', icon: BadgeDollarSign, route: 'admin.monetization.subscriptions.index', href: '/admin/monetization/subscriptions', enabled: true },
            { label: 'Plans & Pricing', icon: BadgeDollarSign, route: 'admin.monetization.plans.index', href: '/admin/monetization/plans', enabled: true },
            { label: 'Subscription Invoices', icon: ClipboardList, route: 'admin.monetization.invoices.index', href: '/admin/monetization/invoices', enabled: true },
            { label: 'Subscription Payments', icon: Wallet, route: 'admin.monetization.payments.index', href: '/admin/monetization/payments', enabled: true },
            { label: 'Reconciliation Monitoring', icon: Activity, route: 'admin.monetization.reconciliation.index', href: '/admin/monetization/reconciliation', enabled: true },
            { label: 'Audit Logs', icon: Activity, route: 'admin.audit.index', href: '/admin/audit-logs', enabled: true },
            { label: 'Settings', icon: Settings, route: 'admin.settings.index', href: '/admin/settings', enabled: true },
        ],
    },
];

function Navigation({ pathname, onNavigate }) {
    return navigationGroups.map((group) => (
        <div key={group.title} className="mb-5">
            <h2 className="mb-2 px-3 text-[10px] font-bold uppercase tracking-[0.16em] text-stone-400">{group.title}</h2>
            <div className="space-y-1">
                {group.items.map(({ label, icon: Icon, route: routeName, href, enabled, phase }) => {
                    const active = enabled && (pathname === href || (href !== '/admin' && pathname.startsWith(`${href}/`)));
                    const className = `flex min-h-10 items-center gap-3 rounded-xl px-3 text-[13px] font-semibold transition focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 ${active ? 'bg-amber-50 text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300' : enabled ? 'text-stone-600 hover:bg-stone-100 hover:text-stone-900 dark:text-stone-300 dark:hover:bg-stone-800' : 'cursor-not-allowed text-stone-400 dark:text-stone-600'}`;

                    if (!enabled) {
                        return <span key={label} aria-disabled="true" title="Belum tersedia" className={className}><Icon aria-hidden="true" className="h-4 w-4 shrink-0" /><span className="flex-1">{label}</span>{phase ? <span className="rounded bg-stone-100 px-1.5 py-0.5 text-[9px] font-bold dark:bg-stone-800">{phase}</span> : <span className="text-[10px]">Segera</span>}</span>;
                    }

                    return <Link key={label} href={route(routeName)} onClick={onNavigate} aria-current={active ? 'page' : undefined} className={className}><Icon aria-hidden="true" className="h-4 w-4 shrink-0" /><span className="flex-1">{label}</span>{active && <ChevronRight aria-hidden="true" className="h-3.5 w-3.5" />}</Link>;
                })}
            </div>
        </div>
    ));
}

function Brand() {
    return <Link href={route('admin.index')} className="flex items-center gap-3 rounded-xl px-3 py-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800">
        <span className="rounded-xl bg-[#56311F] p-2.5 text-white"><ShieldCheck aria-hidden="true" className="h-5 w-5" /></span>
        <span><span className="block text-sm font-extrabold tracking-tight">CafeFinder</span><span className="text-[11px] text-stone-500">Platform Admin</span></span>
    </Link>;
}

export default function AdminLayout({ children, title = 'Super Admin' }) {
    const { props, url } = usePage();
    const { auth } = props;
    const [mobileNavigationOpen, setMobileNavigationOpen] = useState(false);
    const pathname = (url ?? '/admin').split('?')[0];
    const name = auth?.user?.name ?? 'Administrator';
    const adminStatus = props.flash?.adminStatus;
    const initials = name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase();

    return (
        <div className="min-h-screen bg-[#F7F6F3] text-stone-900 dark:bg-stone-950 dark:text-stone-100">
            <Head title={title} />
            <div className="mx-auto flex min-h-screen max-w-[1680px]">
                <aside aria-label="Navigasi Super Admin" className="sticky top-0 hidden h-screen w-[260px] shrink-0 flex-col border-r border-stone-200/80 bg-white px-4 py-6 dark:border-stone-800 dark:bg-stone-900 lg:flex">
                    <Brand />
                    <nav className="mt-8 flex-1 overflow-y-auto pr-1"><Navigation pathname={pathname} /></nav>
                    <div className="mt-4 rounded-2xl border border-stone-200 bg-stone-50 p-3.5 dark:border-stone-800 dark:bg-stone-950">
                        <p className="text-xs font-bold text-stone-700 dark:text-stone-200">Ruang platform</p>
                        <p className="mt-1 text-[11px] leading-5 text-stone-500">Akses administratif terpisah dari operasional gerai dan POS.</p>
                    </div>
                </aside>

                <main className="min-w-0 flex-1">
                    <header className="sticky top-0 z-30 border-b border-stone-200/80 bg-white/95 px-4 py-3 backdrop-blur dark:border-stone-800 dark:bg-stone-900/95 sm:px-7">
                        <div className="flex min-h-11 items-center justify-between gap-3">
                            <div className="flex items-center gap-3">
                                <button type="button" onClick={() => setMobileNavigationOpen((open) => !open)} aria-expanded={mobileNavigationOpen} aria-controls="admin-mobile-navigation" aria-label={mobileNavigationOpen ? 'Tutup navigasi' : 'Buka navigasi'} className="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-stone-200 text-stone-600 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:border-stone-700 dark:text-stone-300 lg:hidden">
                                    {mobileNavigationOpen ? <X aria-hidden="true" className="h-4 w-4" /> : <Menu aria-hidden="true" className="h-4 w-4" />}
                                </button>
                                <div><p className="text-[10px] font-bold uppercase tracking-[0.17em] text-amber-900 dark:text-amber-400">CafeFinder Platform</p><h1 className="mt-0.5 text-base font-bold sm:text-lg">{title}</h1></div>
                            </div>
                            <div className="flex items-center gap-2.5 sm:gap-3">
                                <div className="hidden text-right sm:block"><p className="max-w-48 truncate text-sm font-semibold">{name}</p><p className="text-[11px] text-stone-500">Administrator platform</p></div>
                                <Link href={route('admin.two-factor.security')} aria-label="Pengaturan keamanan akun" title="Keamanan akun" className="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-stone-200 text-stone-600 hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:border-stone-700 dark:text-stone-300 dark:hover:bg-stone-800"><Settings aria-hidden="true" className="h-4 w-4" /></Link>
                                <span aria-hidden="true" className="flex h-9 w-9 items-center justify-center rounded-full bg-[#56311F] text-xs font-bold text-white">{initials}</span>
                                <Link href={route('admin.logout')} method="post" as="button" aria-label="Keluar" className="inline-flex h-10 items-center gap-2 rounded-xl border border-stone-200 px-3 text-sm font-semibold text-stone-600 transition hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:border-stone-700 dark:text-stone-300 dark:hover:bg-stone-800"><LogOut aria-hidden="true" className="h-4 w-4" /><span className="hidden md:inline">Keluar</span></Link>
                            </div>
                        </div>
                        {mobileNavigationOpen && <nav id="admin-mobile-navigation" aria-label="Navigasi Super Admin" className="mt-4 max-h-[70vh] overflow-y-auto border-t border-stone-200 pt-4 dark:border-stone-800 lg:hidden"><Brand /><div className="mt-4"><Navigation pathname={pathname} onNavigate={() => setMobileNavigationOpen(false)} /></div></nav>}
                    </header>
                    <div className="p-4 sm:p-6 lg:p-8">{adminStatus && <p role="status" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">{adminStatus}</p>}{children}</div>
                </main>
            </div>
        </div>
    );
}
