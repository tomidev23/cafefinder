import { Star } from 'lucide-react';

export default function LeaderboardView({
    cafes = [],
    query = '',
    filters = {},
    onFiltersChange,
    isLoading = false,
    loadError = '',
    hasMore = false,
    isLoadingMore = false,
    loadMoreError = '',
    onLoadMore,
    onRetry,
    onOrderCafe,
    onReserveCafe,
}) {
    const records = Array.isArray(cafes) ? cafes : [];
    const sort = filters.sort === 'relevance' && !query.trim()
        ? 'rating'
        : filters.sort || (query.trim() ? 'relevance' : 'rating');

    if (isLoading) {
        return <div role="status" aria-live="polite" className="rounded-3xl border border-stone-200 bg-white p-8 text-center text-sm text-stone-600">Memuat daftar kafe…</div>;
    }

    if (loadError) {
        return <section className="rounded-3xl border border-rose-200 bg-white p-6 text-center"><p role="alert" className="text-sm text-rose-800">{loadError}</p><button type="button" onClick={onRetry} className="mt-4 min-h-11 rounded-xl bg-[#56311F] px-4 text-sm font-semibold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">Coba lagi</button></section>;
    }

    return (
        <section className="space-y-5">
            <header className="rounded-3xl border border-[#EFEAE3] bg-white p-5 sm:p-7">
                <h1 className="text-2xl font-bold tracking-tight text-stone-900">Peringkat berdasarkan rating</h1>
                <p className="mt-2 max-w-2xl text-sm leading-relaxed text-stone-600">
                    Daftar ini memakai rating yang tersedia pada data kafe. Peringkat bukan hasil voting mingguan atau kurasi independen.
                    {query.trim() ? ` Pencarian: “${query.trim()}”.` : ''}
                </p>
                <div className="mt-4 flex flex-wrap items-center gap-3">
                    <label htmlFor="visitor-rating-sort" className="text-sm font-medium text-stone-700">Urutkan hasil</label>
                    <select
                        id="visitor-rating-sort"
                        value={sort}
                        onChange={(event) => onFiltersChange?.({ ...filters, sort: event.target.value })}
                        className="min-h-11 rounded-xl border border-stone-300 bg-white px-3 text-sm font-semibold text-stone-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800"
                    >
                        <option value="relevance" disabled={!query.trim()}>Paling relevan</option>
                        <option value="rating">Rating tertinggi</option>
                        <option value="name">Nama A–Z</option>
                        <option value="distance" disabled={filters.from_lat == null || filters.from_lng == null}>Jarak terdekat</option>
                    </select>
                    <span className="text-xs text-stone-500">{records.length} kafe pada halaman ini</span>
                </div>
            </header>

            {records.length === 0 ? (
                <div className="rounded-3xl border border-dashed border-[#DFD6CB] bg-white p-8 text-center sm:p-10">
                    <h2 className="font-bold text-stone-900">Belum ada hasil</h2>
                    <p className="mt-1 text-sm text-stone-600">Coba ubah pencarian atau filter yang dipilih.</p>
                </div>
            ) : (
                <ol className="space-y-3">
                    {records.map((cafe, index) => (
                        <li key={cafe.id} className="flex flex-col gap-4 rounded-2xl border border-stone-200 bg-white p-4 sm:flex-row sm:items-center sm:p-5">
                            <span className="flex h-10 w-10 shrink-0 items-center justify-center rounded-full bg-[#F6EFE6] text-sm font-bold text-[#56311F]" aria-label={`Urutan ${index + 1}`}>
                                {index + 1}
                            </span>
                            <img
                                src={cafe.image || cafe.image_url || '/images/cafe-placeholder.svg'}
                                srcSet={cafe.image_srcset || undefined}
                                sizes="80px"
                                alt=""
                                width={cafe.image_width ?? undefined}
                                height={cafe.image_height ?? undefined}
                                loading="lazy"
                                className="hidden h-16 w-20 shrink-0 rounded-xl bg-stone-100 object-cover sm:block"
                                onError={(event) => {
                                    if (event.currentTarget.dataset.fallbackApplied) return;
                                    event.currentTarget.dataset.fallbackApplied = 'true';
                                    event.currentTarget.removeAttribute('srcset');
                                    event.currentTarget.src = '/images/cafe-placeholder.svg';
                                }}
                            />
                            <div className="min-w-0 flex-1">
                                <h2 className="break-words font-bold text-stone-900">{cafe.name}</h2>
                                <p className="mt-1 break-words text-sm text-stone-600">{cafe.area || cafe.address || 'Lokasi belum tersedia'}</p>
                                <p className="mt-1 text-xs text-stone-500">{cafe.reviewsCount > 0 ? `${cafe.reviewsCount} ulasan` : 'Belum ada ulasan'}</p>
                            </div>
                            <div className="flex flex-wrap items-center justify-between gap-3 sm:justify-end">
                                <span className="inline-flex items-center gap-1 rounded-lg bg-amber-50 px-2.5 py-1.5 text-sm font-bold text-amber-900">
                                    <Star aria-hidden="true" className="h-4 w-4 fill-amber-500 text-amber-500" />
                                    {cafe.rating == null ? 'Belum ada rating' : Number(cafe.rating).toFixed(1)}
                                </span>
                                <div className="flex gap-2">
                                    <button type="button" onClick={() => onOrderCafe?.(cafe)} className="min-h-11 rounded-xl bg-[#56311F] px-3 text-sm font-semibold text-white focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">Cek menu</button>
                                    <button type="button" onClick={() => onReserveCafe?.(cafe)} className="min-h-11 rounded-xl border border-stone-300 px-3 text-sm font-semibold text-stone-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800">Cek reservasi</button>
                                </div>
                            </div>
                        </li>
                    ))}
                </ol>
            )}

            {hasMore && <div className="text-center">
                <button type="button" onClick={onLoadMore} disabled={isLoadingMore} className="min-h-11 rounded-full border border-stone-300 bg-white px-6 text-sm font-bold text-stone-800 hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 disabled:opacity-60">{isLoadingMore ? 'Memuat…' : 'Muat hasil berikutnya'}</button>
                {isLoadingMore && <p role="status" aria-live="polite" className="mt-2 text-sm text-stone-600">Memuat halaman berikutnya…</p>}
                {loadMoreError && <p role="alert" className="mt-2 text-sm text-rose-800">{loadMoreError}</p>}
            </div>}
        </section>
    );
}
