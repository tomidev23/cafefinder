import { useState, useEffect, useRef } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import LazyComponent from '@/Components/LazyComponent';
import {
    Coffee,
    Search,
    User,
    LogOut,
    Trophy,
} from 'lucide-react';

import { jsonRequest } from '@/utils/jsonRequest';

const loadOrdersView = () => import('./Visitor/Views/OrdersView');
const loadDiscoveryView = () => import('./Visitor/Views/DiscoveryView');
const loadLeaderboardView = () => import('./Visitor/Views/LeaderboardView');
const loadPromotedView = () => import('./Visitor/Views/PromotedView');
const loadCommunityView = () => import('./Visitor/Views/CommunityView');
const loadOrderModal = () => import('./Visitor/OrderModal');
const loadReservationModal = () => import('./Visitor/ReservationModal');
const loadVoucherModal = () => import('./Visitor/VoucherModal');
const loadBeansModal = () => import('./Visitor/BeansModal');
const loadSeatingModal = () => import('./Visitor/SeatingModal');
const loadCuppingModal = () => import('./Visitor/CuppingModal');

const snapshotFavoriteMutationVersions = (cafes, mutationVersions) => new Map(
    cafes.map((cafe) => {
        const id = String(cafe.id);

        return [id, mutationVersions.current.get(id) ?? 0];
    }),
);

const canApplyFavoriteResponse = (cafeId, versionSnapshot, pendingIds, mutationVersions) => {
    const id = String(cafeId);

    return !pendingIds.current.has(id)
        && (mutationVersions.current.get(id) ?? 0) === versionSnapshot.get(id);
};

function ModalLoadingFallback() {
    return (
        <div role="status" aria-live="polite" className="fixed inset-0 z-100 flex items-center justify-center bg-stone-950/45 p-4">
            <div className="rounded-xl bg-white px-5 py-3 text-sm font-medium text-stone-800 shadow-xl dark:bg-stone-900 dark:text-stone-100">
                Memuat formulir…
            </div>
        </div>
    );
}

function ModalErrorFallback({ onRetry, onClose, message }) {
    const alertRef = useRef(null);

    useEffect(() => {
        alertRef.current?.focus();
        alertRef.current?.scrollIntoView({ block: 'nearest' });
    }, []);

    return (
        <section
            ref={alertRef}
            role="alert"
            aria-labelledby="visitor-modal-load-error-title"
            tabIndex={-1}
            className="mx-auto my-6 w-full max-w-xl rounded-2xl border border-rose-200 bg-rose-50 p-5 text-rose-950 shadow-xs focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 dark:border-rose-900 dark:bg-rose-950/30 dark:text-rose-100"
        >
            <h2 id="visitor-modal-load-error-title" className="font-bold">Formulir belum dapat dibuka</h2>
            <p className="mt-2 text-sm">{message}</p>
            <div className="mt-4 flex flex-wrap justify-end gap-3">
                <button type="button" onClick={onClose} className="min-h-11 rounded-lg border border-rose-300 px-3 py-2 text-sm font-semibold text-rose-950 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 dark:border-rose-800 dark:text-rose-100">Tutup</button>
                <button type="button" onClick={onRetry} className="min-h-11 rounded-lg bg-amber-900 px-3 py-2 text-sm font-semibold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">Coba lagi</button>
                </div>
        </section>
    );
}

const readVisitorCafeSearchLocation = () => {
    if (typeof window === 'undefined') return null;

    const location = window.history.state?.visitorCafeSearchLocation;
    if (!location || typeof location !== 'object') return null;

    const latitude = Number(location.latitude);
    const longitude = Number(location.longitude);
    const radius = Number(location.radius);

    if (!Number.isFinite(latitude) || latitude < -90 || latitude > 90) return null;
    if (!Number.isFinite(longitude) || longitude < -180 || longitude > 180) return null;
    if (![1000, 3000, 5000, 10000].includes(radius)) return null;

    return { latitude, longitude, radius };
};

const updateVisitorHistory = (url, method = 'pushState', location = readVisitorCafeSearchLocation()) => {
    if (typeof window === 'undefined' || !window.history) return;

    const currentState = window.history.state;
    const state = currentState && typeof currentState === 'object' && !Array.isArray(currentState)
        ? currentState
        : {};

    window.history[method]({
        ...state,
        visitorCafeSearchLocation: location,
    }, '', url);
};

export default function VisitorDashboard({
    initialTab = 'orders',
    selectedCafeSlug = null,
    selectedCafe = null,
    selectedMenuItemId = null,
    visitorCafes = [],
    visitorFavoriteCafeIds = [],
    visitorStamps = [],
    visitorStats = { stampsCount: 0, pointsBalance: 0, visitedCafesCount: 0, ordersCount: 0 },
    latestVerifiedReview = null,
}) {
    const { auth } = usePage().props || {};
    const userName = auth?.user?.name || 'Pengunjung';
    const userInitials = userName.trim().split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase();

    const safeReview = latestVerifiedReview || null;
    const [activeTab, setActiveTab] = useState(initialTab);
    const [cafeSearch, setCafeSearch] = useState(() => typeof window === 'undefined'
        ? ''
        : new URLSearchParams(window.location.search).get('q') || '');
    const [submittedCafeSearch, setSubmittedCafeSearch] = useState(() => typeof window === 'undefined'
        ? ''
        : new URLSearchParams(window.location.search).get('q') || '');
    const [searchedCafes, setSearchedCafes] = useState(null);
    const [searchLoading, setSearchLoading] = useState(false);
    const [searchError, setSearchError] = useState('');
    const [searchRetryVersion, setSearchRetryVersion] = useState(0);
    const [searchFilters, setSearchFilters] = useState(() => {
        if (typeof window === 'undefined') return { open_now: true, available_table: false };
        const params = new URLSearchParams(window.location.search);
        return {
            open_now: params.get('open_now') !== '0',
            available_table: params.get('available_table') === '1',
            ...(readVisitorCafeSearchLocation() ? {
                from_lat: readVisitorCafeSearchLocation().latitude,
                from_lng: readVisitorCafeSearchLocation().longitude,
                radius: readVisitorCafeSearchLocation().radius,
            } : {}),
                ...(params.has('sort') ? { sort: params.get('sort') } : {}),
        };
    });
    const [searchPage, setSearchPage] = useState(1);
    const [requestedSearchPage, setRequestedSearchPage] = useState(() => typeof window === 'undefined'
        ? 1
        : Math.max(1, Number(new URLSearchParams(window.location.search).get('page')) || 1));
    const [searchHasMore, setSearchHasMore] = useState(false);
    const [searchLoadingMore, setSearchLoadingMore] = useState(false);
    const [searchLoadMoreError, setSearchLoadMoreError] = useState('');
    const cafeSearchController = useRef(null);
    const searchSequence = useRef(0);
    const handledCafeParam = useRef(null);

    const normalizeCafe = (c) => ({
            ...c,
            image: c.image || c.image_url || '/images/cafe-placeholder.svg',
            image_url: c.image_url || c.image || '/images/cafe-placeholder.svg',
            price: c.price || c.price_range || null,
            price_range: c.price_range || c.price || null,
            reviewsCount: c.reviewsCount ?? c.reviews_count ?? 0,
            lat: c.lat ?? c.latitude ?? null,
            lng: c.lng ?? c.longitude ?? null,
            statusLabel: c.statusLabel || (c.is_open || c.isOpen ? 'Buka Sekarang' : 'Tutup'),
            status: c.status || (c.is_open || c.isOpen ? 'Buka sekarang' : 'Tutup'),
            isOpen: c.isOpen ?? c.is_open ?? false,
            canOrderNow: c.canOrderNow ?? false,
            canReserve: c.canReserve ?? false,
            hasWfc: c.hasWfc ?? c.coworking ?? false,
            avgPrice: c.avgPrice || c.price_range || c.price || 'Harga belum tersedia',
            badge: c.badge || (c.is_open || c.isOpen ? 'Buka sekarang' : 'Kafe publik'),
            tags: c.tags || [
                c.coworking ? 'WFH Friendly' : null,
                (Number(c.wifi_speed) >= 100 || Number(c.wifi ?? c.wifi_rating) >= 4) ? 'WiFi Cepat' : null,
                c.long_table ? 'Long Table' : null,
                c.mushola ? 'Ada Mushola' : null,
                c.smoking ? 'Smoking Area' : null,
            ].filter(Boolean),
            distance: c.distance_formatted || (c.distance == null ? 'Jarak belum dihitung' : `${Math.round(c.distance)} m`),
        });
    const cafes = Array.isArray(visitorCafes) ? visitorCafes.map(normalizeCafe) : [];
    const normalizedSelectedCafe = selectedCafe ? normalizeCafe(selectedCafe) : null;
    const visibleCafes = Array.isArray(searchedCafes) ? searchedCafes : cafes;
    const cafeSearchParams = (page, query) => {
        const normalizedQuery = query.trim();
        const { sort, ...filters } = searchFilters;
        const validSelectedSort = sort === 'relevance' && !normalizedQuery ? 'rating' : sort;

        return {
            page,
            per_page: 20,
            ...(normalizedQuery ? { q: normalizedQuery } : {}),
            ...filters,
            ...(validSelectedSort ? { sort: validSelectedSort } : (normalizedQuery ? {} : { sort: 'rating' })),
        };
    };

    const findCafeByParam = (param) => {
        if (!param) return null;
        const normalized = String(param).toLowerCase();
        return [normalizedSelectedCafe, ...cafes].filter(Boolean).find(
            (c) => String(c.slug || '').toLowerCase() === normalized || String(c.id) === String(param)
        ) || null;
    };

    const [focusedCafe, setFocusedCafe] = useState(() => findCafeByParam(selectedCafeSlug));
    const [orderModalOpen, setOrderModalOpen] = useState(false);
    const [selectedOrderCafe, setSelectedOrderCafe] = useState(null);
    const [reservationModalOpen, setReservationModalOpen] = useState(false);
    const [selectedReservationCafe, setSelectedReservationCafe] = useState(null);
    const [loadedModals, setLoadedModals] = useState({});
    const lazyModalTriggerRefs = useRef({});
    const openLazyModal = (name, setOpen) => {
        const activeElement = document.activeElement;
        lazyModalTriggerRefs.current[name] = activeElement instanceof HTMLElement && activeElement !== document.body
            ? activeElement
            : null;
        setLoadedModals((current) => ({ ...current, [name]: true }));
        setOpen(true);
    };
    const restoreLazyModalFocus = (name) => {
        const trigger = lazyModalTriggerRefs.current[name];
        if (trigger?.isConnected) {
            window.requestAnimationFrame(() => trigger.focus());
        }
        lazyModalTriggerRefs.current[name] = null;
    };
    const closeFailedLazyModal = (name, setOpen) => {
        setOpen(false);
        setLoadedModals((current) => {
            const next = { ...current };
            delete next[name];

            return next;
        });

        restoreLazyModalFocus(name);
    };

    // Sync tab and selected cafe from URL search parameter if present
    useEffect(() => {
        if (typeof window !== 'undefined') {
            const params = new URLSearchParams(window.location.search);
            const tabParam = params.get('tab');
            if (tabParam && ['discovery', 'leaderboard', 'promoted', 'orders', 'community'].includes(tabParam)) {
                setActiveTab(tabParam);
            }

            const cafeParam = params.get('cafe') || selectedCafeSlug;
            const matched = findCafeByParam(cafeParam);
            if (matched && handledCafeParam.current !== String(cafeParam)) {
                handledCafeParam.current = String(cafeParam);
                setFocusedCafe(matched);
                setActiveTab('orders');
                if (matched.canOrderNow) {
                    setSelectedOrderCafe(matched);
                    openLazyModal('order', setOrderModalOpen);
                } else if (matched.canReserve) {
                    setSelectedReservationCafe(matched);
                    openLazyModal('reservation', setReservationModalOpen);
                }
            }
        }
    }, [selectedCafeSlug, selectedCafe]);

    useEffect(() => {
        cafeSearchController.current?.abort();
        const sequence = ++searchSequence.current;
        const query = submittedCafeSearch.trim();
        if (!['discovery', 'leaderboard'].includes(activeTab)) {
            setSearchedCafes(null);
            setSearchError('');
            setSearchLoading(false);
            setSearchLoadingMore(false);
            setSearchHasMore(false);

            return undefined;
        }

        const controller = new AbortController();
        cafeSearchController.current = controller;
        setSearchLoading(true);
        setSearchHasMore(false);
        setSearchedCafes(null);
        setSearchError('');
        setSearchLoadMoreError('');
        setSearchLoadingMore(false);
        const params = cafeSearchParams(requestedSearchPage, query);
        jsonRequest('api.v2.cafes.index', { params, signal: controller.signal })
            .then(async (result) => {
                if (controller.signal.aborted || sequence !== searchSequence.current) return;
                const cafes = (result.data ?? []).map(normalizeCafe);
                const favoriteVersionSnapshot = snapshotFavoriteMutationVersions(cafes, favoriteMutationVersions);
                let favoriteCafeIds = [];
                if (cafes.length > 0 && auth?.user?.role === 'visitor') {
                    const favoriteResponse = await jsonRequest('visitor.favorites.status', {
                        params: { cafe_ids: cafes.map((cafe) => cafe.id) },
                        signal: controller.signal,
                    });
                    favoriteCafeIds = favoriteResponse.favoriteCafeIds ?? [];
                }

                if (!controller.signal.aborted && sequence === searchSequence.current) {
                    setSearchedCafes(cafes);
                    setFavorites((current) => {
                        const next = { ...current };
                        cafes.forEach((cafe) => {
                            if (canApplyFavoriteResponse(cafe.id, favoriteVersionSnapshot, favoritePendingRef, favoriteMutationVersions)) {
                                next[cafe.id] = favoriteCafeIds.includes(Number(cafe.id));
                            }
                        });

                        return next;
                    });
                    setSearchPage(result.pagination?.current_page ?? requestedSearchPage);
                    setSearchHasMore(Boolean(result.pagination?.has_more));
                }
            })
            .catch((error) => {
                if (!controller.signal.aborted && sequence === searchSequence.current) {
                    const isNetworkError = error instanceof TypeError || /failed to fetch|networkerror|load failed/i.test(error.message || '');
                    setSearchError(isNetworkError
                        ? 'Pencarian cafe belum dapat dimuat. Periksa koneksi lalu coba lagi.'
                        : error.message || 'Pencarian cafe belum dapat dimuat.');
                    setSearchedCafes([]);
                }
            })
            .finally(() => {
                if (!controller.signal.aborted && sequence === searchSequence.current) setSearchLoading(false);
            });

        return () => controller.abort();
    }, [activeTab, auth?.user?.role, requestedSearchPage, searchFilters, searchRetryVersion, submittedCafeSearch]);

    const loadMoreSearchResults = async () => {
        if (!searchHasMore || searchLoadingMore || !['discovery', 'leaderboard'].includes(activeTab)) return;
        cafeSearchController.current?.abort();
        const controller = new AbortController();
        cafeSearchController.current = controller;
        const sequence = searchSequence.current;
        const nextPage = searchPage + 1;
        setSearchLoadingMore(true);
        setSearchLoadMoreError('');

        try {
            const result = await jsonRequest('api.v2.cafes.index', {
                params: cafeSearchParams(nextPage, submittedCafeSearch),
                signal: controller.signal,
            });
            if (controller.signal.aborted || sequence !== searchSequence.current) return;

            const cafes = (result.data ?? []).map(normalizeCafe);
            const favoriteVersionSnapshot = snapshotFavoriteMutationVersions(cafes, favoriteMutationVersions);
            let favoriteCafeIds = [];
            if (cafes.length > 0 && auth?.user?.role === 'visitor') {
                const favoriteResponse = await jsonRequest('visitor.favorites.status', {
                    params: { cafe_ids: cafes.map((cafe) => cafe.id) },
                    signal: controller.signal,
                });
                favoriteCafeIds = favoriteResponse.favoriteCafeIds ?? [];
            }
            if (controller.signal.aborted || sequence !== searchSequence.current) return;

            setSearchedCafes((current) => {
                const existingIds = new Set((current || []).map((cafe) => Number(cafe.id)));
                return [...(current || []), ...cafes.filter((cafe) => !existingIds.has(Number(cafe.id)))];
            });
            setFavorites((current) => {
                const next = { ...current };
                cafes.forEach((cafe) => {
                    if (canApplyFavoriteResponse(cafe.id, favoriteVersionSnapshot, favoritePendingRef, favoriteMutationVersions)) {
                        next[cafe.id] = favoriteCafeIds.includes(Number(cafe.id));
                    }
                });
                return next;
            });
            setSearchPage(result.pagination?.current_page ?? nextPage);
            setSearchHasMore(Boolean(result.pagination?.has_more));
            const url = new URL(window.location.href);
            url.searchParams.set('page', String(result.pagination?.current_page ?? nextPage));
            updateVisitorHistory(url);
        } catch (error) {
            if (!controller.signal.aborted && sequence === searchSequence.current) {
                setSearchLoadMoreError(error.message || 'Halaman berikutnya belum dapat dimuat.');
            }
        } finally {
            if (!controller.signal.aborted && sequence === searchSequence.current) setSearchLoadingMore(false);
        }
    };

    useEffect(() => {
        const syncFromHistory = () => {
            const params = new URLSearchParams(window.location.search);
            const tab = params.get('tab');
            if (tab && ['discovery', 'leaderboard', 'promoted', 'orders', 'community'].includes(tab)) {
                setActiveTab(tab);
            }
            const query = params.get('q') || '';
            setCafeSearch(query);
            setSubmittedCafeSearch(query);
            setRequestedSearchPage(Math.max(1, Number(params.get('page')) || 1));
            const urlSort = params.get('sort');
            const location = readVisitorCafeSearchLocation();
            setSearchFilters({
                open_now: params.get('open_now') !== '0',
                available_table: params.get('available_table') === '1',
                ...(location ? {
                    from_lat: location.latitude,
                    from_lng: location.longitude,
                    radius: location.radius,
                } : {}),
                ...(urlSort ? { sort: urlSort === 'relevance' && !query.trim() ? 'rating' : urlSort } : {}),
            });
        };

        window.addEventListener('popstate', syncFromHistory);
        return () => window.removeEventListener('popstate', syncFromHistory);
    }, []);

    const handleClearFocusedCafe = () => {
        setFocusedCafe(null);
        if (typeof window !== 'undefined' && window.history) {
            const url = new URL(window.location);
            url.searchParams.delete('cafe');
            updateVisitorHistory(url, 'replaceState');
        }
    };

    const changeTab = (tab) => {
        setActiveTab(tab);
        if (typeof window !== 'undefined' && window.history) {
            const url = new URL(window.location);
            url.searchParams.set('tab', tab);
            updateVisitorHistory(url);
        }
    };

    const submitCafeSearch = (event) => {
        event.preventDefault();
        const query = cafeSearch.trim();
        const searchTab = ['discovery', 'leaderboard'].includes(activeTab) ? activeTab : 'discovery';
        setSubmittedCafeSearch(query);
        setRequestedSearchPage(1);
        setSearchError('');
        if (query) {
            setActiveTab(searchTab);
        } else {
            setSearchedCafes(null);
            setSearchFilters((current) => current.sort === 'relevance' ? { ...current, sort: 'rating' } : current);
        }

        const url = new URL(window.location);
        if (query) url.searchParams.set('q', query);
        else url.searchParams.delete('q');
        url.searchParams.delete('page');
        if (!query && url.searchParams.get('sort') === 'relevance') url.searchParams.set('sort', 'rating');
        if (query && !['discovery', 'leaderboard'].includes(activeTab)) url.searchParams.set('tab', searchTab);
        updateVisitorHistory(url);
    };

    const handleDiscoveryFiltersChange = (nextFilters) => {
        setSearchFilters(nextFilters);
        setRequestedSearchPage(1);
        const url = new URL(window.location.href);
        url.searchParams.delete('page');
        url.searchParams.set('open_now', nextFilters.open_now ? '1' : '0');
        url.searchParams.set('available_table', nextFilters.available_table ? '1' : '0');
        if (nextFilters.sort) url.searchParams.set('sort', nextFilters.sort);
        else url.searchParams.delete('sort');
        const location = nextFilters.from_lat != null && nextFilters.from_lng != null && nextFilters.radius
            ? {
                latitude: Number(nextFilters.from_lat),
                longitude: Number(nextFilters.from_lng),
                radius: Number(nextFilters.radius),
            }
            : null;
        updateVisitorHistory(url, 'pushState', location);
    };

    const [voucherModalOpen, setVoucherModalOpen] = useState(false);
    const [beansModalOpen, setBeansModalOpen] = useState(false);
    const [seatingModalOpen, setSeatingModalOpen] = useState(false);
    const [cuppingModalOpen, setCuppingModalOpen] = useState(false);

    // Active live order state
    const [historyRefreshVersion, setHistoryRefreshVersion] = useState(0);

    // Cafe Filter in Orders Tab
    const [activeOrderFilter, setActiveOrderFilter] = useState('buka');

    // Favorites state
    const [favorites, setFavorites] = useState(() => Object.fromEntries(visitorFavoriteCafeIds.map((id) => [id, true])));
    const [favoritePendingIds, setFavoritePendingIds] = useState(() => new Set());
    const favoritePendingRef = useRef(new Set());
    const favoriteMutationVersions = useRef(new Map());
    const [favoriteError, setFavoriteError] = useState('');

    const toggleFavorite = (id) => {
        const normalizedId = String(id);
        if (!auth?.user || auth.user.role !== 'visitor' || favoritePendingRef.current.has(normalizedId)) return;
        favoritePendingRef.current.add(normalizedId);
        favoriteMutationVersions.current.set(normalizedId, (favoriteMutationVersions.current.get(normalizedId) ?? 0) + 1);
        setFavoritePendingIds((current) => new Set(current).add(id));
        setFavoriteError('');
        router.post(route('visitor.favorites.toggle', id), {}, {
            preserveScroll: true,
            onSuccess: () => setFavorites((current) => ({ ...current, [id]: !current[id] })),
            onError: () => setFavoriteError('Perubahan favorit belum tersimpan. Coba lagi.'),
            onFinish: () => {
                favoritePendingRef.current.delete(normalizedId);
                favoriteMutationVersions.current.set(normalizedId, (favoriteMutationVersions.current.get(normalizedId) ?? 0) + 1);
                setFavoritePendingIds((current) => {
                    const next = new Set(current);
                    next.delete(id);
                    return next;
                });
            },
        });
    };

    // Review like counter
    const [helpfulCount, setHelpfulCount] = useState(safeReview?.helpfulCount ?? 0);
    const [hasVotedHelpful, setHasVotedHelpful] = useState(safeReview?.hasVotedHelpful ?? false);
    const [isVotingHelpful, setIsVotingHelpful] = useState(false);
    const [showComments, setShowComments] = useState(false);

    useEffect(() => {
        setHelpfulCount(safeReview?.helpfulCount ?? 0);
        setHasVotedHelpful(safeReview?.hasVotedHelpful ?? false);
    }, [safeReview?.id, safeReview?.helpfulCount, safeReview?.hasVotedHelpful]);

    const handleHelpfulClick = () => {
        if (!safeReview?.id || isVotingHelpful) {
            return;
        }

        setIsVotingHelpful(true);
        router.post(route('visitor.reviews.helpful', safeReview.id), {}, {
            preserveScroll: true,
            onFinish: () => setIsVotingHelpful(false),
        });
    };

    // Profile dropdown
    const [profileDropdownOpen, setProfileDropdownOpen] = useState(false);
    const profileTriggerRef = useRef(null);

    useEffect(() => {
        if (!profileDropdownOpen) return undefined;
        const closeOnEscape = (event) => {
            if (event.key === 'Escape') {
                setProfileDropdownOpen(false);
                profileTriggerRef.current?.focus();
            }
        };

        window.addEventListener('keydown', closeOnEscape);
        return () => window.removeEventListener('keydown', closeOnEscape);
    }, [profileDropdownOpen]);

    const handleOrderComplete = () => {
        setHistoryRefreshVersion((version) => version + 1);
    };

    const handleOpenOrderWithCafe = (cafe) => {
        setSelectedOrderCafe(cafe);
        openLazyModal('order', setOrderModalOpen);
    };

    const handleOpenReservationWithCafe = (cafe) => {
        setSelectedReservationCafe(cafe);
        openLazyModal('reservation', setReservationModalOpen);
    };

    const handleReservationComplete = () => {
        setHistoryRefreshVersion((version) => version + 1);
    };

    const filteredCafes = visibleCafes.filter(cafe => {
        if (activeOrderFilter === 'favorit') return Boolean(favorites[cafe.id]);
        if (focusedCafe && cafe.id === focusedCafe.id) return true;
        if (activeOrderFilter === 'buka') return cafe.isOpen;
        if (activeOrderFilter === 'wfc') return cafe.hasWfc;
        return true;
    });

    const orderedCafes = focusedCafe
        ? [
            ...filteredCafes.filter(c => c.id === focusedCafe.id),
            ...filteredCafes.filter(c => c.id !== focusedCafe.id),
        ]
        : filteredCafes;

    // Dynamic Search Placeholder
    const searchPlaceholders = {
        discovery: 'Cari nama kafe atau area…',
        leaderboard: 'Cari nama kafe atau area…',
        promoted: 'Cari nama kafe atau area…',
        orders: 'Cari nama kafe atau area…',
        community: 'Cari nama kafe atau area…',
    };

    // Page titles
    const tabTitles = {
        discovery: 'Jelajahi kafe',
        leaderboard: 'Peringkat kafe berdasarkan rating',
        promoted: 'Promosi kafe',
        orders: 'Pesanan, reservasi, dan ulasan',
        community: 'Komunitas',
    };

    return (
        <div className="visitor-dashboard min-h-screen bg-[#FBF9F6] text-[#2B1B12] font-sans antialiased selection:bg-[#56311F] selection:text-white transition-colors duration-200 dark:bg-stone-950 dark:text-stone-100 pb-16">
            <Head title={`CafeFinder — ${tabTitles[activeTab] || 'Portal'}`} />

            {/* TOP NAVIGATION BAR */}
            <header className="sticky top-0 z-40 w-full border-b border-[#EFEAE3] bg-white/95 backdrop-blur-md">
                <div className="w-full px-4 sm:px-6 lg:px-8 xl:px-10">
                    <div className="flex h-16 items-center justify-between gap-3">
                        
                        {/* Brand Logo */}
                        <div className="flex items-center gap-6">
                            <Link href="/" className="flex items-center gap-2">
                                <div className="h-8 w-8 rounded-lg bg-[#56311F] flex items-center justify-center text-white shadow-xs">
                                    <Coffee className="h-5 w-5" />
                                </div>
                                <span className="text-xl font-bold tracking-tight text-[#3A1E11]">
                                    CafeFinder
                                </span>
                            </Link>

                            {/* Search bar adapting to active tab */}
                            <div className="relative hidden xl:flex items-center w-64 lg:w-80">
                                <Search className="absolute left-3.5 h-4 w-4 text-stone-400" />
                                    <form onSubmit={submitCafeSearch} className="relative w-full">
                                        <input
                                            type="text"
                                            placeholder={searchPlaceholders[activeTab] || 'Cari di CafeFinder...'}
                                            value={cafeSearch}
                                            onChange={(event) => setCafeSearch(event.target.value)}
                                            aria-label="Cari cafe publik"
                                            className="min-h-11 w-full rounded-full border border-stone-200 bg-stone-50/80 pl-10 pr-4 py-2 text-sm text-stone-900 placeholder:text-stone-500 transition focus:border-[#56311F] focus:bg-white focus:outline-none focus:ring-2 focus:ring-amber-800/30"
                                        />
                                        <button type="submit" className="sr-only">Cari cafe</button>
                                    </form>
                            </div>
                        </div>

                        {/* Navigation Links with Active Tab Underline */}
                        <nav aria-label="Navigasi pengunjung" className="hidden xl:flex items-center gap-7 text-sm">
                            <button
                                type="button"
                                onClick={() => changeTab('discovery')}
                                aria-current={activeTab === 'discovery' ? 'page' : undefined}
                                className={`relative py-2 font-medium transition ${
                                    activeTab === 'discovery'
                                        ? 'font-bold text-[#56311F]'
                                        : 'text-stone-600 hover:text-stone-950'
                                }`}
                            >
                                Jelajahi
                                {activeTab === 'discovery' && (
                                    <span className="absolute bottom-0 left-0 right-0 h-0.5 bg-[#56311F] rounded-full" />
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => changeTab('leaderboard')}
                                aria-current={activeTab === 'leaderboard' ? 'page' : undefined}
                                className={`relative py-2 font-medium transition flex items-center gap-1.5 ${
                                    activeTab === 'leaderboard'
                                        ? 'font-bold text-[#56311F]'
                                        : 'text-stone-600 hover:text-stone-950'
                                }`}
                            >
                                <Trophy className={`h-4 w-4 ${activeTab === 'leaderboard' ? 'text-amber-700' : 'text-stone-400'}`} />
                                Peringkat
                                {activeTab === 'leaderboard' && (
                                    <span className="absolute bottom-0 left-0 right-0 h-0.5 bg-[#56311F] rounded-full" />
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => changeTab('promoted')}
                                aria-current={activeTab === 'promoted' ? 'page' : undefined}
                                className={`relative py-2 font-medium transition ${
                                    activeTab === 'promoted'
                                        ? 'font-bold text-[#56311F]'
                                        : 'text-stone-600 hover:text-stone-950'
                                }`}
                            >
                                Promosi
                                {activeTab === 'promoted' && (
                                    <span className="absolute bottom-0 left-0 right-0 h-0.5 bg-[#56311F] rounded-full" />
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => changeTab('orders')}
                                aria-current={activeTab === 'orders' ? 'page' : undefined}
                                className={`relative py-2 font-medium transition ${
                                    activeTab === 'orders'
                                        ? 'font-bold text-[#56311F]'
                                        : 'text-stone-600 hover:text-stone-950'
                                }`}
                            >
                                Aktivitas
                                {activeTab === 'orders' && (
                                    <span className="absolute bottom-0 left-0 right-0 h-0.5 bg-[#56311F] rounded-full" />
                                )}
                            </button>

                            <button
                                type="button"
                                onClick={() => changeTab('community')}
                                aria-current={activeTab === 'community' ? 'page' : undefined}
                                className={`relative py-2 font-medium transition ${
                                    activeTab === 'community'
                                        ? 'font-bold text-[#56311F]'
                                        : 'text-stone-600 hover:text-stone-950'
                                }`}
                            >
                                Komunitas
                                {activeTab === 'community' && (
                                    <span className="absolute bottom-0 left-0 right-0 h-0.5 bg-[#56311F] rounded-full" />
                                )}
                            </button>

                        </nav>

                        {/* Right Actions & Profile */}
                        <div className="flex items-center gap-3">
                            
                            {/* Honest reward availability state */}
                            <button
                                type="button"
                                onClick={() => openLazyModal('voucher', setVoucherModalOpen)}
                                aria-label="Program reward belum tersedia"
                                className="hidden sm:flex min-h-10 items-center gap-1.5 rounded-full border border-[#E9DCCF] bg-[#F6EFE6] px-3.5 py-1.5 text-xs font-bold text-[#56311F] transition hover:bg-[#EFE5D9] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800"
                            >
                                <div className="h-4 w-4 rounded-full bg-amber-500 flex items-center justify-center text-[10px] font-black text-white">
                                    <span aria-hidden="true">i</span>
                                </div>
                                <span>Reward belum tersedia</span>
                            </button>

                            {/* User Profile */}
                            <div className="relative">
                                <button
                                    type="button"
                                    ref={profileTriggerRef}
                                    onClick={() => setProfileDropdownOpen(!profileDropdownOpen)}
                                    aria-expanded={profileDropdownOpen}
                                    aria-label={`Menu akun ${userName}`}
                                    className="flex items-center gap-2.5 rounded-full py-1 pl-1 pr-2.5 hover:bg-stone-100/70 transition"
                                >
                                    <div className="h-8 w-8 rounded-full bg-linear-to-tr from-[#56311F] to-amber-700 flex items-center justify-center text-white text-xs font-bold shadow-xs">
                                        {userInitials}
                                    </div>
                                    <div className="text-left hidden sm:block">
                                        <div className="text-xs font-bold leading-none text-stone-900">
                                            {userName}
                                        </div>
                                        <div className="flex items-center gap-1 mt-0.5">
                                            <span className="h-1.5 w-1.5 rounded-full bg-emerald-500" />
                                            <span className="text-[10px] font-medium text-stone-500">
                                                Pengunjung
                                            </span>
                                        </div>
                                    </div>
                                </button>

                                {profileDropdownOpen && (
                                    <div className="absolute right-0 mt-2 w-52 rounded-2xl border border-stone-200 bg-white py-2 shadow-xl z-50">
                                        <div className="px-4 py-2 border-b border-stone-100">
                                            <p className="text-xs font-bold text-stone-900">{userName}</p>
                                            <p className="text-[11px] text-stone-500 truncate">{auth?.user?.email || ''}</p>
                                        </div>
                                        <Link
                                            href={route('profile.edit')}
                                            className="flex items-center gap-2 px-4 py-2 text-xs font-medium text-stone-700 hover:bg-stone-50"
                                        >
                                            <User className="h-3.5 w-3.5" />
                                            Pengaturan Profil
                                        </Link>
                                        <Link
                                            href={route('logout')}
                                            method="post"
                                            as="button"
                                            className="w-full flex items-center gap-2 px-4 py-2 text-xs font-medium text-rose-600 hover:bg-rose-50 text-left"
                                        >
                                            <LogOut className="h-3.5 w-3.5" />
                                            Keluar Akun
                                        </Link>
                                    </div>
                                )}
                            </div>

                        </div>

                    </div>

                    {/* Mobile Tab Bar */}
                    <nav aria-label="Navigasi pengunjung" className="flex xl:hidden items-center gap-1 border-t border-stone-100 px-2 py-2 overflow-x-auto text-xs">
                        {[
                            ['discovery', 'Jelajahi'],
                            ['leaderboard', 'Peringkat'],
                            ['promoted', 'Promosi'],
                            ['orders', 'Aktivitas'],
                            ['community', 'Komunitas'],
                        ].map(([tab, label]) => (
                            <button
                                key={tab}
                                type="button"
                                onClick={() => changeTab(tab)}
                                aria-current={activeTab === tab ? 'page' : undefined}
                                className={`min-h-11 shrink-0 rounded-full px-3 py-2 font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 ${
                                    activeTab === tab ? 'bg-[#56311F] text-white' : 'text-stone-600 hover:bg-stone-100'
                                }`}
                            >
                                {label}
                            </button>
                        ))}
                    </nav>
                    <form onSubmit={submitCafeSearch} className="relative px-4 pb-3 xl:hidden">
                        <Search aria-hidden="true" className="absolute left-7 top-3 h-4 w-4 text-stone-400" />
                        <label className="sr-only" htmlFor="visitor-mobile-search">Cari cafe</label>
                        <input
                            id="visitor-mobile-search"
                            type="search"
                            placeholder={searchPlaceholders[activeTab] || 'Cari nama kafe atau area…'}
                            value={cafeSearch}
                            onChange={(event) => setCafeSearch(event.target.value)}
                            className="min-h-11 w-full rounded-full border border-stone-200 bg-stone-50 pl-10 pr-4 text-sm text-stone-900 placeholder:text-stone-500 focus:border-[#56311F] focus:bg-white focus:outline-none focus:ring-2 focus:ring-amber-800/30"
                        />
                    </form>

                </div>
            </header>

            {/* MAIN DASHBOARD CONTENT (VIEWS SWITCHER) */}
            <main className="w-full px-4 sm:px-6 lg:px-8 xl:px-10 pt-6">
                
                {activeTab === 'discovery' && (
                    <LazyComponent
                        load={loadDiscoveryView}
                        componentProps={{
                            cafes: visibleCafes,
                            query: submittedCafeSearch,
                            favoriteCafeIds: favorites,
                            favoritePendingIds,
                            favoriteError,
                            filters: searchFilters,
                            onFiltersChange: handleDiscoveryFiltersChange,
                            onToggleFavorite: toggleFavorite,
                            isLoading: searchLoading,
                            loadError: searchError,
                            loadMoreError: searchLoadMoreError,
                            hasMore: searchHasMore,
                            isLoadingMore: searchLoadingMore,
                            onLoadMore: loadMoreSearchResults,
                            onRetry: () => setSearchRetryVersion((version) => version + 1),
                            onOrderCafe: handleOpenOrderWithCafe,
                            onReserveCafe: handleOpenReservationWithCafe,
                        }}
                        loadingFallback={<div role="status" className="min-h-64 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                        errorMessage="Discovery belum dapat dimuat."
                    />
                )}

                {activeTab === 'leaderboard' && (
                    <LazyComponent
                        load={loadLeaderboardView}
                        componentProps={{
                            cafes: visibleCafes,
                            query: submittedCafeSearch,
                            filters: searchFilters,
                            onFiltersChange: handleDiscoveryFiltersChange,
                            isLoading: searchLoading,
                            loadError: searchError,
                            onRetry: () => setSearchRetryVersion((version) => version + 1),
                            hasMore: searchHasMore,
                            isLoadingMore: searchLoadingMore,
                            loadMoreError: searchLoadMoreError,
                            onLoadMore: loadMoreSearchResults,
                            onOrderCafe: handleOpenOrderWithCafe,
                            onReserveCafe: handleOpenReservationWithCafe,
                        }}
                        loadingFallback={<div role="status" className="min-h-64 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                        errorMessage="Peringkat cafe belum dapat dimuat."
                    />
                )}

                {activeTab === 'promoted' && (
                    <LazyComponent
                        load={loadPromotedView}
                        componentProps={{ onOrderCafe: handleOpenOrderWithCafe, onReserveCafe: handleOpenReservationWithCafe }}
                        loadingFallback={<div role="status" className="min-h-64 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                        errorMessage="Promosi belum dapat dimuat."
                    />
                )}

                {activeTab === 'orders' && (
                    <LazyComponent
                        load={loadOrdersView}
                        componentProps={{
                            userName,
                            visitorStats,
                            totalCafesCount: visitorStats.totalCafesCount ?? cafes.length,
                            openCafesCount: visitorStats.openCafesCount ?? cafes.filter((c) => c.isOpen).length,
                            wfcCafesCount: visitorStats.wfcCafesCount ?? cafes.filter((c) => c.hasWfc).length,
                            selectedCafe: focusedCafe,
                            onClearSelectedCafe: handleClearFocusedCafe,
                            activeFilter: activeOrderFilter,
                            setActiveFilter: setActiveOrderFilter,
                            filteredCafes: orderedCafes,
                            favorites,
                            favoritePendingIds,
                            favoriteError,
                            toggleFavorite,
                            onOpenOrderModal: handleOpenOrderWithCafe,
                            onOpenReservationModal: handleOpenReservationWithCafe,
                            onOpenVoucherModal: () => openLazyModal('voucher', setVoucherModalOpen),
                            onOpenBeansModal: () => openLazyModal('beans', setBeansModalOpen),
                            onOpenSeatingModal: () => openLazyModal('seating', setSeatingModalOpen),
                            onOpenCuppingModal: () => openLazyModal('cupping', setCuppingModalOpen),
                            helpfulCount,
                            hasVotedHelpful,
                            isVotingHelpful,
                            onHelpfulClick: handleHelpfulClick,
                            showComments,
                            setShowComments,
                            latestVerifiedReview: safeReview,
                            reviewCafes: cafes,
                            historyRefreshVersion,
                            isAuthenticated: Boolean(auth?.user),
                        }}
                        loadingFallback={<div role="status" className="min-h-64 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                        errorMessage="Riwayat pengunjung belum dapat dimuat."
                    />
                )}

                {activeTab === 'community' && (
                    <LazyComponent
                        load={loadCommunityView}
                        componentProps={{}}
                        loadingFallback={<div role="status" className="min-h-64 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                        errorMessage="Komunitas belum dapat dimuat."
                    />
                )}

            </main>

            {/* FOOTER */}
            <footer className="mt-16 border-t border-[#EFEAE3] bg-white pt-12 pb-8">
                <div className="w-full px-4 sm:px-6 lg:px-8 xl:px-10">
                    <div className="grid grid-cols-1 md:grid-cols-4 gap-8 pb-10 border-b border-stone-100">
                        
                        {/* Brand Column */}
                        <div className="space-y-3 md:col-span-1">
                            <div className="flex items-center gap-2">
                                <div className="h-7 w-7 rounded-lg bg-[#56311F] flex items-center justify-center text-white">
                                    <Coffee className="h-4 w-4" />
                                </div>
                                <span className="text-lg font-bold tracking-tight text-[#3A1E11]">
                                    CafeFinder
                                </span>
                            </div>
                            <p className="text-xs text-stone-500 leading-relaxed">
                                Temukan pengalaman menikmati kopi terbaik di sekitarmu. Dari kedai sangrai mikro tersembunyi hingga ruang kerja kreatif yang tenang.
                            </p>
                        </div>

                        {/* Eksplorasi */}
                        <div className="space-y-3">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-stone-900">
                                Eksplorasi
                            </h4>
                            <ul className="space-y-2 text-xs text-stone-600">
                                <li><button type="button" onClick={() => changeTab('discovery')} className="text-left hover:text-stone-950 transition">Jelajahi kafe</button></li>
                                <li><button type="button" onClick={() => changeTab('leaderboard')} className="text-left hover:text-stone-950 transition">Peringkat kafe</button></li>
                                <li><button type="button" onClick={() => changeTab('community')} className="text-left hover:text-stone-950 transition">Komunitas</button></li>
                            </ul>
                        </div>

                        {/* Kemitraan */}
                        <div className="space-y-3">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-stone-900">
                                Mitra & Barista
                            </h4>
                            <ul className="space-y-2 text-xs text-stone-600">
                                <li><Link href={route('register')} className="hover:text-stone-950 transition">Daftar sebagai pemilik kafe</Link></li>
                                <li><button type="button" onClick={() => changeTab('community')} className="text-left hover:text-stone-950 transition">Komunitas</button></li>
                            </ul>
                        </div>

                        {/* Aplikasi & Bantuan */}
                        <div className="space-y-3">
                            <h4 className="text-xs font-bold uppercase tracking-wider text-stone-900">
                                Aplikasi & Ketentuan
                            </h4>
                            <ul className="space-y-2 text-xs text-stone-600">
                                <li><span className="text-stone-500">Pencarian kafe publik</span></li>
                                <li><span className="text-stone-500">Pesanan tunai di gerai</span></li>
                            </ul>
                        </div>

                    </div>

                    <div className="pt-6 flex flex-col sm:flex-row items-center justify-between gap-3 text-xs text-stone-600">
                        <span>© {new Date().getFullYear()} CafeFinder. Temukan kafe dan kelola aktivitas kunjungan Anda.</span>
                    </div>
                </div>
            </footer>

            {/* INTERACTIVE MODALS */}
            {loadedModals.order && (
                <LazyComponent
                    load={loadOrderModal}
                    componentProps={{
                        isOpen: orderModalOpen,
                        cafe: selectedOrderCafe,
                        selectedMenuItemId,
                        onClose: () => {
                            setOrderModalOpen(false);
                            restoreLazyModalFocus('order');
                        },
                        onOrderComplete: handleOrderComplete,
                        isAuthenticated: Boolean(auth?.user?.role === 'visitor' && auth?.user?.email_verified_at),
                    }}
                    loadingFallback={<ModalLoadingFallback />}
                    errorMessage="Form pemesanan belum dapat dimuat."
                    errorFallback={(onRetry) => <ModalErrorFallback onRetry={onRetry} onClose={() => closeFailedLazyModal('order', setOrderModalOpen)} message="Form pemesanan belum dapat dimuat." />}
                />
            )}
            {loadedModals.reservation && (
                <LazyComponent
                    load={loadReservationModal}
                    componentProps={{
                        isOpen: reservationModalOpen,
                        cafe: selectedReservationCafe,
                        onClose: () => {
                            setReservationModalOpen(false);
                            restoreLazyModalFocus('reservation');
                        },
                        onReservationComplete: handleReservationComplete,
                        isAuthenticated: Boolean(auth?.user?.role === 'visitor' && auth?.user?.email_verified_at),
                    }}
                    loadingFallback={<ModalLoadingFallback />}
                    errorMessage="Form reservasi belum dapat dimuat."
                    errorFallback={(onRetry) => <ModalErrorFallback onRetry={onRetry} onClose={() => closeFailedLazyModal('reservation', setReservationModalOpen)} message="Form reservasi belum dapat dimuat." />}
                />
            )}
            {loadedModals.voucher && (
                <LazyComponent
                    load={loadVoucherModal}
                    componentProps={{
                        isOpen: voucherModalOpen,
                        onClose: () => {
                            setVoucherModalOpen(false);
                            restoreLazyModalFocus('voucher');
                        },
                    }}
                    loadingFallback={<ModalLoadingFallback />}
                    errorMessage="Voucher belum dapat dimuat."
                    errorFallback={(onRetry) => <ModalErrorFallback onRetry={onRetry} onClose={() => closeFailedLazyModal('voucher', setVoucherModalOpen)} message="Voucher belum dapat dimuat." />}
                />
            )}
            {loadedModals.beans && (
                <LazyComponent
                    load={loadBeansModal}
                    componentProps={{ isOpen: beansModalOpen, onClose: () => {
                        setBeansModalOpen(false);
                        restoreLazyModalFocus('beans');
                    } }}
                    loadingFallback={<ModalLoadingFallback />}
                    errorMessage="Informasi biji kopi belum dapat dimuat."
                    errorFallback={(onRetry) => <ModalErrorFallback onRetry={onRetry} onClose={() => closeFailedLazyModal('beans', setBeansModalOpen)} message="Informasi biji kopi belum dapat dimuat." />}
                />
            )}
            {loadedModals.seating && (
                <LazyComponent
                    load={loadSeatingModal}
                    componentProps={{ isOpen: seatingModalOpen, onClose: () => {
                        setSeatingModalOpen(false);
                        restoreLazyModalFocus('seating');
                    } }}
                    loadingFallback={<ModalLoadingFallback />}
                    errorMessage="Informasi tempat duduk belum dapat dimuat."
                    errorFallback={(onRetry) => <ModalErrorFallback onRetry={onRetry} onClose={() => closeFailedLazyModal('seating', setSeatingModalOpen)} message="Informasi tempat duduk belum dapat dimuat." />}
                />
            )}
            {loadedModals.cupping && (
                <LazyComponent
                    load={loadCuppingModal}
                    componentProps={{ isOpen: cuppingModalOpen, onClose: () => {
                        setCuppingModalOpen(false);
                        restoreLazyModalFocus('cupping');
                    } }}
                    loadingFallback={<ModalLoadingFallback />}
                    errorMessage="Informasi cupping belum dapat dimuat."
                    errorFallback={(onRetry) => <ModalErrorFallback onRetry={onRetry} onClose={() => closeFailedLazyModal('cupping', setCuppingModalOpen)} message="Informasi cupping belum dapat dimuat." />}
                />
            )}

        </div>
    );
}
