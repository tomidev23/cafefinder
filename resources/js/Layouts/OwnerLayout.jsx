import { useEffect, useRef, useState } from 'react';
import {
    Menu,
    MenuButton,
    MenuItem,
    MenuItems,
    Popover,
    PopoverButton,
    PopoverPanel,
} from '@headlessui/react';
import { Link, usePage } from '@inertiajs/react';
import {
    Bell,
    ExternalLink,
    LogOut,
    Menu as MenuIcon,
    Monitor,
    Search,
    Store,
    UserRound,
    X,
} from 'lucide-react';
import { useFrontendData } from '@/utils/frontendData';
import ThemeSwitcher from '@/Components/ThemeSwitcher';
import { ownerNavigationGroups } from '@/Components/Owner/OwnerSidebar';

const initialsFor = (name = '') =>
    name
        .split(' ')
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0])
        .join('')
        .toUpperCase() || 'CF';

function scrollToSection(id) {
    const section = document.getElementById(id);

    if (!section) {
        return;
    }

    section.scrollIntoView({ behavior: 'smooth', block: 'start' });
    window.history.replaceState(null, '', `#${id}`);
}

function openDashboardTarget(target) {
    if (target.routeName) {
        window.location.assign(route(target.routeName));
        return;
    }

    const currentView =
        new URLSearchParams(window.location.search).get('view') ?? 'bi';
    const targetView = target.view ?? 'bi';

    if (currentView === targetView) {
        if (target.id && document.getElementById(target.id)) {
            scrollToSection(target.id);
        } else {
            window.scrollTo({ top: 0, behavior: 'smooth' });
        }

        return;
    }

    const url = new URL('/dashboard/owner', window.location.origin);

    if (targetView !== 'bi') {
        url.searchParams.set('view', targetView);
    }

    if (targetView === 'bi' && target.id) {
        url.hash = target.id;
    }

    window.location.assign(url.toString());
}

function DashboardSearch({
    className = '',
    dashboardTargets = [],
    onNavigate,
    inputId = 'owner-dashboard-search',
}) {
    const [query, setQuery] = useState('');
    const [isOpen, setIsOpen] = useState(false);

    const normalizedQuery = query.trim().toLowerCase();
    const results = normalizedQuery
        ? dashboardTargets.filter((target) =>
              [target.label, target.hint, ...(target.keywords ?? [])]
                  .join(' ')
                  .toLowerCase()
                  .includes(normalizedQuery),
          )
        : [];

    const chooseTarget = (target) => {
        setIsOpen(false);
        setQuery('');
        onNavigate?.(target);
    };

    return (
        <div
            className={`relative ${className}`}
            onBlur={(event) => {
                if (!event.currentTarget.contains(event.relatedTarget)) {
                    setIsOpen(false);
                }
            }}
        >
            <form
                role="search"
                onSubmit={(event) => {
                    event.preventDefault();

                    if (results[0]) {
                        chooseTarget(results[0]);
                    }
                }}
                className="relative"
            >
                <label htmlFor={inputId} className="sr-only">
                    Cari bagian di dashboard pemilik
                </label>
                <Search
                    aria-hidden="true"
                    className="pointer-events-none absolute left-3.5 top-1/2 h-4 w-4 -translate-y-1/2 text-[#6F6A78]"
                />
                <input
                    id={inputId}
                    type="search"
                    value={query}
                    onChange={(event) => {
                        setQuery(event.target.value);
                        setIsOpen(true);
                    }}
                    onFocus={() => setIsOpen(true)}
                    onKeyDown={(event) => {
                        if (event.key === 'Escape') {
                            setIsOpen(false);
                        }
                    }}
                    placeholder="Cari bagian dashboard..."
                    autoComplete="off"
                    className="h-9 w-full rounded-xl border border-[#E4E7F1] bg-[#F6F8FE] pl-10 pr-3.5 text-[12.5px] text-[#292632] placeholder:text-[#6F6A78] focus:border-[#B9A18B] focus:bg-white focus:outline-none focus:ring-2 focus:ring-[#8D4B00]/15"
                />
            </form>

            {isOpen && normalizedQuery && (
                <div
                    id={`${inputId}-results`}
                    className="absolute left-0 right-0 top-full z-50 mt-2 overflow-hidden rounded-2xl border border-[#E7E8F0] bg-white shadow-xl shadow-[#20263A]/10"
                >
                    <p className="px-3.5 pb-1.5 pt-3 text-[10px] font-semibold uppercase tracking-[0.16em] text-[#6F6A78]">
                        Buka bagian
                    </p>

                    {results.length > 0 ? (
                        <ul className="pb-1.5">
                            {results.map((target) => (
                                <li key={target.key ?? target.id ?? target.label}>
                                    <button
                                        type="button"
                                        onMouseDown={(event) =>
                                            event.preventDefault()
                                        }
                                        onClick={() => chooseTarget(target)}
                                        className="flex w-full items-start justify-between gap-3 px-3.5 py-2.5 text-left transition hover:bg-[#F7F8FD] focus:bg-[#F7F8FD] focus:outline-none"
                                    >
                                        <span>
                                            <span className="block text-[13px] font-semibold text-[#292632]">
                                                {target.label}
                                            </span>
                                            <span className="mt-0.5 block text-[11px] text-[#6F6A78]">
                                                {target.hint}
                                            </span>
                                        </span>
                                        <Search
                                            aria-hidden="true"
                                            className="mt-1 h-3.5 w-3.5 shrink-0 text-[#B1ACB8]"
                                        />
                                    </button>
                                </li>
                            ))}
                        </ul>
                    ) : (
                        <p className="px-3.5 pb-3.5 pt-1 text-[12px] leading-5 text-[#77727E]">
                            Tidak ada bagian yang cocok dengan “{query.trim()}”.
                            Coba cari “ulasan”, “perangkat”, atau “shift”.
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}

function OwnerFooter() {
    return (
        <footer className="border-t border-[var(--cf-border)] bg-[var(--cf-surface-muted)] dark:border-stone-800 dark:bg-stone-900">
            <div className="w-full px-4 py-8 sm:px-6 lg:px-8 xl:px-10">
                <div className="flex flex-col gap-6 md:flex-row md:items-center md:justify-between">
                    <div>
                        <div className="flex items-center gap-2.5">
                            <img
                                src="/img/logo/logoamber.svg"
                                alt=""
                                className="h-6 w-6"
                            />
                            <span className="text-[17px] font-bold tracking-[-0.03em] text-[#56311F] dark:text-amber-200">
                                CafeFinder
                            </span>
                            <span className="rounded-full bg-[#8D4B00]/10 px-2 py-0.5 text-[10px] font-semibold text-[#8D4B00] ring-1 ring-inset ring-[#8D4B00]/20">
                                Portal Pemilik
                            </span>
                        </div>
                        <p className="mt-2 text-[12.5px] leading-relaxed text-[#4B4653] dark:text-stone-300">
                            Portal operasional kafe, kasir POS, dan analisis bisnis.
                        </p>
                    </div>

                    <div className="flex flex-wrap items-center gap-x-6 gap-y-2 text-[12.5px] text-[#4B4653] dark:text-stone-300">
                        <Link
                            href={route('pos')}
                            className="inline-flex items-center gap-1.5 font-medium text-[#8D4B00] transition hover:text-[#56311F] hover:underline"
                        >
                            <Monitor className="h-3.5 w-3.5" />
                            Terminal Kasir POS
                        </Link>
                        <Link
                            href={route('profile.edit')}
                            className="transition hover:text-[#231F2B] hover:underline dark:hover:text-white"
                        >
                            Pengaturan Akun
                        </Link>
                        <a
                            href="/"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="inline-flex items-center gap-1 transition hover:text-[#231F2B] hover:underline dark:hover:text-white"
                        >
                            Tampilan Web Publik
                            <ExternalLink className="h-3 w-3 text-[#6F6A78] dark:text-stone-400" />
                        </a>
                    </div>
                </div>

                <div className="mt-6 border-t border-[var(--cf-border)] pt-4 text-[11.5px] text-[var(--cf-text-secondary)] dark:border-stone-800 dark:text-stone-400">
                    © {new Date().getFullYear()} CafeFinder. Hak cipta dilindungi.
                </div>
            </div>
        </footer>
    );
}

export default function OwnerLayout({ children }) {
    const { dashboardTargets = [], cafeProfile = null } = useFrontendData('ownerDashboard');
    const navigationSearchTargets = dashboardTargets.length > 0
        ? dashboardTargets
        : ownerNavigationGroups.flatMap((group) => group.items
            .filter((item) => item.view || item.routeName)
            .map((item) => ({
            key: item.routeName ?? item.view ?? item.action,
            view: item.view,
            routeName: item.routeName,
            label: item.label,
            hint: group.label,
            keywords: [group.label, item.label],
        })));
    const page = usePage();
    const { auth } = page.props;
    const user = auth?.user;
    const [mobileNavigationOpen, setMobileNavigationOpen] = useState(false);
    const mobileNavigationToggle = useRef(null);
    const currentPath = page.url.split(/[?#]/, 1)[0];

    const isRouteActive = (routeName) => {
        if (!routeName) {
            return false;
        }

        return currentPath === new URL(route(routeName), 'http://localhost').pathname;
    };

    const isViewActive = (view) => {
        if (typeof window === 'undefined') {
            return view === 'bi';
        }

        return (new URLSearchParams(window.location.search).get('view') ?? 'bi') === view;
    };

    const openMobileTarget = (item) => {
        setMobileNavigationOpen(false);

        if (item.action === 'orders') {
            openDashboardTarget({ view: 'bi', id: 'orders' });
            return;
        }

        openDashboardTarget(item);
    };

    useEffect(() => {
        if (!mobileNavigationOpen) {
            return undefined;
        }

        const closeOnEscape = (event) => {
            if (event.key === 'Escape') {
                setMobileNavigationOpen(false);
                window.requestAnimationFrame(() => mobileNavigationToggle.current?.focus());
            }
        };

        window.addEventListener('keydown', closeOnEscape);

        return () => window.removeEventListener('keydown', closeOnEscape);
    }, [mobileNavigationOpen]);

    return (
        <div
            className="owner-dashboard flex min-h-screen flex-col bg-[var(--cf-background)] text-[var(--cf-text-primary)] antialiased selection:bg-[#8D4B00] selection:text-white transition-colors duration-200 dark:bg-stone-950 dark:text-stone-100"
            style={{
                fontFamily:
                    "'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif",
            }}
        >
         <header className="sticky top-0 z-40 min-h-19 border-b border-[var(--cf-border)] bg-[var(--cf-surface)]/95 backdrop-blur-md">
    <div className="flex min-w-0 min-h-19 items-center gap-2 px-3 sm:gap-3 sm:px-6 lg:gap-4 lg:px-8 xl:px-9 max-[360px]:flex-wrap max-[360px]:gap-y-2">
                    <Link
                        href="/dashboard/owner"
                        className="flex shrink-0 items-center gap-2.5 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00] focus-visible:ring-offset-2"
                    >
                        <img
                            src="/img/logo/logoamber.svg"
                            alt=""
                            className="h-8 w-8"
                        />
                        <div className="flex items-center gap-2">
                            <span className="text-[19px] font-bold tracking-[-0.035em] text-[#56311F]">
                                CafeFinder
                            </span>
                            <span className="hidden items-center rounded-full bg-[#8D4B00]/10 px-2 py-0.5 text-[10.5px] font-bold uppercase tracking-wider text-[#8D4B00] ring-1 ring-inset ring-[#8D4B00]/20 sm:inline-flex">
                                Portal Pemilik
                            </span>
                        </div>
                    </Link>

                    <div className="hidden items-center gap-2 rounded-lg border border-[#E7E8F0] bg-[#F9FAFC] px-2.5 py-1.5 xl:flex">
                        <Store className="h-3.5 w-3.5 text-[#8D4B00]" />
                        <span className="text-[12px] font-medium text-[#373240]">
                            {cafeProfile?.name || 'Profil kafe belum diatur'}
                            <span className="text-[#A29DAE]"> · </span>
                            <span className="text-[#6F6A78]">
                                {cafeProfile?.area || 'Area belum diatur'}
                            </span>
                        </span>
                    </div>

                    <DashboardSearch
                        className="hidden w-55 shrink-0 xl:block xl:w-70"
                        dashboardTargets={navigationSearchTargets}
                        onNavigate={openDashboardTarget}
                    />

                    <div className="ml-auto flex shrink-0 items-center gap-1.5 sm:gap-2.5">
                        <ThemeSwitcher
                            variant="dropdown"
                            className="hidden shrink-0 sm:block"
                        />

                        <Link
                            href={route('pos')}
                            className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-[#56311F] p-0 text-[12.5px] font-semibold text-white shadow-sm transition hover:bg-[#432516] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00] sm:h-auto sm:w-auto sm:gap-1.5 sm:px-3 sm:py-2"
                            title="Buka Terminal Kasir POS"
                        >
                            <Monitor className="h-4 w-4" />
                            <span className="sr-only sm:not-sr-only">Terminal POS</span>
                        </Link>

                        <a
                            href="/"
                            target="_blank"
                            rel="noopener noreferrer"
                            className="hidden items-center gap-1.5 rounded-lg border border-[#E8E9F1] bg-white px-2.5 py-2 text-[12.5px] font-medium text-[#4B4653] transition hover:bg-[#F7F8FD] hover:text-[#231F2B] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00] xl:inline-flex"
                            title="Lihat Tampilan Web Kafe Publik"
                        >
                            <ExternalLink className="h-3.5 w-3.5 text-[#6F6A78]" />
                            <span>Web Publik</span>
                        </a>

                        <Popover className="relative hidden shrink-0 sm:block">
                            <PopoverButton
                                aria-label="Notifikasi"
                                className="relative inline-flex h-9 w-9 items-center justify-center rounded-full border border-[#E8E9F1] bg-white text-[#4B4653] transition hover:bg-[#F7F8FD] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00]"
                            >
                                <Bell aria-hidden="true" className="h-4 w-4" />
                            </PopoverButton>
                            <PopoverPanel className="absolute right-0 z-50 mt-2 w-[320px] overflow-hidden rounded-2xl border border-[#E7E8F0] bg-white shadow-xl shadow-[#20263A]/10">
                                <div className="px-4 py-3">
                                    <p className="text-sm font-semibold text-[#231F2B]">
                                        Notifikasi
                                    </p>
                                    <p className="mt-1 text-[11px] leading-4 text-[#6F6A78]">
                                        Belum ada notifikasi tersimpan untuk gerai ini.
                                    </p>
                                </div>
                            </PopoverPanel>
                        </Popover>

                        {user ? (
                            <Menu as="div" className="relative shrink-0">
                                <MenuButton
                                    aria-label="Buka menu akun"
                                    className="inline-flex h-9 w-9 items-center justify-center rounded-full bg-[#56311F] text-[11px] font-bold text-white shadow-sm transition hover:bg-[#452716] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00] focus-visible:ring-offset-2"
                                >
                                    {initialsFor(user.name)}
                                </MenuButton>
                                <MenuItems className="absolute right-0 z-50 mt-2 w-60 overflow-hidden rounded-2xl border border-[#E7E8F0] bg-white shadow-xl shadow-[#20263A]/10 focus:outline-none">
                                    <div className="border-b border-[#F0F0F5] px-4 py-3">
                                        <p className="truncate text-sm font-semibold text-[#231F2B]">
                                            {user.name}
                                        </p>
                                        <p className="mt-0.5 truncate text-[11px] text-[#6F6A78]">
                                            {user.email}
                                        </p>
                                    </div>
                                    <div className="p-1.5">
                                        <MenuItem>
                                            <Link
                                                href={route('profile.edit')}
                                                className="flex items-center gap-2.5 rounded-lg px-3 py-2 text-[13px] font-medium text-[#44404C] transition data-focus:bg-[#F5F6FB]"
                                            >
                                                <UserRound
                                                    aria-hidden="true"
                                                    className="h-4 w-4 text-[#6F6A78]"
                                                />
                                                Pengaturan profil
                                            </Link>
                                        </MenuItem>
                                        <MenuItem>
                                            <a
                                                href="/"
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="flex items-center gap-2.5 rounded-lg px-3 py-2 text-[13px] font-medium text-[#44404C] transition data-focus:bg-[#F5F6FB]"
                                            >
                                                <ExternalLink
                                                    aria-hidden="true"
                                                    className="h-4 w-4 text-[#6F6A78]"
                                                />
                                                Lihat web publik
                                            </a>
                                        </MenuItem>
                                        <MenuItem>
                                            <Link
                                                href={route('logout')}
                                                method="post"
                                                as="button"
                                                className="flex w-full items-center gap-2.5 rounded-lg px-3 py-2 text-left text-[13px] font-medium text-[#B42318] transition data-focus:bg-[#FFF3F1]"
                                            >
                                                <LogOut
                                                    aria-hidden="true"
                                                    className="h-4 w-4"
                                                />
                                                Keluar
                                            </Link>
                                        </MenuItem>
                                    </div>
                                </MenuItems>
                            </Menu>
                        ) : (
                            <Link
                                href={route('login')}
                                className="inline-flex h-10 shrink-0 items-center justify-center rounded-lg bg-[#8D4B00] px-4 text-[13px] font-semibold text-white transition hover:bg-[#733D00] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00] focus-visible:ring-offset-2"
                            >
                                Masuk
                            </Link>
                        )}

                        <button
                            type="button"
                            ref={mobileNavigationToggle}
                            onClick={() =>
                                setMobileNavigationOpen((isOpen) => !isOpen)
                            }
                            aria-label={
                                mobileNavigationOpen
                                    ? 'Tutup navigasi pemilik'
                                    : 'Buka navigasi pemilik'
                            }
                            aria-expanded={mobileNavigationOpen}
                            aria-controls="owner-mobile-navigation"
                            className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full border border-[#E8E9F1] bg-white text-[#4B4653] transition hover:bg-[#F7F8FD] focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00] md:hidden"
                        >
                            {mobileNavigationOpen ? (
                                <X aria-hidden="true" className="h-4 w-4" />
                            ) : (
                                <MenuIcon aria-hidden="true" className="h-4 w-4" />
                            )}
                        </button>
                    </div>
                </div>

                {mobileNavigationOpen && (
                    <div
                        id="owner-mobile-navigation"
                        className="border-t border-[#ECECF3] bg-white px-4 py-4 md:hidden"
                    >
                        <div className="mb-3 flex items-center gap-2 rounded-lg border border-[#E7E8F0] bg-[#F9FAFC] px-3 py-2">
                            <Store className="h-4 w-4 text-[#8D4B00]" />
                            <span className="text-[12.5px] font-semibold text-[#373240]">
                                {cafeProfile?.name || 'Profil kafe belum diatur'}
                                {' · '}
                                {cafeProfile?.area || 'Area belum diatur'}
                            </span>
                        </div>

                        <DashboardSearch
                            className="w-full"
                            dashboardTargets={navigationSearchTargets}
                            inputId="owner-mobile-dashboard-search"
                            onNavigate={(target) => {
                                setMobileNavigationOpen(false);
                                openDashboardTarget(target);
                            }}
                        />

                        <div className="mt-3 max-h-[60vh] space-y-3 overflow-y-auto pr-1">
                            {ownerNavigationGroups.map((group) => (
                                <section key={group.label} aria-label={group.label}>
                                    <h2 className="mb-1.5 text-[10px] font-bold uppercase tracking-wider text-[var(--cf-text-secondary)]">
                                        {group.label}
                                    </h2>
                                    <nav aria-label={group.label} className="grid grid-cols-2 gap-1.5">
                                        {group.items.map((item) => {
                                            const Icon = item.icon;
                                            const isActive = item.view
                                                ? isViewActive(item.view)
                                                : isRouteActive(item.routeName);
                                            const className = `flex min-h-10 min-w-0 items-center gap-2 rounded-lg border px-2.5 py-2 text-left text-[12px] font-medium transition focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)] ${isActive ? 'border-[#D6B99F] bg-[#F7EDE4] text-[var(--cf-brand-primary)]' : 'border-[var(--cf-border)] bg-[var(--cf-surface)] text-[var(--cf-text-secondary)] hover:bg-[var(--cf-surface-muted)]'}`;

                                            if (item.routeName) {
                                                return (
                                                    <Link
                                                        key={item.label}
                                                        href={route(item.routeName)}
                                                        onClick={() => setMobileNavigationOpen(false)}
                                                        aria-current={isActive ? 'page' : undefined}
                                                        className={className}
                                                    >
                                                        <Icon aria-hidden="true" className="h-4 w-4 shrink-0" />
                                                        <span className="min-w-0 break-words">{item.label}</span>
                                                    </Link>
                                                );
                                            }

                                            return (
                                                <button
                                                    key={item.label}
                                                    type="button"
                                                    onClick={() => openMobileTarget(item)}
                                                    aria-current={isActive ? 'page' : undefined}
                                                    className={className}
                                                >
                                                    <Icon aria-hidden="true" className="h-4 w-4 shrink-0" />
                                                    <span className="min-w-0 break-words">{item.label}</span>
                                                </button>
                                            );
                                        })}
                                    </nav>
                                </section>
                            ))}
                        </div>

                        <div className="mt-4 flex items-center justify-between gap-2 border-t border-[#F0F0F5] pt-3">
                            <a
                                href="/"
                                target="_blank"
                                rel="noopener noreferrer"
                                className="inline-flex min-h-10 flex-1 items-center justify-center gap-1.5 rounded-lg border border-[var(--cf-border)] bg-[var(--cf-surface)] px-3 py-2 text-[12px] font-semibold text-[var(--cf-text-secondary)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--cf-focus-ring)]"
                            >
                                <ExternalLink className="h-3.5 w-3.5" />
                                Lihat Web Publik
                            </a>
                        </div>
                    </div>
                )}
            </header>

            <main className="w-full flex-1 px-4 pb-12 pt-5 sm:px-6 lg:px-8 xl:px-10">
                {children}
            </main>

            <OwnerFooter />
        </div>
    );
}
