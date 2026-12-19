import { useEffect, useMemo, useState } from 'react';
import { Coffee, Heart, MapPin, RotateCcw, Search, Star } from 'lucide-react';

const distanceOptions = [1000, 3000, 5000, 10000];

export default function DiscoveryView({
    cafes = [],
    query = '',
    favoriteCafeIds = {},
    favoritePendingIds = new Set(),
    favoriteError = '',
    filters = {},
    onFiltersChange,
    onToggleFavorite,
    isLoading = false,
    loadError = '',
    loadMoreError = '',
    hasMore = false,
    isLoadingMore = false,
    onLoadMore,
    onRetry,
    onOrderCafe,
    onReserveCafe,
}) {
    const cafeRecords = Array.isArray(cafes) ? cafes : [];
    const [locationLoading, setLocationLoading] = useState(false);
    const [locationError, setLocationError] = useState('');
    const [openNowOnly, setOpenNowOnly] = useState(filters.open_now ?? true);
    const [emptySeatsOnly, setEmptySeatsOnly] = useState(filters.available_table ?? false);

    useEffect(() => {
        setOpenNowOnly(filters.open_now ?? true);
        setEmptySeatsOnly(filters.available_table ?? false);
    }, [filters.available_table, filters.open_now]);

    const activeFilterCount = useMemo(() => (
        Number(Boolean(filters.open_now))
        + Number(Boolean(filters.available_table))
        + Number(Boolean(filters.radius))
    ), [filters.available_table, filters.open_now, filters.radius]);

    const updateFilters = (next) => onFiltersChange?.({
        ...filters,
        ...next,
    });

    const updateRadius = (radius) => {
        setLocationError('');
        const applyRadius = (latitude, longitude) => {
            updateFilters({ from_lat: latitude, from_lng: longitude, radius });
        };

        if (filters.from_lat != null && filters.from_lng != null) {
            applyRadius(filters.from_lat, filters.from_lng);
            return;
        }

        if (!navigator.geolocation) {
            setLocationError('Browser ini tidak mendukung lokasi perangkat.');
            return;
        }

        setLocationLoading(true);
        navigator.geolocation.getCurrentPosition(
            ({ coords }) => {
                applyRadius(coords.latitude, coords.longitude);
                setLocationLoading(false);
            },
            () => {
                setLocationError('Izinkan akses lokasi untuk memakai filter jarak.');
                setLocationLoading(false);
            },
            { timeout: 8000, maximumAge: 60000 },
        );
    };

    const clearFilters = () => {
        setOpenNowOnly(false);
        setEmptySeatsOnly(false);
        setLocationError('');
        updateFilters({ open_now: false, available_table: false, from_lat: undefined, from_lng: undefined, radius: undefined });
    };

    const updateSort = (sort) => updateFilters({ sort });

    if (isLoading) {
        return (
            <div role="status" aria-live="polite" className="space-y-4">
                <span className="sr-only">Memuat daftar kafe…</span>
                {[1, 2, 3].map((item) => <div key={item} className="h-44 animate-pulse rounded-3xl border border-stone-200 bg-white" />)}
            </div>
        );
    }

    if (loadError) {
        return (
            <section className="rounded-3xl border border-rose-200 bg-white p-6 text-center sm:p-8">
                <p role="alert" className="text-sm text-rose-800">{loadError}</p>
                <button type="button" onClick={onRetry} className="mt-4 min-h-11 rounded-xl bg-[#56311F] px-4 py-2 text-sm font-semibold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">Coba lagi</button>
            </section>
        );
    }

    return (
        <div className="space-y-5">
            <section className="rounded-3xl border border-[#EFEAE3] bg-white p-4 shadow-xs sm:p-5">
                <div className="flex flex-wrap items-center gap-2.5">
                    <label htmlFor="visitor-distance-filter" className="sr-only">Jarak pencarian</label>
                    <select
                        id="visitor-distance-filter"
                        value={filters.radius || ''}
                        onChange={(event) => event.target.value
                            ? updateRadius(Number(event.target.value))
                            : updateFilters({ from_lat: undefined, from_lng: undefined, radius: undefined })}
                        disabled={locationLoading}
                        className="min-h-11 min-w-40 rounded-full border border-stone-200 bg-stone-50 px-3.5 text-sm font-semibold text-stone-700 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800"
                    >
                        <option value="">Semua jarak</option>
                        {distanceOptions.map((radius) => <option key={radius} value={radius}>{`Dalam ${radius / 1000} km`}</option>)}
                    </select>

                    <button
                        type="button"
                        aria-pressed={openNowOnly}
                        onClick={() => {
                            const next = !openNowOnly;
                            setOpenNowOnly(next);
                            updateFilters({ open_now: next, available_table: emptySeatsOnly });
                        }}
                        className={`min-h-11 rounded-full px-4 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 ${openNowOnly ? 'bg-[#56311F] text-white' : 'border border-stone-200 bg-white text-stone-700 hover:bg-stone-50'}`}
                    >
                        Buka sekarang
                    </button>
                    <button
                        type="button"
                        aria-pressed={emptySeatsOnly}
                        onClick={() => {
                            const next = !emptySeatsOnly;
                            setEmptySeatsOnly(next);
                            updateFilters({ open_now: openNowOnly, available_table: next });
                        }}
                        className={`min-h-11 rounded-full px-4 text-sm font-semibold focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 ${emptySeatsOnly ? 'bg-[#56311F] text-white' : 'border border-stone-200 bg-white text-stone-700 hover:bg-stone-50'}`}
                    >
                        Meja tersedia
                    </button>

                    {activeFilterCount > 0 && (
                        <button type="button" onClick={clearFilters} className="inline-flex min-h-11 items-center gap-2 rounded-full px-3 text-sm font-semibold text-[#56311F] hover:bg-amber-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">
                            <RotateCcw aria-hidden="true" className="h-4 w-4" />
                            Hapus filter ({activeFilterCount})
                        </button>
                    )}

                    <label htmlFor="visitor-cafe-sort" className="ml-auto text-sm font-medium text-stone-600">Urutkan</label>
                    <select
                        id="visitor-cafe-sort"
                        aria-label="Urutkan hasil kafe"
                        value={filters.sort === 'relevance' && !query.trim() ? 'rating' : filters.sort || (query.trim() ? 'relevance' : 'rating')}
                        onChange={(event) => updateSort(event.target.value)}
                        className="min-h-11 rounded-xl border border-stone-200 bg-white px-3 text-sm font-semibold text-stone-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800"
                    >
                        <option value="relevance" disabled={!query.trim()}>Paling relevan</option>
                        <option value="rating">Rating tertinggi</option>
                        <option value="name">Nama A–Z</option>
                        <option value="distance" disabled={filters.from_lat == null || filters.from_lng == null}>Jarak terdekat</option>
                    </select>
                </div>
                {locationLoading && <p role="status" aria-live="polite" className="mt-3 text-sm text-stone-600">Meminta izin lokasi…</p>}
                {locationError && <p role="alert" className="mt-3 text-sm text-rose-700">{locationError}</p>}
                {favoriteError && <p role="alert" className="mt-3 text-sm text-rose-700">{favoriteError}</p>}
                {filters.radius && <p className="mt-3 text-xs text-stone-500">Hasil dibatasi dalam radius {filters.radius / 1000} km dari lokasi yang dipilih.</p>}
            </section>

            <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 className="text-xl font-bold tracking-tight text-stone-900 sm:text-2xl">Jelajahi kafe</h1>
                    <p className="mt-1 text-sm text-stone-600">
                        {query.trim() ? `Hasil untuk “${query.trim()}”` : 'Rekomendasi dan hasil pencarian kafe publik.'}
                        {' '}Menampilkan {cafeRecords.length} kafe pada halaman ini.
                    </p>
                </div>
                {hasMore && <p className="text-xs text-stone-500">Masih ada hasil berikutnya.</p>}
            </div>

            {cafeRecords.length === 0 ? (
                <section className="rounded-3xl border border-dashed border-[#DFD6CB] bg-white p-8 text-center sm:p-10">
                    <Search aria-hidden="true" className="mx-auto mb-3 h-8 w-8 text-stone-400" />
                    <h2 className="text-base font-bold text-stone-900">Belum ada kafe yang cocok</h2>
                    <p className="mt-1 text-sm text-stone-600">Ubah kata pencarian atau hapus beberapa filter untuk melihat hasil lain.</p>
                    {activeFilterCount > 0 && <button type="button" onClick={clearFilters} className="mt-4 min-h-11 rounded-xl border border-stone-300 px-4 text-sm font-semibold text-stone-800 hover:bg-stone-50">Hapus semua filter</button>}
                </section>
            ) : (
                <div className="grid grid-cols-1 gap-4 xl:grid-cols-2">
                    {cafeRecords.map((cafe) => {
                        const isFavorite = Boolean(favoriteCafeIds[cafe.id]);
                        const favoritePending = favoritePendingIds?.has?.(cafe.id) || favoritePendingIds?.has?.(Number(cafe.id));
                        const image = cafe.image || cafe.image_url || '/images/cafe-placeholder.svg';
                        const amenities = (cafe.tags || []).filter(Boolean).slice(0, 4);
                        const price = cafe.avgPrice || cafe.price_range || (cafe.price_min || cafe.price_max
                            ? `${cafe.price_min ? `Rp${Number(cafe.price_min).toLocaleString('id-ID')}` : ''}${cafe.price_min && cafe.price_max ? '–' : ''}${cafe.price_max ? `Rp${Number(cafe.price_max).toLocaleString('id-ID')}` : ''}`
                            : null);

                        return (
                            <article key={cafe.id} className="overflow-hidden rounded-3xl border border-[#EFEAE3] bg-white shadow-xs">
                                <div className="flex min-h-40 flex-col sm:flex-row">
                                    <div className="relative h-48 shrink-0 bg-stone-100 sm:h-auto sm:w-40 lg:w-48">
                                        <img
                                            src={image}
                                            srcSet={cafe.image_srcset || undefined}
                                            sizes="(max-width: 639px) 100vw, (max-width: 1279px) 40vw, 24rem"
                                            alt={cafe.name || 'Foto kafe'}
                                            width={cafe.image_width ?? undefined}
                                            height={cafe.image_height ?? undefined}
                                            loading="lazy"
                                            className="h-full min-h-40 w-full object-cover"
                                            onError={(event) => {
                                                if (event.currentTarget.dataset.fallbackApplied) return;
                                                event.currentTarget.dataset.fallbackApplied = 'true';
                                                event.currentTarget.removeAttribute('srcset');
                                                event.currentTarget.src = '/images/cafe-placeholder.svg';
                                            }}
                                        />
                                        <span className={`absolute left-3 top-3 rounded-full px-3 py-1 text-xs font-bold ${cafe.isOpen ? 'bg-emerald-700 text-white' : 'bg-stone-900/85 text-white'}`}>
                                            {cafe.isOpen ? 'Beroperasi' : 'Tidak beroperasi'}
                                        </span>
                                        <button
                                            type="button"
                                            aria-label={isFavorite ? `Hapus ${cafe.name} dari favorit` : `Tambahkan ${cafe.name} ke favorit`}
                                            aria-pressed={isFavorite}
                                            aria-busy={Boolean(favoritePending)}
                                            disabled={Boolean(favoritePending)}
                                            onClick={() => onToggleFavorite?.(cafe.id)}
                                            className="absolute right-3 top-3 inline-flex min-h-11 min-w-11 items-center justify-center rounded-full bg-white/95 text-rose-600 shadow-sm focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 disabled:cursor-wait disabled:opacity-60"
                                        >
                                            <Heart aria-hidden="true" className={`h-5 w-5 ${isFavorite ? 'fill-rose-600' : ''}`} />
                                        </button>
                                    </div>

                                    <div className="flex min-w-0 flex-1 flex-col p-4 sm:p-5">
                                        <div className="flex items-start justify-between gap-3">
                                            <div className="min-w-0">
                                                <h2 className="break-words text-lg font-bold leading-snug text-stone-900">{cafe.name}</h2>
                                                <p className="mt-1 flex items-start gap-1.5 text-sm text-stone-600">
                                                    <MapPin aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0 text-stone-500" />
                                                    <span className="break-words">{cafe.address || cafe.area || 'Alamat belum tersedia'}</span>
                                                </p>
                                            </div>
                                            <div className="shrink-0 text-right text-sm">
                                                {cafe.rating != null ? (
                                                    <span className="inline-flex items-center gap-1 font-bold text-amber-900"><Star aria-hidden="true" className="h-4 w-4 fill-amber-500 text-amber-500" />{Number(cafe.rating).toFixed(1)}</span>
                                                ) : <span className="text-xs text-stone-500">Belum ada rating</span>}
                                                {cafe.reviewsCount > 0 && <span className="mt-1 block text-xs text-stone-500">{cafe.reviewsCount} ulasan</span>}
                                            </div>
                                        </div>

                                        <div className="mt-3 flex flex-wrap gap-2">
                                            {amenities.map((tag, index) => {
                                                const label = typeof tag === 'string' ? tag : tag?.label;
                                                return label ? <span key={`${label}-${index}`} className="rounded-lg border border-stone-200 bg-[#FAF8F5] px-2.5 py-1 text-xs text-stone-700">{label}</span> : null;
                                            })}
                                            {cafe.distance_formatted && <span className="rounded-lg bg-stone-100 px-2.5 py-1 text-xs text-stone-700">{cafe.distance_formatted}</span>}
                                        </div>

                                        <div className="mt-auto flex flex-col gap-3 border-t border-stone-100 pt-4 sm:flex-row sm:items-center sm:justify-between sm:gap-2 sm:pt-5">
                                            <p className="text-xs text-stone-600">{price ? `Kisaran harga: ${price}` : 'Kisaran harga belum tersedia'}</p>
                                            <div className="grid grid-cols-1 gap-2 min-[420px]:grid-cols-2">
                                                <button type="button" onClick={() => onOrderCafe?.(cafe)} className="min-h-11 rounded-xl bg-[#56311F] px-3 text-sm font-bold text-white hover:bg-[#432516] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">Cek menu & pesan</button>
                                                <button type="button" onClick={() => onReserveCafe?.(cafe)} className="min-h-11 rounded-xl border border-stone-300 bg-white px-3 text-sm font-bold text-stone-800 hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">Cek reservasi</button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </article>
                        );
                    })}
                </div>
            )}

            {hasMore && (
                <div className="text-center">
                    <button type="button" onClick={onLoadMore} disabled={isLoadingMore} className="min-h-11 rounded-full border border-stone-300 bg-white px-6 text-sm font-bold text-stone-800 hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 disabled:cursor-wait disabled:opacity-60">
                        {isLoadingMore ? 'Memuat kafe…' : 'Muat hasil berikutnya'}
                    </button>
                    {isLoadingMore && <p role="status" aria-live="polite" className="mt-2 text-sm text-stone-600">Memuat halaman berikutnya…</p>}
                    {loadMoreError && <div className="mt-3" role="alert"><p className="text-sm text-rose-800">{loadMoreError}</p><button type="button" onClick={onLoadMore} className="mt-1 min-h-11 px-3 text-sm font-semibold text-[#56311F] underline">Coba lagi</button></div>}
                </div>
            )}
        </div>
    );
}
