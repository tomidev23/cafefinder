import { useState, useEffect, useRef, useCallback, useMemo } from 'react';
import { button as motionButton, div as motionDiv } from 'framer-motion/m';
import LazyComponent from '@/Components/LazyComponent';
import { jsonRequest } from '@/utils/jsonRequest';
import ScrollWordReveal from './ScrollWordReveal';

const loadHeroMapPreview = () => import('./HeroMapPreview');
import {
    Search,
    Crosshair,
    MapPin,
    Laptop,
    MessagesSquare,
    Gamepad2,
    Coffee,
    Check,
    X,
    Loader2,
    ArrowRight,
    Star,
    Navigation,
} from 'lucide-react';

/* ── Haversine Distance Calculation (km) ── */
function haversineDistance(lat1, lon1, lat2, lon2) {
    if (lat1 == null || lon1 == null || lat2 == null || lon2 == null) return null;
    const R = 6371; // radius bumi dalam km
    const dLat = ((lat2 - lat1) * Math.PI) / 180;
    const dLon = ((lon2 - lon1) * Math.PI) / 180;
    const a =
        Math.sin(dLat / 2) * Math.sin(dLat / 2) +
        Math.cos((lat1 * Math.PI) / 180) *
            Math.cos((lat2 * Math.PI) / 180) *
            Math.sin(dLon / 2) *
            Math.sin(dLon / 2);
    const c = 2 * Math.atan2(Math.sqrt(a), Math.sqrt(1 - a));
    return R * c;
}

function formatKm(km) {
    if (km == null) return null;
    if (km < 1) return `${Math.round(km * 1000)} m`;
    return `${km.toFixed(1)} km`;
}

const PRESET_AREAS = [
    { name: 'Batam Center', lat: 1.1305, lng: 104.0485 },
    { name: 'Nagoya / Penuin', lat: 1.1440, lng: 104.0160 },
    { name: 'Grand Batam', lat: 1.1345, lng: 104.0090 },
    { name: 'Harbour Bay', lat: 1.1555, lng: 103.9925 },
    { name: 'Tiban', lat: 1.1120, lng: 103.9780 },
];

const chips = [
    { id: 'coworking', label: 'Kerja / WFH', key: 'coworking' },
    { id: 'wifi', label: 'WiFi Cepat (4+)', key: 'wifi' },
    { id: 'long_table', label: 'Meja panjang', key: 'long_table' },
    { id: 'mushola', label: 'Ada Mushola', key: 'mushola' },
    { id: 'smoking', label: 'Area merokok', key: 'smoking' },
];

const intents = [
    {
        id: 'wfh',
        label: 'Kerja / WFH Fokus',
        description: 'WiFi cepat, tenang, dan ada colokan',
        icon: Laptop,
    },
    {
        id: 'meeting',
        label: 'Diskusi / Rapat',
        description: 'Meja panjang dan ruang lebih lega',
        icon: MessagesSquare,
    },
    {
        id: 'hangout',
        label: 'Nongkrong / Mabar',
        description: 'Santai, ramai, dan lebih fleksibel',
        icon: Gamepad2,
    },
    {
        id: 'takeaway',
        label: 'Ngopi Cepat / Takeaway',
        description: 'Cari kafe dengan layanan untuk dibawa pulang',
        icon: Coffee,
    },
];

export default function Hero({
    externalSearch = '',
    selectedIntent,
    onIntentChange,
    stats = {},
    onSearch,
    onSelectCafe,
    onLocationFound,
    onFilterChange,
    externalFilters = ['wifi', 'coworking'],
}) {
    // Search and Autocomplete state
    const [searchQuery, setSearchQuery] = useState('');
    const [searchResults, setSearchResults] = useState([]);
    const [searchLoading, setSearchLoading] = useState(false);
    const [searchError, setSearchError] = useState('');
    const [searchRetryVersion, setSearchRetryVersion] = useState(0);
    const [showDropdown, setShowDropdown] = useState(false);
    const searchContainerRef = useRef(null);
    const searchInputRef = useRef(null);

    // Geolocation state ("Dekat Saya")
    const [userLocation, setUserLocation] = useState(null);
    const [locationLoading, setLocationLoading] = useState(false);
    const [locationStatus, setLocationStatus] = useState(null);

    // Map preview camera state
    const [heroCenter, setHeroCenter] = useState(null);
    const [heroZoom, setHeroZoom] = useState(13);
    const [heroMapRetryVersion, setHeroMapRetryVersion] = useState(0);
    const [selectedHeroCafe, setSelectedHeroCafe] = useState(null);
    const [heroMapRequested, setHeroMapRequested] = useState(false);
    const [heroMapStatus, setHeroMapStatus] = useState({ count: 0, limited: false, error: '' });
    const nearestCafeController = useRef(null);

    // Active feature chips
    const [activeChips, setActiveChips] = useState(externalFilters);

    useEffect(() => {
        setSearchQuery(externalSearch || '');
    }, [externalSearch]);

    useEffect(() => {
        if (Array.isArray(externalFilters)) {
            setActiveChips(externalFilters);
        }
    }, [externalFilters]);

    const quickFacts = [
        { label: 'Coworking', value: `${stats?.coworkingCount ?? 0} kafe` },
        { label: 'Meja panjang', value: `${stats?.longTableCount ?? 0} kafe` },
        { label: 'Ada mushola', value: `${stats?.musholaCount ?? 0} kafe` },
    ];
    const cheapest = stats?.minimumPrice ?? null;
    const mapFacts = [
        { label: 'Kafe terdata', value: stats?.cafeCount ?? 0 },
        { label: 'Ulasan', value: `${stats?.reviewCount ?? 0}` },
        { label: 'Harga mulai', value: Number.isFinite(cheapest) && cheapest > 0 ? `Rp ${Math.round(cheapest / 1000)}k` : '-' },
    ];
    const heroViewportFilters = useMemo(
        () => Object.fromEntries(activeChips.map((filter) => [filter, true])),
        [activeChips],
    );

    const loadHeroMap = useCallback(() => {
        setHeroMapRequested(true);
    }, []);

    const handleHeroMapStatus = useCallback((status) => {
        setHeroMapStatus((current) => ({ ...current, ...status }));
    }, []);

    // Close search dropdown on click outside
    useEffect(() => {
        function handleClickOutside(event) {
            if (searchContainerRef.current && !searchContainerRef.current.contains(event.target)) {
                setShowDropdown(false);
            }
        }
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    useEffect(() => {
        const query = searchQuery.trim();
        if (query.length < 1) {
            setSearchResults([]);
            setSearchError('');
            setSearchLoading(false);
            return undefined;
        }

        const controller = new AbortController();
        setSearchLoading(true);
        setSearchError('');
        const timeoutId = window.setTimeout(() => {
            const params = {
                q: query,
                per_page: 6,
                search_context: 'hero',
                sort: userLocation?.lat != null ? 'distance' : 'rating',
                ...Object.fromEntries(activeChips.map((filter) => [filter, true])),
                ...(userLocation?.lat != null ? {
                    from_lat: userLocation.lat,
                    from_lng: userLocation.lng,
                } : {}),
            };
            jsonRequest('api.v2.cafes.index', { params, signal: controller.signal })
                .then((response) => {
                    if (!controller.signal.aborted) {
                        setSearchResults(response.data || []);
                    }
                })
                .catch((error) => {
                    if (!controller.signal.aborted) {
                        setSearchResults([]);
                        const isNetworkError = error instanceof TypeError || /failed to fetch|networkerror|load failed/i.test(error.message || '');
                        setSearchError(isNetworkError
                            ? 'Pencarian kafe belum dapat dimuat. Periksa koneksi lalu coba lagi.'
                            : error.message || 'Pencarian kafe belum dapat dimuat.');
                    }
                })
                .finally(() => {
                    if (!controller.signal.aborted) setSearchLoading(false);
                });
        }, 350);

        return () => {
            window.clearTimeout(timeoutId);
            controller.abort();
        };
    }, [activeChips, searchQuery, searchRetryVersion, userLocation]);

    // Toggle filter chips & propagate
    const toggleChip = (id) => {
        setActiveChips((prev) => {
            const next = prev.includes(id) ? prev.filter((x) => x !== id) : [...prev, id];
            if (onFilterChange) {
                onFilterChange(next);
            }
            return next;
        });
    };

    const handleSelectPreset = (preset) => {
        loadHeroMap();
        const loc = {
            lat: preset.lat,
            lng: preset.lng,
            name: preset.name,
            isManual: true,
        };
        setUserLocation(loc);
        setHeroCenter([preset.lat, preset.lng]);
        setHeroZoom(14);
        setLocationStatus({
            type: 'success',
            message: `Titik acuan disetel ke ${preset.name}. Kafe terdekat diurutkan dari area ini.`,
        });
        if (onLocationFound) {
            onLocationFound(loc);
        } else {
            scrollToMap();
        }
    };

    // Helper: Scroll to full map section
    const scrollToMap = () => {
        const mapEl = document.getElementById('maps');
        if (mapEl) {
            mapEl.scrollIntoView({ behavior: 'smooth' });
        }
    };

    // Handle Search Submission
    const handleSearchSubmit = (e) => {
        if (e) e.preventDefault();
        setShowDropdown(false);

        const trimmed = searchQuery.trim();
        if (onSearch) {
            onSearch(trimmed);
        } else {
            scrollToMap();
        }
    };

    // Handle Click on Cafe Suggestion
    const handleSelectSuggestion = (cafe) => {
        loadHeroMap();
        setSearchQuery(cafe.name);
        setSelectedHeroCafe(cafe);
        setShowDropdown(false);

        // Center preview map
        if (cafe.lat != null && cafe.lng != null) {
            setHeroCenter([cafe.lat, cafe.lng]);
            setHeroZoom(16);
        }

        if (onSelectCafe) {
            onSelectCafe(cafe);
        } else {
            scrollToMap();
        }
    };

    // Handle "Dekat Saya" (Near Me Geolocation)
    const handleNearMe = () => {
        loadHeroMap();
        if (typeof window === 'undefined' || !navigator.geolocation) {
            setLocationStatus({
                type: 'warning',
                message: 'Peramban Anda tidak mendukung deteksi lokasi (Geolocation).',
            });
            return;
        }

        setLocationLoading(true);
        setLocationStatus({
            type: 'info',
            message: 'Mencari titik lokasi GPS Anda di Batam...',
        });

        navigator.geolocation.getCurrentPosition(
            (pos) => {
                const lat = pos.coords.latitude;
                const lng = pos.coords.longitude;
                const accuracy = Math.round(pos.coords.accuracy || 0);

                // Periksa apakah koordinat berada di dalam wilayah pulau Batam (lat: 0.85 - 1.25, lng: 103.85 - 104.20)
                const isInsideBatam = lat >= 0.85 && lat <= 1.25 && lng >= 103.85 && lng <= 104.20;

                let userLoc;
                if (isInsideBatam) {
                    userLoc = {
                        lat,
                        lng,
                        name: 'Lokasi Anda (GPS)',
                        accuracy,
                        isManual: false,
                    };

                    setUserLocation(userLoc);
                    setLocationLoading(false);

                    const accLabel = accuracy > 100 ? ` (Akurasi jaringan ±${accuracy > 1000 ? `${(accuracy / 1000).toFixed(1)}km` : `${accuracy}m`})` : '';
                    nearestCafeController.current?.abort();
                    const controller = new AbortController();
                    nearestCafeController.current = controller;
                    jsonRequest('api.v2.cafes.index', {
                        params: { from_lat: lat, from_lng: lng, sort: 'distance', per_page: 1 },
                        signal: controller.signal,
                    }).then((response) => {
                        if (controller.signal.aborted) return;
                        const nearest = response.data?.[0];
                        const distLabel = nearest ? formatKm((nearest.distance || 0) / 1000) : '';
                        setLocationStatus({
                            type: 'success',
                            message: nearest
                                ? `GPS aktif! Kafe terdekat: ${nearest.name} (${distLabel})${accLabel}. Menyesuaikan peta...`
                                : `Lokasi Anda berhasil dideteksi!${accLabel}`,
                        });
                    }).catch((error) => {
                        if (!controller.signal.aborted) {
                            setLocationStatus({ type: 'warning', message: error.message || 'Kafe terdekat belum dapat dimuat.' });
                        }
                    });

                    // Pusatkan peta hero
                    setHeroCenter([lat, lng]);
                    setHeroZoom(14);

                    if (onLocationFound) {
                        onLocationFound(userLoc);
                    } else {
                        scrollToMap();
                    }
                } else {
                    // Terdeteksi di luar Batam (misal pengetesan dari luar kota atau routing IP provider)
                    const fallbackOrigin = {
                        lat: 1.1305,
                        lng: 104.0485,
                        name: 'Batam Center (Pusat Kota)',
                        isManual: true,
                    };

                    setUserLocation(fallbackOrigin);
                    setLocationLoading(false);

                    setLocationStatus({
                        type: 'warning',
                        message: `Lokasi terdeteksi di luar Batam (${lat.toFixed(2)}, ${lng.toFixed(2)} • IP Provider). Titik awal disetel ke Batam Center agar jarak kafe akurat.`,
                    });

                    setHeroCenter([fallbackOrigin.lat, fallbackOrigin.lng]);
                    setHeroZoom(13);

                    if (onLocationFound) {
                        onLocationFound(fallbackOrigin);
                    } else {
                        scrollToMap();
                    }
                }
            },
            (err) => {
                setLocationLoading(false);
                let message = 'Izin akses lokasi ditolak. Menggunakan titik pusat Batam Center.';
                if (err.code === 2) {
                    message = 'Sinyal GPS tidak dapat dideteksi. Menggunakan Batam Center.';
                } else if (err.code === 3) {
                    message = 'Waktu deteksi GPS habis. Silakan coba lagi.';
                }

                setLocationStatus({
                    type: 'warning',
                    message,
                });

                // Fallback origin: Batam Center
                const fallbackOrigin = {
                    lat: 1.1305,
                    lng: 104.0485,
                    name: 'Batam Center (Pusat Kota)',
                    isManual: true,
                };
                setUserLocation(fallbackOrigin);
                setHeroCenter([fallbackOrigin.lat, fallbackOrigin.lng]);

                if (onLocationFound) {
                    onLocationFound(fallbackOrigin);
                }
            },
            { enableHighAccuracy: true, timeout: 10000, maximumAge: 0 }
        );
    };

    return (
        <section id="eksplorasi" className="relative w-full bg-stone-50 py-6 transition-colors duration-200 dark:bg-stone-950 md:py-10">
            <div className="w-full px-4 sm:px-6 lg:px-10">
                <div className="grid grid-cols-1 items-stretch gap-6 lg:grid-cols-12">

                    {/* ── KOLOM KIRI: Headings, Omnibox Search, Filter Chips, Intent Cards ── */}
                    <motionDiv
                        initial={{ opacity: 0, y: 20 }}
                        animate={{ opacity: 1, y: 0 }}
                        transition={{ duration: 0.6, ease: 'easeOut' }}
                        className="flex flex-col justify-between rounded-3xl border border-stone-200 bg-white p-6 shadow-sm shadow-stone-200/60 transition-colors duration-200 dark:border-stone-800 dark:bg-stone-900 dark:shadow-stone-950/60 sm:p-8 lg:col-span-7 lg:p-10"
                    >
                        <div>
                            <ScrollWordReveal
                                as="h1"
                                text="Cari kafe lokal yang enak, tenang, dan pas buat harimu."
                                className="mt-1 text-3xl font-bold tracking-tight text-stone-950 dark:text-stone-100 sm:text-4xl lg:text-5xl lg:leading-tight"
                            />

                            {/* ── OMNIBOX SEARCH & DEKAT SAYA (Cohesive, Functional, Anti-UI-Slop) ── */}
                            <div ref={searchContainerRef} className="relative mt-7">
                                <form
                                    onSubmit={handleSearchSubmit}
                                    className="rounded-2xl border border-stone-200/90 bg-stone-50/70 p-2 shadow-xs transition focus-within:border-amber-800/80 focus-within:ring-2 focus-within:ring-amber-800/15 dark:border-stone-800 dark:bg-stone-950/70 dark:focus-within:border-amber-500/80 dark:focus-within:ring-amber-500/15"
                                >
                                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                                        {/* Input Box */}
                                        <div className="cf-field-shell relative flex flex-1 items-center gap-2 px-3.5 py-2.5 shadow-2xs transition">
                                            <Search className="h-4 w-4 shrink-0 text-stone-400 dark:text-stone-500" />
                                            <input
                                                id="hero-cafe-search"
                                                ref={searchInputRef}
                                                type="text"
                                                role="combobox"
                                                value={searchQuery}
                                                aria-label="Cari nama kafe, area, catatan, atau menu"
                                                aria-controls={showDropdown && searchQuery.trim().length > 0 ? 'hero-search-results' : undefined}
                                                aria-expanded={showDropdown && searchQuery.trim().length > 0}
                                                onKeyDown={(event) => {
                                                    if (event.key === 'Escape') {
                                                        setShowDropdown(false);
                                                    }
                                                    if (event.key === 'ArrowDown' && searchResults.length > 0) {
                                                        event.preventDefault();
                                                        searchContainerRef.current?.querySelector('[data-hero-search-result="true"]')?.focus();
                                                    }
                                                }}
                                                onChange={(e) => {
                                                    setSearchQuery(e.target.value);
                                                    setShowDropdown(true);
                                                }}
                                                onFocus={() => setShowDropdown(true)}
                                                placeholder="Cari kafe, area, catatan, atau menu…"
                                                className="w-full border-0 bg-transparent p-0 text-sm text-stone-900 placeholder:text-stone-400 focus:outline-none focus:ring-0 dark:text-stone-100 dark:placeholder:text-stone-500"
                                            />
                                            {searchQuery && (
                                                <button
                                                    type="button"
                                                    onClick={() => {
                                                        setSearchQuery('');
                                                        setShowDropdown(false);
                                                    }}
                                                    className="cf-focus-visible inline-flex h-9 w-9 items-center justify-center rounded-full text-stone-500 hover:bg-stone-100 hover:text-stone-800 dark:hover:bg-stone-800 dark:hover:text-stone-100"
                                                    aria-label="Hapus pencarian"
                                                >
                                                    <X className="h-3.5 w-3.5" />
                                                </button>
                                            )}
                                        </div>

                                        {/* "Dekat Saya" Geolocation Button */}
                                        <button
                                            type="button"
                                            onClick={handleNearMe}
                                            disabled={locationLoading}
                                            title="Temukan kafe terdekat dari posisi GPS Anda"
                                            className={`cf-focus-visible inline-flex min-h-11 shrink-0 items-center justify-center gap-2 rounded-xl border px-3.5 py-2.5 text-xs font-semibold shadow-2xs transition active:scale-[0.98] ${
                                                userLocation && !userLocation.isManual
                                                    ? 'border-emerald-300 bg-emerald-50 text-emerald-800 hover:bg-emerald-100 dark:border-emerald-700/80 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                    : locationLoading
                                                    ? 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-700 dark:bg-amber-950/50 dark:text-amber-300'
                                                    : 'border-stone-200 bg-white text-stone-700 hover:border-amber-400 hover:bg-amber-50/60 hover:text-amber-900 dark:border-stone-700 dark:bg-stone-900 dark:text-stone-200 dark:hover:border-amber-700 dark:hover:bg-amber-950/40 dark:hover:text-amber-300'
                                            }`}
                                        >
                                            {locationLoading ? (
                                                <Loader2 className="h-4 w-4 animate-spin text-amber-700 dark:text-amber-400" />
                                            ) : userLocation && !userLocation.isManual ? (
                                                <Check className="h-4 w-4 text-emerald-600 dark:text-emerald-400" />
                                            ) : (
                                                <Crosshair className="h-4 w-4 text-amber-800 dark:text-amber-400" />
                                            )}
                                            <span>
                                                {locationLoading
                                                    ? 'Mencari GPS...'
                                                    : userLocation && !userLocation.isManual
                                                    ? 'GPS Aktif'
                                                    : 'Dekat Saya'}
                                            </span>
                                        </button>

                                        {/* Primary Search Submit Button */}
                                        <button
                                            type="submit"
                                            className="cf-action-primary cf-focus-visible inline-flex min-h-11 shrink-0 items-center justify-center gap-1.5 px-5 py-2.5 text-xs font-bold active:scale-[0.98]"
                                        >
                                            <span>Jelajahi</span>
                                            <ArrowRight className="h-3.5 w-3.5" />
                                        </button>
                                    </div>

                                    {/* ── Filter Chips Row ── */}
                                    <div className="mt-3 flex flex-wrap items-center gap-1.5 pt-1">
                                        <span className="mr-1 text-[11px] font-semibold text-stone-500 dark:text-stone-400">
                                            Fasilitas:
                                        </span>
                                        {chips.map((chip) => {
                                            const on = activeChips.includes(chip.id);
                                            // count matching
                                            const count = chip.id === 'coworking'
                                                ? stats?.coworkingCount ?? 0
                                                : chip.id === 'long_table'
                                                    ? stats?.longTableCount ?? 0
                                                    : chip.id === 'mushola'
                                                        ? stats?.musholaCount ?? 0
                                                        : null;

                                            return (
                                                <button
                                                    key={chip.id}
                                                    type="button"
                                                    onClick={() => toggleChip(chip.id)}
                                                    aria-pressed={on}
                                                    className={`cf-focus-visible inline-flex min-h-9 items-center gap-1 rounded-full border px-3 py-1 text-[11.5px] font-medium transition active:scale-[0.98] ${
                                                        on
                                                            ? 'border-amber-900 bg-amber-900 text-white dark:border-amber-600 dark:bg-amber-700'
                                                            : 'border-stone-200 bg-white text-stone-600 hover:border-amber-800 hover:text-amber-900 dark:border-stone-700 dark:bg-stone-900 dark:text-stone-300 dark:hover:border-amber-600 dark:hover:text-amber-300'
                                                    }`}
                                                >
                                                    <span>{chip.label}</span>
                                                    <span className={`text-[10px] ${on ? 'text-amber-200' : 'text-stone-600 dark:text-stone-400'}`}>
                                                        ({count === null ? '—' : count})
                                                    </span>
                                                </button>
                                            );
                                        })}
                                    </div>
                                </form>

                                {/* ── Autocomplete Results Dropdown ── */}
                                {showDropdown && searchQuery.trim().length > 0 && (
                                    <div id="hero-search-results" role="region" aria-label="Hasil pencarian kafe" className="absolute left-0 right-0 top-full z-50 mt-2 overflow-hidden rounded-2xl border border-stone-200 bg-white/98 shadow-xl backdrop-blur-md transition-all dark:border-stone-800 dark:bg-stone-900/98">
                                        <div className="border-b border-stone-100 bg-stone-50/80 px-4 py-2 text-[10px] font-bold uppercase tracking-wider text-stone-500 dark:border-stone-800 dark:bg-stone-950/60 dark:text-stone-400">
                                            Hasil Pencarian Kafe ({searchResults.length})
                                        </div>

                                                {searchLoading ? (
                                                    <p role="status" className="p-4 text-center text-xs text-stone-500">Mencari kafe…</p>
                                                ) : searchError ? (
                                                    <div className="p-4 text-center">
                                                        <p role="alert" className="text-xs text-rose-700 dark:text-rose-300">{searchError}</p>
                                                        <button type="button" onClick={() => setSearchRetryVersion((version) => version + 1)} className="cf-focus-visible mt-2 min-h-10 rounded px-2 text-xs font-bold text-amber-900 underline dark:text-amber-300">Coba lagi</button>
                                                    </div>
                                                ) : searchResults.length > 0 ? (
                                            <div className="max-h-72 overflow-y-auto divide-y divide-stone-100 dark:divide-stone-800">
                                                {searchResults.map((cafe) => {
                                                    const distStr = userLocation && cafe.distance != null
                                                        ? formatKm(cafe.distance / 1000)
                                                        : null;

                                                    return (
                                                        <button
                                                            key={cafe.id || cafe.name}
                                                            data-hero-search-result="true"
                                                            type="button"
                                                            onClick={() => handleSelectSuggestion(cafe)}
                                                            onKeyDown={(event) => {
                                                                const resultButtons = Array.from(searchContainerRef.current?.querySelectorAll('[data-hero-search-result="true"]') ?? []);
                                                                const resultIndex = resultButtons.indexOf(event.currentTarget);

                                                                if (event.key === 'Escape') {
                                                                    setShowDropdown(false);
                                                                    searchInputRef.current?.focus();
                                                                } else if (event.key === 'ArrowDown') {
                                                                    event.preventDefault();
                                                                    resultButtons[Math.min(resultIndex + 1, resultButtons.length - 1)]?.focus();
                                                                } else if (event.key === 'ArrowUp') {
                                                                    event.preventDefault();
                                                                    if (resultIndex <= 0) {
                                                                        searchInputRef.current?.focus();
                                                                    } else {
                                                                        resultButtons[resultIndex - 1]?.focus();
                                                                    }
                                                                }
                                                            }}
                                                            className="cf-focus-visible flex min-h-11 w-full items-center justify-between gap-3 px-4 py-2.5 text-left transition hover:bg-amber-50/60 dark:hover:bg-amber-950/30"
                                                        >
                                                            <div className="min-w-0 flex-1">
                                                                <div className="flex items-center gap-2">
                                                                    <p className="truncate text-xs font-bold text-stone-900 dark:text-stone-100">
                                                                        {cafe.name}
                                                                    </p>
                                                                    {cafe.rating && (
                                                                        <span className="inline-flex items-center gap-0.5 rounded-md bg-amber-100/80 px-1.5 py-0.5 text-[10px] font-bold text-amber-900 dark:bg-amber-950/60 dark:text-amber-300">
                                                                            <Star className="h-2.5 w-2.5 fill-amber-500 text-amber-500" />
                                                                            {cafe.rating}
                                                                        </span>
                                                                    )}
                                                                </div>
                                                                <p className="mt-0.5 truncate text-[11px] text-stone-500 dark:text-stone-400">
                                                                    {cafe.area || cafe.address || 'Batam'}
                                                                    {distStr && (
                                                                        <span className="font-semibold text-amber-800 dark:text-amber-400">
                                                                            {' '}• {distStr} dari Anda
                                                                        </span>
                                                                    )}
                                                                </p>
                                                            </div>

                                                            <div className="shrink-0 text-right">
                                                                <span className="inline-flex items-center gap-1 rounded-lg border border-stone-200 bg-stone-50 px-2 py-1 text-[10.5px] font-semibold text-stone-700 transition hover:bg-amber-900 hover:text-white dark:border-stone-700 dark:bg-stone-800 dark:text-stone-300">
                                                                    <span>Lihat Rute</span>
                                                                    <ArrowRight className="h-3 w-3" />
                                                                </span>
                                                            </div>
                                                        </button>
                                                    );
                                                })}

                                                <div className="bg-stone-50/80 p-2 text-center dark:bg-stone-950/60">
                                                    <button
                                                        type="button"
                                                        onClick={handleSearchSubmit}
                                                        className="cf-focus-visible min-h-11 rounded px-2 text-xs font-bold text-amber-900 hover:underline dark:text-amber-400"
                                                    >
                                                        Lihat semua hasil pencarian &quot;{searchQuery}&quot; di peta navigasi →
                                                    </button>
                                                </div>
                                            </div>
                                        ) : (
                                            <div className="p-4 text-center">
                                                <p role="status" className="text-xs text-stone-600 dark:text-stone-400">
                                                    Tidak ditemukan kafe dengan kata kunci &quot;<strong className="text-stone-900 dark:text-stone-200">{searchQuery}</strong>&quot;.
                                                </p>
                                                <p className="mt-1 text-[11px] text-stone-600 dark:text-stone-400">
                                                    Coba cari area populer seperti: Batam Center, Nagoya, Penuin, atau Sukajadi.
                                                </p>
                                            </div>
                                        )}
                                    </div>
                                )}

                                {/* ── Geolocation & Feedback Toast/Banner ── */}
                                {locationStatus && (
                                    <div
                                        className={`mt-2.5 rounded-xl border p-3 text-xs font-medium transition ${
                                            locationStatus.type === 'success'
                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/50 dark:text-emerald-300'
                                                : locationStatus.type === 'warning'
                                                ? 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/50 dark:text-amber-300'
                                                : 'border-blue-200 bg-blue-50 text-blue-900 dark:border-blue-900/60 dark:bg-blue-950/50 dark:text-blue-300'
                                        }`}
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div className="flex items-start gap-2">
                                                {locationStatus.type === 'success' ? (
                                                    <Navigation className="mt-0.5 h-4 w-4 shrink-0 text-emerald-600 dark:text-emerald-400" />
                                                ) : locationStatus.type === 'warning' ? (
                                                    <Crosshair className="mt-0.5 h-4 w-4 shrink-0 text-amber-700 dark:text-amber-400" />
                                                ) : (
                                                    <Loader2 className="mt-0.5 h-4 w-4 shrink-0 animate-spin text-blue-600 dark:text-blue-400" />
                                                )}
                                                <div>
                                                    <p className="leading-snug">{locationStatus.message}</p>
                                                    {locationStatus.type === 'warning' && (
                                                        <div className="mt-2 flex flex-wrap items-center gap-1.5">
                                                            <span className="text-[11px] font-semibold text-stone-600 dark:text-stone-400">
                                                                Pilih area awal Anda di Batam:
                                                            </span>
                                                            {PRESET_AREAS.map((preset) => (
                                                                <button
                                                                    key={preset.name}
                                                                    type="button"
                                                                    onClick={() => handleSelectPreset(preset)}
                                                                    className="rounded-lg border border-amber-300 bg-white px-2 py-0.5 text-[11px] font-bold text-amber-900 shadow-2xs hover:bg-amber-100 dark:border-amber-700 dark:bg-stone-900 dark:text-amber-300 dark:hover:bg-amber-950"
                                                                >
                                                                    {preset.name}
                                                                </button>
                                                            ))}
                                                        </div>
                                                    )}
                                                </div>
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => setLocationStatus(null)}
                                                className="text-stone-400 hover:text-stone-700 dark:hover:text-stone-200"
                                                aria-label="Tutup notifikasi"
                                            >
                                                <X className="h-3.5 w-3.5" />
                                            </button>
                                        </div>
                                    </div>
                                )}
                            </div>

                            {/* ── INTENT ACTIVITY SELECTOR ("Mau ngapain hari ini?") ── */}
                            <div className="mt-8">
                                <div className="flex flex-wrap items-end justify-between gap-2">
                                    <div>
                                        <p className="text-sm font-bold text-stone-950 dark:text-stone-100">
                                            Mau ngapain hari ini?
                                        </p>
                                        <p className="mt-0.5 text-xs text-stone-500 dark:text-stone-400">
                                            Pilih aktivitas, rekomendasi kafe akan otomatis disesuaikan.
                                        </p>
                                    </div>
                                    {selectedIntent && (
                                        <button
                                            type="button"
                                            onClick={() => onIntentChange(null)}
                                            className="text-xs font-semibold text-amber-900 underline-offset-4 hover:underline dark:text-amber-400"
                                        >
                                            Reset pilihan
                                        </button>
                                    )}
                                </div>

                                <div className="mt-3 grid grid-cols-1 gap-2.5 sm:grid-cols-2">
                                    {intents.map((intent) => {
                                        const Icon = intent.icon;
                                        const isSelected = selectedIntent === intent.id;

                                        return (
                                            <motionButton
                                                key={intent.id}
                                                type="button"
                                                onClick={() => onIntentChange(intent.id)}
                                                aria-pressed={isSelected}
                                                whileHover={{ scale: 1.015, y: -2 }}
                                                whileTap={{ scale: 0.985 }}
                                                transition={{ duration: 0.2 }}
                                                className={`group flex items-start gap-3 rounded-2xl border p-3 text-left transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2 dark:focus-visible:ring-amber-400 ${
                                                    isSelected
                                                        ? 'border-amber-900 bg-amber-900 text-white shadow-sm dark:border-amber-600 dark:bg-amber-700'
                                                        : 'border-stone-200 bg-stone-50/80 text-stone-800 hover:border-amber-300 hover:bg-amber-50/70 dark:border-stone-800 dark:bg-stone-950/80 dark:text-stone-100 dark:hover:border-amber-700 dark:hover:bg-amber-950/30'
                                                }`}
                                            >
                                                <span
                                                    className={`mt-0.5 flex h-8 w-8 shrink-0 items-center justify-center rounded-xl ${
                                                        isSelected
                                                            ? 'bg-white/15 text-amber-100'
                                                            : 'bg-white text-amber-900 shadow-sm dark:bg-stone-900 dark:text-amber-400'
                                                    }`}
                                                >
                                                    <Icon className="h-4 w-4" />
                                                </span>
                                                <span className="min-w-0 flex-1">
                                                    <span className="flex items-center justify-between gap-2 text-xs font-bold">
                                                        {intent.label}
                                                        {isSelected && <Check className="h-4 w-4 shrink-0" />}
                                                    </span>
                                                    <span
                                                        className={`mt-1 block text-[11px] leading-4 ${
                                                            isSelected ? 'text-amber-100' : 'text-stone-500 dark:text-stone-400'
                                                        }`}
                                                    >
                                                        {intent.description}
                                                    </span>
                                                </span>
                                            </motionButton>
                                        );
                                    })}
                                </div>
                            </div>
                        </div>

                        {/* Statistik Bawah */}
                        <div className="mt-8">
                            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                                {quickFacts.map((item) => (
                                    <motionDiv
                                        key={item.label}
                                        whileHover={{ y: -2 }}
                                        transition={{ duration: 0.2 }}
                                        className="rounded-2xl border border-stone-200/80 bg-stone-50/80 p-3.5 dark:border-stone-800 dark:bg-stone-950/80"
                                    >
                                        <p className="text-[10px] font-semibold uppercase tracking-wider text-stone-500">{item.label}</p>
                                        <p className="mt-1 text-base font-semibold text-stone-950 dark:text-stone-100">{item.value}</p>
                                    </motionDiv>
                                ))}
                            </div>
                        </div>
                    </motionDiv>

                    {/* ── KOLOM KANAN: PETA INTERAKTIF PREVIEW HERO ── */}
                    <motionDiv
                        id="peta"
                        initial={{ opacity: 0, scale: 0.98 }}
                        animate={{ opacity: 1, scale: 1 }}
                        transition={{ duration: 0.6, delay: 0.15, ease: 'easeOut' }}
                        className="relative flex min-h-125 w-full flex-1 overflow-hidden rounded-3xl border border-stone-200 bg-stone-900 shadow-lg shadow-stone-900/10 lg:col-span-5 lg:min-h-full"
                    >
                        <div className="relative h-full w-full flex-1 overflow-hidden">
                            {heroMapRequested ? (
                                <LazyComponent
                                    load={loadHeroMapPreview}
                                    componentProps={{
                                        mapBounds: stats?.mapBounds,
                                        center: heroCenter,
                                        zoom: heroZoom,
                                        selectedCafe: selectedHeroCafe,
                                        filters: heroViewportFilters,
                                        userLocation,
                                        retryVersion: heroMapRetryVersion,
                                        onSelectCafe: handleSelectSuggestion,
                                        onStatusChange: handleHeroMapStatus,
                                    }}
                                    loadingFallback={<div role="status" aria-live="polite" className="absolute inset-0 flex items-center justify-center bg-stone-900 text-sm text-white">Memuat peta interaktif…</div>}
                                    errorMessage="Peta interaktif belum dapat dimuat. Periksa koneksi lalu coba lagi."
                                />
                            ) : (
                                <div className="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-[radial-gradient(circle_at_center,rgba(120,53,15,0.45),transparent_60%),linear-gradient(135deg,#292524,#0c0a09)] px-6 text-center text-white">
                                    <MapPin className="h-9 w-9 text-amber-300" aria-hidden="true" />
                                    <p className="max-w-xs text-sm font-medium text-stone-200">
                                        Peta interaktif dimuat saat Anda membukanya.
                                    </p>
                                    <button
                                        type="button"
                                        onClick={loadHeroMap}
                                        className="rounded-lg bg-amber-800 px-4 py-2.5 text-xs font-semibold text-white transition hover:bg-amber-700"
                                    >
                                        Buka peta interaktif
                                    </button>
                                </div>
                            )}
                        </div>

                        {/* Top Overlay Badge */}
                        <div className="pointer-events-none absolute left-4 top-4 z-1000 rounded-2xl border border-white/20 bg-stone-950/85 px-4 py-3 backdrop-blur-md sm:left-6 sm:top-6">
                            <p className="flex items-center gap-1.5 text-sm font-semibold text-white">
                                <MapPin className="h-4 w-4 text-amber-400" />
                                {userLocation && !userLocation.isManual
                                    ? 'Posisi Anda Aktif di Peta'
                                    : heroMapRequested
                                      ? `${heroMapStatus.count}${heroMapStatus.limited ? '+' : ''} kafe di area peta`
                                      : `${stats?.cafeCount ?? 0} kafe terdata`}
                            </p>
                            <p className="mt-0.5 text-xs text-stone-300">
                                {userLocation && !userLocation.isManual
                                    ? 'Kafe diurutkan berdasarkan jarak terdekat'
                                    : 'Batam • rating WiFi, harga, dan fasilitas'}
                            </p>
                        </div>

                        {/* Jump to Full Map Action Button on map */}
                        <div className="absolute right-4 top-4 z-1000 sm:right-6 sm:top-6">
                            <button
                                type="button"
                                onClick={scrollToMap}
                                className="inline-flex items-center gap-1.5 rounded-xl border border-white/20 bg-stone-950/85 px-3 py-2 text-xs font-semibold text-white shadow-md backdrop-blur-md transition hover:bg-amber-900"
                            >
                                <span>Peta Lengkap</span>
                                <ArrowRight className="h-3.5 w-3.5 text-amber-400" />
                            </button>
                        </div>
                        {heroMapStatus.error && heroMapRequested && (
                            <div role="alert" className="absolute bottom-4 left-4 z-1000 flex items-center gap-2 rounded-xl bg-stone-950/90 px-3 py-2 text-[11px] text-white">
                                {heroMapStatus.error}
                                <button type="button" onClick={() => setHeroMapRetryVersion((version) => version + 1)} className="font-bold underline">Coba lagi</button>
                            </div>
                        )}
                        {heroMapStatus.limited && (
                            <div className="absolute bottom-4 right-4 z-1000 rounded-xl bg-amber-50 px-3 py-2 text-[11px] font-semibold text-amber-950 shadow">
                                Banyak kafe di area ini. Perbesar peta untuk melihat titik lebih rinci.
                            </div>
                        )}

                        {/* Bottom Overlay Facts */}
                        <div className="pointer-events-none absolute bottom-4 left-4 right-4 z-1000 grid grid-cols-3 gap-2 backdrop-blur-md sm:bottom-6 sm:left-6 sm:right-6 sm:gap-3">
                            {mapFacts.map((f) => (
                                <div key={f.label} className="rounded-xl border border-white/10 bg-stone-950/80 p-3 text-center sm:text-left">
                                    <p className="text-[10px] font-medium uppercase tracking-wider text-stone-300">{f.label}</p>
                                    <p className="mt-0.5 text-base font-bold text-white sm:text-lg">{f.value}</p>
                                </div>
                            ))}
                        </div>
                    </motionDiv>

                </div>
            </div>
        </section>
    );
}
