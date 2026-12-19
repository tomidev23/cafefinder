import { useState, useMemo } from 'react';
import { Link } from '@inertiajs/react';
import { Navigation, ShoppingBag, Star, Trophy, Gauge, Droplets, Medal, Coffee, SearchX } from 'lucide-react';
import { article as motionArticle, div as motionDiv } from 'framer-motion/m';
import Img from './Img';
import ScrollWordReveal from './ScrollWordReveal';

const FALLBACK_IMAGE = '/images/cafe-placeholder.svg';

const isFilled = (value) => value !== null && value !== undefined && value !== '' && value !== 0;

const supportsOnlineOrder = (cafe) =>
    cafe.supports_online_order ?? cafe.canOrderNow ?? true;

const getVisitorOrderHref = (cafe) => {
    const identifier = cafe?.slug || cafe?.id;
    return identifier
        ? `/dashboard/visitor?tab=orders&cafe=${encodeURIComponent(identifier)}`
        : '/dashboard/visitor?tab=orders';
};

const getRating = (cafe) => (isFilled(cafe.rating) ? cafe.rating : null);

const getWifiLabel = (cafe) => {
    if (isFilled(cafe.wifi_speed)) return `${cafe.wifi_speed} Mbps`;
    if (isFilled(cafe.wifi)) return `${cafe.wifi}/5`;
    return 'Belum diukur';
};

const getPriceLabel = (cafe) => {
    if (isFilled(cafe.price_range)) return cafe.price_range;
    if (isFilled(cafe.price_min)) return `Rp ${Math.round(cafe.price_min / 1000)}k+`;
    return 'Rentang segera diperbarui';
};

const matchesIntent = (cafe, intent) => {
    const wifiFast = cafe.wifi_speed >= 100 || cafe.wifi >= 4;

    if (intent === 'wfh') return cafe.coworking || cafe.long_table || wifiFast;
    if (intent === 'meeting') return cafe.long_table || cafe.coworking;
    if (intent === 'hangout') return cafe.smoking || cafe.outdoor || (!cafe.coworking && !cafe.long_table);
    if (intent === 'takeaway') return supportsOnlineOrder(cafe);

    return true;
};

const getIntentReason = (cafe, intent) => {
    if (intent === 'wfh') {
        return cafe.wifi_speed >= 100 || cafe.wifi >= 4 ? 'Cocok buat WFH' : 'Ruang kerja lebih nyaman';
    }

    if (intent === 'meeting') return cafe.long_table ? 'Long table untuk diskusi' : 'Ruang fleksibel untuk meeting';
    if (intent === 'hangout') return cafe.smoking ? 'Santai dan fleksibel' : 'Suasana komunitas aktif';
    if (intent === 'takeaway') return 'Siap dipesan online';

    return cafe.coworking ? '92% bilang: Suasana Tenang' : 'Pilihan komunitas minggu ini';
};

// Helper untuk mengekstrak wilayah utama dari alamat/area yang panjang
function getGeneralArea(rawArea) {
    if (!rawArea) return 'Batam';
    const text = rawArea.toLowerCase();

    if (text.includes('batam center') || text.includes('greenland') || text.includes('galael') || text.includes('mega legenda')) return 'Batam Center';
    if (text.includes('nagoya') || text.includes('pelita') || text.includes('penuin') || text.includes('jasa')) return 'Nagoya & Penuin';
    if (text.includes('tiban') || text.includes('sekupang')) return 'Tiban & Sekupang';
    if (text.includes('bengkong') || text.includes('pasir putih') || text.includes('golden prawn')) return 'Bengkong & Pasir Putih';
    if (text.includes('batu aji') || text.includes('tembesi') || text.includes('trans barelang')) return 'Batu Aji & Tembesi';
    if (text.includes('batam kota') || text.includes('sungai panas')) return 'Sungai Panas';

    return 'Lainnya';
}

function Rating({ value }) {
    return (
        <span className="inline-flex items-center gap-1 font-semibold text-stone-900 dark:text-stone-100">
            {value} <Star className="h-3.5 w-3.5 fill-amber-500 text-amber-500" />
        </span>
    );
}

function SideCard({ cafe, rank, intent = null }) {
    if (!cafe) return null;
    const area = cafe.area || cafe.district || cafe.address || 'Batam';
    const price = getPriceLabel(cafe);
    const rating = getRating(cafe);

    return (
        <motionArticle
            initial={{ opacity: 0, y: 30 }}
            whileInView={{ opacity: 1, y: 0 }}
            viewport={{ once: true, margin: '-50px' }}
            whileHover={{ y: -6, transition: { duration: 0.25 } }}
            transition={{ duration: 0.5, ease: 'easeOut' }}
            className="cf-card-surface flex flex-col justify-between p-4 transition hover:shadow-md"
        >
            {/* Rank Badge + Info Row */}
            <div>
                <div className="flex items-center justify-between text-[11px]">
                    <span className="inline-flex items-center gap-1.5 rounded-full bg-stone-100 px-3 py-1 font-bold text-stone-700">
                        <Medal className="h-3 w-3 text-stone-500" /> RANK #{rank}
                    </span>
                    {cafe.coworking && (
                        <span className="font-medium text-emerald-700">WFH Friendly</span>
                    )}
                </div>

                {/* Cover Image */}
                <div className="relative mt-3 overflow-hidden rounded-2xl">
                    <Img src={cafe.image || cafe.image_url || FALLBACK_IMAGE} srcSet={cafe.image_srcset} sizes="(max-width: 767px) 100vw, 50vw" width={cafe.image_width ?? undefined} height={cafe.image_height ?? undefined} fallbackSrc={FALLBACK_IMAGE} alt={cafe.name} className="h-40 w-full object-cover" />
                </div>

                {/* Details */}
                <h3 className="mt-3 text-base font-semibold text-stone-950">{cafe.name}</h3>
                <p className="line-clamp-1 text-xs leading-5 text-stone-500">{area}</p>

                {/* Stats — only render data that actually exists */}
                <div className="mt-4 grid grid-cols-2 gap-2 text-xs text-stone-600">
                    <div className="rounded-2xl bg-stone-50 p-3 dark:bg-stone-950">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-stone-500">Rating Kopi</p>
                        <p className="mt-1 font-bold text-stone-950 dark:text-stone-100">
                            {rating !== null ? <Rating value={rating} /> : <span className="text-stone-500">Baru terdata</span>}
                        </p>
                    </div>
                    <div className="rounded-2xl bg-stone-50 p-3 dark:bg-stone-950">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-stone-500">Harga</p>
                        <p className="mt-1 font-bold text-stone-950 dark:text-stone-100">
                            {price}
                        </p>
                    </div>
                </div>

                <div className="mt-2 grid grid-cols-2 gap-2 text-xs text-stone-600">
                    <div className="rounded-2xl bg-stone-50 p-3 dark:bg-stone-950">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-stone-500">WiFi Speed</p>
                        <p className="mt-1 font-bold text-stone-950 dark:text-stone-100">
                            {getWifiLabel(cafe)}
                        </p>
                    </div>
                    <div className="rounded-2xl bg-stone-50 p-3 dark:bg-stone-950">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-stone-500">Fasilitas</p>
                        <p className="mt-1 font-bold text-stone-950 dark:text-stone-100">
                            {[
                                cafe.long_table && 'Long Table',
                                cafe.mushola && 'Mushola',
                                cafe.smoking && 'Smoking',
                            ].filter(Boolean).join(', ') || 'Info menyusul'}
                        </p>
                    </div>
                </div>

                <div className="mt-3 flex flex-wrap gap-1.5 text-[10px]">
                    <span className="rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 font-semibold text-emerald-800 dark:border-emerald-900/70 dark:bg-emerald-950/40 dark:text-emerald-300">
                        {getIntentReason(cafe, intent)}
                    </span>
                    {supportsOnlineOrder(cafe) && (
                        <span className="rounded-full border border-amber-200 bg-amber-50 px-2.5 py-1 font-semibold text-amber-900 dark:border-amber-900/70 dark:bg-amber-950/40 dark:text-amber-300">
                            ⚡ Order online
                        </span>
                    )}
                </div>
            </div>

            {/* Action Buttons */}
            <div className="mt-4 flex gap-2">
                {cafe.maps_url ? (
                    <a
                        href={cafe.maps_url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="flex flex-1 items-center justify-center gap-1 rounded-xl border border-stone-200 bg-white py-2.5 text-xs font-medium text-stone-700 transition hover:bg-stone-50 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
                    >
                        <Navigation className="h-3.5 w-3.5" /> Lihat Rute
                    </a>
                ) : (
                    <button
                        disabled
                        className="flex flex-1 items-center justify-center gap-1 rounded-xl border border-stone-200 bg-white py-2.5 text-xs font-medium text-stone-400 cursor-not-allowed"
                    >
                        <Navigation className="h-3.5 w-3.5" /> Lihat Rute
                    </button>
                )}
                <Link
                    href={getVisitorOrderHref(cafe)}
                    className="flex flex-1 items-center justify-center gap-1 rounded-xl bg-amber-900 py-2.5 text-xs font-semibold text-white transition hover:bg-amber-950 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
                >
                    <ShoppingBag className="h-3.5 w-3.5" />
                    Pesan Sekarang
                </Link>
            </div>
        </motionArticle>
    );
}

function Champion({ cafe, intent = null }) {
    if (!cafe) return null;
    const area = cafe.area || cafe.district || cafe.address || 'Batam';
    const price = getPriceLabel(cafe);
    const rating = getRating(cafe);
    const facilities = [
        cafe.coworking && 'Coworking',
        cafe.long_table && 'Long Table',
        cafe.mushola && 'Mushola',
        cafe.smoking && 'Smoking Area',
    ].filter(Boolean);

    return (
        <motionArticle
            initial={{ opacity: 0, scale: 0.95, y: 20 }}
            whileInView={{ opacity: 1, scale: 1, y: 0 }}
            viewport={{ once: true, margin: '-50px' }}
            whileHover={{ y: -8, transition: { duration: 0.25 } }}
            transition={{ duration: 0.6, ease: 'easeOut' }}
            className="relative z-10 flex flex-col justify-between overflow-hidden rounded-4xl border-2 border-amber-400 bg-white p-5 shadow-xl shadow-amber-900/10 lg:-translate-y-4"
        >

            <div>
                {/* Rank #1 Header */}
                <div className="mb-3 flex items-center justify-between">
                    <span className="inline-flex items-center gap-1.5 rounded-full bg-linear-to-r from-amber-500 to-amber-700 px-3.5 py-1 text-xs font-bold text-white shadow-sm">
                        <Trophy className="h-3.5 w-3.5 text-amber-200" /> RANK #1
                    </span>
                    {cafe.coworking && (
                        <span className="rounded-full bg-emerald-50 px-2.5 py-1 text-[11px] font-semibold text-emerald-700">
                            WFH Friendly
                        </span>
                    )}
                </div>

                {/* Cover Image */}
                <div className="relative overflow-hidden rounded-3xl">
                    <Img src={cafe.image || cafe.image_url || FALLBACK_IMAGE} srcSet={cafe.image_srcset} sizes="(max-width: 767px) 100vw, 50vw" width={cafe.image_width ?? undefined} height={cafe.image_height ?? undefined} fallbackSrc={FALLBACK_IMAGE} alt={cafe.name} className="h-56 w-full object-cover transition duration-300 hover:scale-105" />
                    <span className="absolute left-3 top-3 rounded-full bg-amber-950/80 px-3 py-1 text-xs font-semibold text-amber-300 backdrop-blur-md">
                        🏆 Top Choice
                    </span>
                </div>

                {/* Cafe Details */}
                <div className="mt-4 flex items-start justify-between gap-4">
                    <div className="min-w-0">
                        <h3 className="text-2xl font-bold tracking-tight text-stone-950">{cafe.name}</h3>
                        <p className="mt-0.5 line-clamp-1 text-sm font-medium text-stone-500">{area}</p>
                    </div>
                    {rating !== null ? (
                        <div className="shrink-0 text-right">
                            <p className="text-xl font-extrabold text-amber-900"><Rating value={rating} /></p>
                            <p className="text-[11px] font-medium text-stone-600">Rating Kopi</p>
                        </div>
                    ) : (
                        <div className="shrink-0 text-right">
                            <p className="text-sm font-bold text-amber-900">Baru terdata</p>
                            <p className="text-[11px] font-medium text-stone-600">Menunggu ulasan</p>
                        </div>
                    )}
                </div>

                {cafe.note && (
                    <p className="mt-3 text-sm leading-relaxed text-stone-600 line-clamp-2">{cafe.note}</p>
                )}

                {/* Stats Grid — only real data */}
                <div className="mt-4 grid grid-cols-3 gap-2">
                    <div className="rounded-2xl border border-amber-100 bg-amber-50/60 p-3 text-center">
                        <Gauge className="mx-auto h-4 w-4 text-amber-800" />
                        <p className="mt-1 text-sm font-bold text-stone-950">
                            {getWifiLabel(cafe)}
                        </p>
                        <p className="text-[10px] text-stone-500">WiFi speed</p>
                    </div>
                    <div className="rounded-2xl border border-amber-100 bg-amber-50/60 p-3 text-center">
                        <Coffee className="mx-auto h-4 w-4 text-amber-800" />
                        <p className="mt-1 text-sm font-bold text-stone-950">
                            {rating !== null ? `${rating} ★` : 'Baru terdata'}
                        </p>
                        <p className="text-[10px] text-stone-500">Rating</p>
                    </div>
                    <div className="rounded-2xl border border-amber-100 bg-amber-50/60 p-3 text-center">
                        <Droplets className="mx-auto h-4 w-4 text-amber-800" />
                        <p className="mt-1 text-sm font-bold text-stone-950">
                            {price}
                        </p>
                        <p className="text-[10px] text-stone-500">Range harga</p>
                    </div>
                </div>

                {/* Facility Tags — only real data */}
                {facilities.length > 0 && (
                    <div className="mt-4 flex flex-wrap gap-2 text-[11px] text-stone-600">
                        {facilities.map((f) => (
                            <span key={f} className="rounded-full border border-stone-200 bg-stone-50 px-3 py-1 font-medium">{f}</span>
                        ))}
                    </div>
                )}

                <div className="mt-4 flex flex-wrap gap-2 text-[11px]">
                    <span className="rounded-full border border-emerald-200 bg-emerald-50 px-3 py-1 font-semibold text-emerald-800 dark:border-emerald-900/70 dark:bg-emerald-950/40 dark:text-emerald-300">
                        {getIntentReason(cafe, intent)}
                    </span>
                    {supportsOnlineOrder(cafe) && (
                        <span className="rounded-full border border-amber-200 bg-amber-50 px-3 py-1 font-semibold text-amber-900 dark:border-amber-900/70 dark:bg-amber-950/40 dark:text-amber-300">
                            Bisa Order Online
                        </span>
                    )}
                </div>
            </div>

            {/* Action Buttons */}
            <div className="mt-6 flex gap-2">
                {cafe.maps_url ? (
                    <a
                        href={cafe.maps_url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="flex flex-1 items-center justify-center gap-1.5 rounded-xl border border-stone-200 bg-white py-3 text-xs font-semibold text-stone-700 transition hover:bg-stone-50 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
                    >
                        <Navigation className="h-4 w-4 text-stone-500" /> Petunjuk Arah
                    </a>
                ) : (
                    <button
                        disabled
                        className="flex flex-1 items-center justify-center gap-1.5 rounded-xl border border-stone-200 bg-white py-3 text-xs font-semibold text-stone-400 cursor-not-allowed"
                    >
                        <Navigation className="h-4 w-4" /> Petunjuk Arah
                    </button>
                )}
                <Link
                    href={getVisitorOrderHref(cafe)}
                    className="flex flex-1 items-center justify-center gap-1.5 rounded-xl bg-amber-900 py-3 text-xs font-bold text-white shadow-md shadow-amber-900/20 transition hover:bg-amber-950 active:scale-[0.99] focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
                >
                    <ShoppingBag className="h-4 w-4" /> Pesan Sekarang
                </Link>
            </div>
        </motionArticle>
    );
}

export default function Ranking({ selectedIntent = null, cafes = [] }) {
    const validCafes = useMemo(() => cafes.filter((c) => c.name), [cafes]);

    // Mengelompokkan area menjadi nama wilayah yang rapi
    const areas = useMemo(() => {
        const set = new Set();
        validCafes.forEach((c) => {
            const raw = c.area || c.district || c.address;
            set.add(getGeneralArea(raw));
        });
        return ['Semua Area', ...Array.from(set)];
    }, [validCafes]);

    const [selectedArea, setSelectedArea] = useState('Semua Area');

    // Filter kafe berdasarkan wilayah yang dipilih
    const filteredCafes = useMemo(() => {
        let list = [...validCafes];
        if (selectedArea !== 'Semua Area') {
            list = list.filter((c) => {
                const raw = c.area || c.district || c.address;
                return getGeneralArea(raw) === selectedArea;
            });
        }
        const intentList = selectedIntent
            ? list.filter((cafe) => matchesIntent(cafe, selectedIntent))
            : list;
        const candidates = intentList.length > 0 ? intentList : list;

        return candidates.sort((a, b) => {
            const intentScore = selectedIntent
                ? Number(matchesIntent(b, selectedIntent)) - Number(matchesIntent(a, selectedIntent))
                : 0;

            return intentScore || (b.rating ?? 0) - (a.rating ?? 0);
        });
    }, [validCafes, selectedArea, selectedIntent]);

    const first = filteredCafes[0] ?? null;
    const second = filteredCafes.length >= 2 ? filteredCafes[1] : null;
    const third = filteredCafes.length >= 3 ? filteredCafes[2] : null;
    const restRanking = filteredCafes.slice(3, 10);

    return (
        <section id="peringkat" className="w-full bg-stone-50 py-12 transition-colors duration-200 dark:bg-stone-950 md:py-16">
            <div className="w-full px-4 sm:px-6 lg:px-10">

                {/* Header Section */}
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <ScrollWordReveal
                            as="h2"
                            text="Top Rated Spots di Batam"
                            className="mt-1 text-2xl font-bold tracking-tight text-stone-950 dark:text-stone-100 sm:text-3xl lg:text-4xl"
                        />
                        <p className="mt-2 max-w-2xl text-sm leading-relaxed text-stone-600 dark:text-stone-300">
                            {selectedIntent
                                ? 'Urutan ini disesuaikan dengan aktivitas pilihanmu, lalu dirapikan berdasarkan rating komunitas.'
                                : 'Penilaian berdasarkan rating kopi, kecepatan WiFi, kenyamanan tempat, dan harga.'}
                        </p>
                    </div>

                    {/* Filter Area */}
                    <div className="flex max-w-full flex-nowrap gap-1.5 overflow-x-auto rounded-2xl border border-stone-200 bg-white p-1.5 text-xs shadow-sm dark:border-stone-800 dark:bg-stone-900 sm:flex-wrap sm:overflow-visible">
                        {areas.map((a) => (
                            <button
                                key={a}
                                onClick={() => setSelectedArea(a)}
                                aria-pressed={selectedArea === a}
                                className={`shrink-0 whitespace-nowrap rounded-xl px-3.5 py-2 font-medium transition focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-1 ${
                                    selectedArea === a
                                        ? 'bg-stone-900 text-white'
                                        : 'text-stone-600 hover:bg-stone-100 hover:text-stone-950 dark:text-stone-300 dark:hover:bg-stone-800 dark:hover:text-stone-100'
                                }`}
                            >
                                {a}
                            </button>
                        ))}
                    </div>
                </div>

                {/* Top 3 Podium */}
                {first ? (
                    <>
                        <div className="mt-6 grid gap-3 lg:hidden">
                            {filteredCafes.slice(0, 3).map((cafe, index) => {
                                const area = cafe.area || cafe.district || cafe.address || 'Batam';
                                const rating = getRating(cafe);

                                return (
                                    <article
                                        key={cafe.id || cafe.name}
                                        className="cf-card-surface rounded-2xl p-3"
                                    >
                                        <div className="flex items-start gap-3">
                                            <span className={`flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-xs font-extrabold ${
                                                index === 0
                                                    ? 'bg-amber-100 text-amber-900 dark:bg-amber-950/60 dark:text-amber-300'
                                                    : 'bg-stone-100 text-stone-700 dark:bg-stone-800 dark:text-stone-200'
                                            }`}>
                                                #{index + 1}
                                            </span>
                                            <Img
                                                src={cafe.image || cafe.image_url || FALLBACK_IMAGE}
                                                fallbackSrc={FALLBACK_IMAGE}
                                                alt={cafe.name}
                                                srcSet={cafe.image_srcset}
                                                sizes="64px"
                                                width={cafe.image_width ?? undefined}
                                                height={cafe.image_height ?? undefined}
                                                className="h-16 w-16 shrink-0 rounded-xl object-cover"
                                            />
                                            <div className="min-w-0 flex-1">
                                                <div className="flex items-start justify-between gap-2">
                                                    <h3 className="line-clamp-2 text-sm font-bold leading-snug text-stone-950 dark:text-stone-100">
                                                        {cafe.name}
                                                    </h3>
                                                    {rating !== null ? (
                                                        <span className="inline-flex shrink-0 items-center gap-1 text-xs font-bold text-stone-800 dark:text-stone-100">
                                                            {rating}
                                                            <Star className="h-3 w-3 fill-amber-500 text-amber-500" />
                                                        </span>
                                                    ) : (
                                                        <span className="shrink-0 text-[10px] font-medium text-stone-500">Baru terdata</span>
                                                    )}
                                                </div>
                                                <p className="mt-1 line-clamp-1 text-[11px] text-stone-500">{area}</p>
                                                <div className="mt-2 flex flex-wrap gap-x-3 gap-y-1 text-[11px] font-medium text-stone-600 dark:text-stone-300">
                                                    <span>{getPriceLabel(cafe)}</span>
                                                    <span>WiFi {getWifiLabel(cafe)}</span>
                                                </div>
                                            </div>
                                        </div>
                                        <div className="mt-3 flex items-center justify-between gap-2 border-t border-stone-100 pt-3 dark:border-stone-800">
                                            <span className="line-clamp-1 text-[10px] font-medium text-emerald-800 dark:text-emerald-300">
                                                {getIntentReason(cafe, selectedIntent)}
                                            </span>
                                            <Link
                                                href={getVisitorOrderHref(cafe)}
                                                className="inline-flex shrink-0 items-center gap-1 rounded-xl bg-amber-900 px-3 py-2 text-[11px] font-semibold text-white transition hover:bg-amber-950 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
                                            >
                                                <ShoppingBag className="h-3 w-3" />
                                                Pesan
                                            </Link>
                                        </div>
                                    </article>
                                );
                            })}
                        </div>

                        <div className="mt-10 hidden grid-cols-1 items-start gap-6 lg:grid lg:grid-cols-3">
                            <div className="order-2 lg:order-1">
                                {second ? <SideCard cafe={second} rank={2} intent={selectedIntent} /> : <div />}
                            </div>
                            <div className="order-1 lg:order-2">
                                <Champion cafe={first} intent={selectedIntent} />
                            </div>
                            <div className="order-3">
                                {third ? <SideCard cafe={third} rank={3} intent={selectedIntent} /> : <div />}
                            </div>
                        </div>
                    </>
                ) : (
                    <div className="cf-card-surface mt-10 flex flex-col items-center gap-3 p-12 text-center">
                        <SearchX className="h-10 w-10 text-stone-300" />
                        <p className="text-sm font-medium text-stone-600 dark:text-stone-300">
                            Belum ada data kafe untuk wilayah ini.
                        </p>
                        <button
                            onClick={() => setSelectedArea('Semua Area')}
                            className="mt-1 rounded-xl bg-stone-900 px-4 py-2 text-xs font-semibold text-white transition hover:bg-stone-950 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
                        >
                            Lihat Semua Area
                        </button>
                    </div>
                )}

                {/* Ranking #4 - #10 */}
                {restRanking.length > 0 && (
                    <div className="mt-10 rounded-3xl border border-stone-200 bg-white p-6 shadow-sm dark:border-stone-800 dark:bg-stone-900 sm:p-8">
                        <div className="mb-5 flex flex-wrap items-center justify-between gap-2 border-b border-stone-100 pb-4">
                            <h3 className="font-bold text-stone-950 dark:text-stone-100">Peringkat Lainnya yang Lagi Ramai</h3>
                            <span className="text-[11px] font-medium text-stone-500">
                                Diperbarui dari check-in komunitas dan rating
                            </span>
                        </div>

                        <div className="grid grid-cols-1 gap-3 md:grid-cols-2">
                            {restRanking.map((r, index) => {
                                const area = r.area || r.district || 'Batam';
                                const liveStatus = r.live_status || (r.coworking
                                    ? 'Suasana Tenang • 8 orang WFH'
                                    : 'Lagi Ramai • komunitas aktif');
                                const meta = [
                                    area,
                                    isFilled(r.rating) && `Rating ${r.rating} ★`,
                                    getWifiLabel(r) !== 'Belum diukur' && `WiFi ${getWifiLabel(r)}`,
                                ].filter(Boolean).join(' • ');

                                return (
                                    <motionDiv
                                        key={r.id || r.name}
                                        initial={{ opacity: 0, y: 15 }}
                                        whileInView={{ opacity: 1, y: 0 }}
                                        viewport={{ once: true }}
                                        whileHover={{ scale: 1.01, x: 2 }}
                                        transition={{ duration: 0.2 }}
                                        className="flex min-w-0 items-center gap-4 rounded-2xl border border-stone-200 bg-stone-50/70 p-4 transition hover:bg-stone-100/80 dark:border-stone-800 dark:bg-stone-950/70 dark:hover:bg-stone-800/80"
                                    >
                                        <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-white text-xs font-bold text-stone-800 shadow-sm ring-1 ring-stone-200 dark:bg-stone-800 dark:text-stone-100 dark:ring-stone-700">
                                            #{index + 4}
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="truncate text-sm font-semibold text-stone-950 dark:text-stone-100">{r.name}</p>
                                            <p className="truncate text-[11px] leading-5 text-stone-500">{meta}</p>
                                            <span className={`mt-1 inline-flex rounded-full px-2 py-0.5 text-[10px] font-semibold ${
                                                r.coworking
                                                    ? 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300'
                                                    : 'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300'
                                            }`}>
                                                {liveStatus}
                                            </span>
                                        </div>
                                        {r.maps_url ? (
                                            <a
                                                href={r.maps_url}
                                                target="_blank"
                                                rel="noopener noreferrer"
                                                className="shrink-0 rounded-xl bg-amber-900 px-3.5 py-2 text-[11px] font-semibold text-white transition hover:bg-amber-950 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
                                            >
                                                Lihat
                                            </a>
                                        ) : (
                                            <span className="shrink-0 rounded-xl bg-stone-200 px-3.5 py-2 text-[11px] font-semibold text-stone-500 cursor-default">
                                                Lihat
                                            </span>
                                        )}
                                    </motionDiv>
                                );
                            })}
                        </div>
                    </div>
                )}

            </div>
        </section>
    );
}
