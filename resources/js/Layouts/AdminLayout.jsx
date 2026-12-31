import { useEffect, useRef, useState } from 'react';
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
        title: 'Ikhtisar platform',
        items: [
            { label: 'Ikhtisar', icon: LayoutDashboard, route: 'admin.index', href: '/admin', enabled: true },
        ],
    },
    {
        title: 'Manajemen platform',
        items: [
            { label: 'Pengguna', icon: Users, route: 'admin.users.index', href: '/admin/users', enabled: true },
            { label: 'Gerai', icon: Building2, route: 'admin.cafes.index', href: '/admin/cafes', enabled: true },
        ],
    },
    {
        title: 'Operasional',
        items: [
            { label: 'Transaksi gerai', icon: ClipboardList, route: 'admin.transactions.index', href: '/admin/transactions', enabled: true },
            { label: 'Sesi POS', icon: Wallet, route: 'admin.pos-sessions.index', href: '/admin/pos-sessions', enabled: true },
            { label: 'Reservasi', icon: CalendarDays, route: 'admin.reservations.index', href: '/admin/reservations', enabled: true },
            { label: 'Ulasan', icon: FileText, route: 'admin.reviews.index', href: '/admin/reviews', enabled: true },
            { label: 'Laporan platform', icon: ChartNoAxesCombined, route: 'admin.reports.index', href: '/admin/reports', enabled: true },
        ],
    },
    {
        title: 'Monetisasi',
        items: [
            { label: 'Ikhtisar monetisasi', icon: ChartNoAxesCombined, route: 'admin.monetization.index', href: '/admin/monetization', enabled: true },
            { label: 'Langganan', icon: BadgeDollarSign, route: 'admin.monetization.subscriptions.index', href: '/admin/monetization/subscriptions', enabled: true },
            { label: 'Paket dan harga', icon: BadgeDollarSign, route: 'admin.monetization.plans.index', href: '/admin/monetization/plans', enabled: true },
            { label: 'Rekening subscription', icon: Wallet, route: 'admin.monetization.manual-payments.accounts.index', href: '/admin/monetization/manual-payments/accounts', enabled: true },
            { label: 'Verifikasi transfer manual', icon: ShieldCheck, route: 'admin.monetization.manual-payments.index', href: '/admin/monetization/manual-payments', enabled: null },
            { label: 'Invoice langganan', icon: ClipboardList, route: 'admin.monetization.invoices.index', href: '/admin/monetization/invoices', enabled: true },
            { label: 'Pembayaran langganan', icon: Wallet, route: 'admin.monetization.payments.index', href: '/admin/monetization/payments', enabled: true },
            { label: 'Rekonsiliasi pembayaran', icon: Activity, route: 'admin.monetization.reconciliation.index', href: '/admin/monetization/reconciliation', enabled: true },
        ],
    },
    {
        title: 'Keamanan dan sistem',
        items: [
            { label: 'Log audit', icon: Activity, route: 'admin.audit.index', href: '/admin/audit-logs', enabled: true },
            { label: 'Konfigurasi platform', icon: Settings, route: 'admin.settings.index', href: '/admin/settings', enabled: true },
        ],
    },
];

function Navigation({ pathname, onNavigate, manualPaymentsEnabled }) {
    return navigationGroups.map((group) => (
        <div key={group.title} className="mb-5">
            <h2 className="mb-2 px-3 text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--cf-text-secondary)]">{group.title}</h2>
            <div className="space-y-1">
                {group.items.map(({ label, icon: Icon, route: routeName, href, enabled, phase }) => {
                    const isManualPaymentQueue = routeName === 'admin.monetization.manual-payments.index';
                    const isEnabled = isManualPaymentQueue ? manualPaymentsEnabled : enabled;
                    const active = isEnabled && (pathname === href || (href !== '/admin' && pathname.startsWith(`${href}/`)));
                    const className = `cf-focus-visible flex min-h-10 items-center gap-3 rounded-xl px-3 text-[13px] font-semibold transition ${active ? 'bg-[var(--cf-surface-muted)] text-[var(--cf-brand-text)]' : isEnabled ? 'text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] hover:text-[var(--cf-text-primary)]' : 'cursor-not-allowed text-stone-400 dark:text-stone-600'}`;

                    if (!isEnabled) {
                        const unavailableLabel = isManualPaymentQueue ? 'Nonaktif' : phase ?? 'Segera';

                        return <span key={label} aria-disabled="true" title="Fitur pembayaran manual belum aktif" className={className}><Icon aria-hidden="true" className="h-4 w-4 shrink-0" /><span className="flex-1">{label}</span><span className="text-[10px]">{unavailableLabel}</span></span>;
                    }

                    return <Link key={label} href={route(routeName)} onClick={onNavigate} aria-current={active ? 'page' : undefined} className={className}><Icon aria-hidden="true" className="h-4 w-4 shrink-0" /><span className="flex-1">{label}</span>{active && <ChevronRight aria-hidden="true" className="h-3.5 w-3.5" />}</Link>;
                })}
            </div>
        </div>
    ));
}

function Brand() {
    return <Link href={route('admin.index')} className="cf-focus-visible flex items-center gap-3 rounded-xl px-3 py-2">
        <span className="rounded-xl bg-[var(--cf-brand-primary)] p-2.5 text-white"><ShieldCheck aria-hidden="true" className="h-5 w-5" /></span>
        <span><span className="block text-sm font-extrabold tracking-tight">CafeFinder</span><span className="text-[11px] text-[var(--cf-text-secondary)]">Administrasi platform</span></span>
    </Link>;
}

export default function AdminLayout({ children, title = 'Super Admin' }) {
    const { props, url } = usePage();
    const { auth, subscriptionBilling } = props;
    const [mobileNavigationOpen, setMobileNavigationOpen] = useState(false);
    const mobileNavigationButton = useRef(null);
    const mobileNavigation = useRef(null);
    const pathname = (url ?? '/admin').split('?')[0];
    const name = auth?.user?.name ?? 'Administrator';
    const adminStatus = props.flash?.adminStatus;
    const initials = name.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase();

    useEffect(() => {
        if (!mobileNavigationOpen) {
            return undefined;
        }

        const firstLink = mobileNavigation.current?.querySelector('a');
        firstLink?.focus({ preventScroll: true });

        const closeOnEscape = (event) => {
            if (event.key === 'Escape') {
                setMobileNavigationOpen(false);
                mobileNavigationButton.current?.focus({ preventScroll: true });
            }
        };

        window.addEventListener('keydown', closeOnEscape);

        return () => window.removeEventListener('keydown', closeOnEscape);
    }, [mobileNavigationOpen]);

    const closeMobileNavigation = () => {
        setMobileNavigationOpen(false);
        mobileNavigationButton.current?.focus({ preventScroll: true });
    };

    return (
        <div className="min-h-screen bg-[var(--cf-background)] text-[var(--cf-text-primary)]">
            <Head title={title} />
            <div className="mx-auto flex min-h-screen max-w-[1680px]">
                <aside aria-label="Navigasi Super Admin" className="sticky top-0 hidden h-screen w-[260px] shrink-0 flex-col border-r border-[var(--cf-border)] bg-[var(--cf-surface)] px-4 py-6 lg:flex">
                    <Brand />
                    <nav className="mt-8 flex-1 overflow-y-auto pr-1"><Navigation pathname={pathname} manualPaymentsEnabled={subscriptionBilling?.manualPaymentsEnabled === true} /></nav>
                    <div className="mt-4 rounded-2xl border border-[var(--cf-border)] bg-[var(--cf-surface-muted)] p-3.5">
                        <p className="text-xs font-bold">Ruang platform</p>
                        <p className="mt-1 text-[11px] leading-5 text-[var(--cf-text-secondary)]">Akses administratif terpisah dari operasional gerai dan POS.</p>
                    </div>
                </aside>

                <main className="min-w-0 flex-1">
                    <header className="sticky top-0 z-30 border-b border-[var(--cf-border)] bg-[var(--cf-surface)]/95 px-3 py-3 backdrop-blur sm:px-7">
                        <div className="flex min-w-0 min-h-11 items-center justify-between gap-2 sm:gap-3">
                            <div className="flex min-w-0 flex-1 items-center gap-2 sm:gap-3">
                                <button ref={mobileNavigationButton} type="button" onClick={() => mobileNavigationOpen ? closeMobileNavigation() : setMobileNavigationOpen(true)} aria-expanded={mobileNavigationOpen} aria-controls="admin-mobile-navigation" aria-label={mobileNavigationOpen ? 'Tutup navigasi' : 'Buka navigasi'} className="cf-focus-visible inline-flex h-10 w-10 items-center justify-center rounded-xl border border-[var(--cf-border)] text-[var(--cf-text-secondary)] lg:hidden">
                                    {mobileNavigationOpen ? <X aria-hidden="true" className="h-4 w-4" /> : <Menu aria-hidden="true" className="h-4 w-4" />}
                                </button>
                                <div className="min-w-0 flex-1"><p className="text-[10px] font-bold uppercase tracking-[0.17em] text-[var(--cf-brand-secondary)]">CafeFinder · Super Admin</p><h1 className="mt-0.5 truncate text-base font-bold sm:text-lg">{title}</h1></div>
                            </div>
                            <div className="flex items-center gap-1.5 sm:gap-3">
                                <div className="hidden text-right sm:block"><p className="max-w-48 truncate text-sm font-semibold">{name}</p><p className="text-[11px] text-[var(--cf-text-secondary)]">Administrator platform</p></div>
                                <Link href={route('admin.two-factor.security')} aria-label="Pengaturan keamanan akun" title="Keamanan akun" className="cf-focus-visible hidden h-10 w-10 items-center justify-center rounded-xl border border-[var(--cf-border)] text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)] sm:inline-flex"><Settings aria-hidden="true" className="h-4 w-4" /></Link>
                                <span aria-hidden="true" className="flex h-9 w-9 items-center justify-center rounded-full bg-[var(--cf-brand-primary)] text-xs font-bold text-white">{initials}</span>
                                <Link href={route('admin.logout')} method="post" as="button" aria-label="Keluar" className="cf-focus-visible inline-flex h-10 items-center gap-1 rounded-xl border border-[var(--cf-border)] px-2 text-sm font-semibold text-[var(--cf-text-secondary)] transition hover:bg-[var(--cf-surface-muted)] sm:gap-2 sm:px-3"><LogOut aria-hidden="true" className="h-4 w-4" /><span className="hidden md:inline">Keluar</span></Link>
                            </div>
                        </div>
                        {mobileNavigationOpen && <nav ref={mobileNavigation} id="admin-mobile-navigation" aria-label="Navigasi Super Admin" className="mt-4 max-h-[70vh] overflow-y-auto border-t border-[var(--cf-border)] pt-4 lg:hidden"><Brand /><div className="mt-4"><Navigation pathname={pathname} manualPaymentsEnabled={subscriptionBilling?.manualPaymentsEnabled === true} onNavigate={closeMobileNavigation} /></div></nav>}
                    </header>
                    <div className="p-4 sm:p-6 lg:p-8">{adminStatus && <p role="status" className="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-900 dark:border-emerald-900 dark:bg-emerald-950/40 dark:text-emerald-200">{adminStatus}</p>}{children}</div>
                </main>
            </div>
        </div>
    );
}
