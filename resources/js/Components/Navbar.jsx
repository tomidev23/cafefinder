
import { useState, useEffect, useRef } from 'react';

import { Link, usePage } from '@inertiajs/react';

import {
    MapPin,
    Menu,
    Search,
    User,
    X,
    ChevronDown,
} from 'lucide-react';

import ThemeSwitcher from '@/Components/ThemeSwitcher';

const links = [
    { label: 'Eksplorasi', href: '#eksplorasi' },
    { label: 'Peringkat', href: '#peringkat' },
    { label: 'Peta', href: '#maps' },
    { label: 'Sorotan', href: '#promosi' },
    { label: 'Promosikan kafe', href: '/pricing' },
];

const cities = ['Batam Center'];

export default function Navbar() {
    const { props, url } = usePage();
    const { auth } = props || {};

    const [open, setOpen] = useState(false);
    const [city, setCity] = useState(cities[0]);
    const [cityDropdownOpen, setCityDropdownOpen] = useState(false);
    const menuToggleRef = useRef(null);

    const currentPath =
        url?.split('?')[0] ||
        (typeof window !== 'undefined'
            ? window.location.pathname
            : '/');

    const [activeHash, setActiveHash] = useState(() =>
        typeof window !== 'undefined'
            ? window.location.hash || '#eksplorasi'
            : '#eksplorasi'
    );

    useEffect(() => {
        if (!open) {
            return undefined;
        }

        const closeOnEscape = (event) => {
            if (event.key === 'Escape') {
                setOpen(false);
                menuToggleRef.current?.focus();
            }
        };

        window.addEventListener('keydown', closeOnEscape);

        return () => window.removeEventListener('keydown', closeOnEscape);
    }, [open]);

    // ==========================================
    // SCROLL SPY - DETEKSI SECTION AKTIF
    // ==========================================

    useEffect(() => {
        if (currentPath !== '/') return;

        const sectionIds = links
            .filter((link) => link.href.startsWith('#'))
            .map((link) => link.href.substring(1));

        const sections = sectionIds
            .map((id) => document.getElementById(id))
            .filter(Boolean);

        if (!sections.length) return;

        const updateActiveSection = () => {
            const activationPoint = 140;

            const currentSection = sections
                .filter(
                    (section) =>
                        section.getBoundingClientRect().top <=
                        activationPoint
                )
                .at(-1);

            if (currentSection) {
                setActiveHash(`#${currentSection.id}`);
            } else {
                setActiveHash(`#${sections[0].id}`);
            }
        };

        // Intersection Observer
        const observer = new IntersectionObserver(
            () => {
                updateActiveSection();
            },
            {
                root: null,
                rootMargin: '-140px 0px -50% 0px',
                threshold: 0,
            }
        );

        sections.forEach((section) => {
            observer.observe(section);
        });

        // Scroll listener sebagai fallback
        let ticking = false;

        const handleScroll = () => {
            if (!ticking) {
                window.requestAnimationFrame(() => {
                    updateActiveSection();
                    ticking = false;
                });

                ticking = true;
            }
        };

        window.addEventListener('scroll', handleScroll, {
            passive: true,
        });

        // Sinkronisasi ketika hash URL berubah
        const handleHashChange = () => {
            if (window.location.hash) {
                setActiveHash(window.location.hash);
            }
        };

        window.addEventListener('hashchange', handleHashChange);

        // Deteksi section saat pertama kali halaman dibuka
        updateActiveSection();

        return () => {
            observer.disconnect();

            window.removeEventListener('scroll', handleScroll);

            window.removeEventListener(
                'hashchange',
                handleHashChange
            );
        };
    }, [currentPath]);

    // ==========================================
    // NAVIGATION HANDLER
    // ==========================================

    const handleNavigation = (href) => {
        if (href.startsWith('#')) {
            setActiveHash(href);
        }

        setOpen(false);
        setCityDropdownOpen(false);
    };

    const getDestination = (href) => {
        if (href.startsWith('/')) {
            return href;
        }

        return currentPath === '/'
            ? href
            : `/${href}`;
    };

    const isLinkActive = (link) => {
        if (link.href.startsWith('/')) {
            return currentPath === link.href;
        }

        return (
            currentPath === '/' &&
            activeHash === link.href
        );
    };

    const getLinkClassName = (link, mobile = false) => {
        const isActive = isLinkActive(link);

        if (mobile) {
            return `cf-focus-visible block min-h-11 rounded-xl px-3.5 py-2.5 text-sm font-medium transition ${
                isActive
                    ? 'bg-amber-50 text-amber-950 font-semibold dark:bg-amber-950/60 dark:text-amber-300'
                    : 'text-stone-700 hover:bg-stone-100 dark:text-stone-300 dark:hover:bg-stone-800'
            }`;
        }

        return `cf-focus-visible rounded-full px-3.5 py-2 font-medium transition ${
            isActive
                ? 'bg-stone-900 text-white dark:bg-amber-700 dark:text-white'
                : 'text-stone-600 hover:bg-stone-100 hover:text-stone-950 dark:text-stone-300 dark:hover:bg-stone-800 dark:hover:text-stone-100'
        }`;
    };

    // ==========================================
    // RENDER NAVIGATION LINK
    // ==========================================

    const renderNavigationLink = (link, mobile = false) => {
        const destination = getDestination(link.href);

        const className = getLinkClassName(link, mobile);

        const handleClick = () => {
            handleNavigation(link.href);
        };

        if (destination.startsWith('/') && currentPath !== '/') {
            return (
                <Link
                    key={link.label}
                    href={destination}
                    onClick={handleClick}
                    className={className}
                >
                    {link.label}
                </Link>
            );
        }

        return (
            <a
                key={link.label}
                href={destination}
                onClick={handleClick}
                className={className}
            >
                {link.label}
            </a>
        );
    };

    // ==========================================
    // MAIN RENDER
    // ==========================================

    return (
        <header className="sticky top-0 z-50 w-full border-b border-stone-200/80 bg-[#FDFBF7]/98 shadow-sm shadow-stone-900/5 backdrop-blur-md supports-backdrop-filter:bg-[#FDFBF7]/92 dark:border-stone-800 dark:bg-stone-950/98 dark:supports-backdrop-filter:bg-stone-950/94">

            {/* Wrapper Full Width */}
            <div className="w-full px-4 py-3 sm:px-6 lg:px-10">

                <div className="flex min-w-0 items-center justify-between gap-2 sm:gap-3 lg:gap-4 max-[360px]:flex-wrap max-[360px]:gap-y-2">

                    {/* Logo & City Selector */}
                    <div className="flex items-center gap-3">

                        <Link
                            href="/"
                            className="cf-focus-visible flex min-w-0 items-center gap-2 rounded-full border border-stone-200 bg-white px-2.5 py-2 text-base font-bold tracking-tight text-stone-950 shadow-sm transition hover:border-stone-300 sm:px-3.5 sm:text-lg dark:border-stone-800 dark:bg-stone-900 dark:text-stone-100 dark:hover:border-stone-700"
                        >
                            <img
                                src="/img/logo/logoamber.svg"
                                alt="logo CafeFinder"
                                className="h-8 w-8 sm:h-10 sm:w-10"
                            />

                            <div>
                                <span className="cf-brand-text font-bold dark:text-[#E8D7C8]">
                                    Cafe
                                </span>
                                <span className="cf-brand-text dark:text-[#E8D7C8]">
                                    Finder
                                </span>
                            </div>
                        </Link>

        
                    </div>

                    {/* Navigation Links Desktop */}
                    <nav aria-label="Navigasi utama" className="hidden items-center gap-1 text-sm xl:flex">
                        {links.map((link) =>
                            renderNavigationLink(link)
                        )}
                    </nav>

                    {/* Theme Switcher & Auth */}
                    <div className="ml-auto flex shrink-0 items-center gap-1.5 sm:gap-2.5 max-[360px]:ml-auto">

                        {/* Theme Switcher */}
                        <ThemeSwitcher className="hidden sm:inline-flex" />

                        {/* Authentication */}
                        {auth?.user ? (
                            <Link
                                href={route('dashboard')}
                                className="cf-action-secondary cf-action-pill cf-focus-visible inline-flex min-h-11 items-center gap-2 px-4 py-2 text-sm font-semibold shadow-sm"
                            >
                                <User className="h-4 w-4" />

                                <span className="hidden sm:inline">
                                    Dashboard
                                </span>
                            </Link>
                        ) : (
                            <>
                                <Link
                                    href={route('register')}
                                    className="cf-action-secondary cf-focus-visible hidden min-h-10 items-center px-4 py-2 text-sm font-semibold sm:inline-flex"
                                >
                                    Daftar
                                </Link>
                                <Link
                                    href={route('login')}
                                    className="cf-action-primary cf-action-pill cf-focus-visible inline-flex min-h-10 items-center px-3 py-2 text-sm font-semibold sm:px-5"
                                >
                                    Masuk
                                </Link>
                            </>
                        )}

                        {/* Mobile Menu Toggle */}
                        <button
                            ref={menuToggleRef}
                            type="button"
                            className="cf-action-secondary cf-action-pill cf-focus-visible inline-flex h-11 w-11 items-center justify-center shadow-sm xl:hidden"
                            onClick={() => setOpen(!open)}
                            aria-label={open ? 'Tutup menu navigasi' : 'Buka menu navigasi'}
                            aria-expanded={open}
                            aria-controls={open ? 'public-mobile-menu' : undefined}
                        >
                            {open ? (
                                <X className="h-5 w-5" />
                            ) : (
                                <Menu className="h-5 w-5" />
                            )}
                        </button>
                    </div>

                </div>

                {/* City Chips Mobile */}
                <div className="mt-3 flex gap-2 overflow-x-auto pb-0.5 md:hidden scrollbar-none">

                    {cities.map((item) => (
                        <button
                            key={item}
                            type="button"
                            onClick={() => setCity(item)}
                            aria-pressed={city === item}
                            className={`cf-focus-visible inline-flex min-h-11 shrink-0 items-center whitespace-nowrap rounded-full border px-3 py-1.5 text-xs font-medium transition ${
                                city === item
                                    ? 'border-amber-900 bg-amber-900 text-white dark:border-amber-600 dark:bg-amber-700'
                                    : 'border-stone-200 bg-white text-stone-700 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-200'
                            }`}
                        >
                            {item}
                        </button>
                    ))}

                </div>
            </div>

            {/* Mobile Drawer Menu */}
            {open && (
                <div id="public-mobile-menu" className="border-t border-stone-200 bg-white px-4 py-4 shadow-lg xl:hidden dark:border-stone-800 dark:bg-stone-900">

                    {/* Mobile Search */}
                    <a
                        href={getDestination('#hero-cafe-search')}
                        onClick={() => handleNavigation('#hero-cafe-search')}
                        className="cf-action-secondary cf-focus-visible mb-3 flex min-h-11 items-center gap-2 px-3 py-2.5 text-sm"
                    >
                        <Search aria-hidden="true" className="h-4 w-4 shrink-0" />
                        Cari kafe
                    </a>

                    {/* Mobile Navigation */}
                    <nav aria-label="Navigasi seluler" className="space-y-1">
                        {links.map((link) =>
                            renderNavigationLink(link, true)
                        )}
                    </nav>

                    {!auth?.user && (
                        <Link
                            href={route('register')}
                            onClick={() => setOpen(false)}
                            className="cf-focus-visible mt-2 flex min-h-11 items-center rounded-xl px-3.5 py-2.5 text-sm font-semibold text-[#56311F] hover:bg-amber-50 dark:text-amber-300 dark:hover:bg-stone-800"
                        >
                            Buat akun
                        </Link>
                    )}

                    {/* Mobile Theme Switcher */}
                    <div className="mt-4 border-t border-stone-200 pt-3 dark:border-stone-800">

                        <p className="mb-2 text-[11px] font-semibold uppercase tracking-wider text-stone-500 dark:text-stone-400">
                            Pilihan Tema
                        </p>

                        <ThemeSwitcher variant="mobile" />
                    </div>

                </div>
            )}

        </header>
    );
}
