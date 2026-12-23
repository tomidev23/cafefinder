import { Link, router, usePage } from '@inertiajs/react';
import { Heart, MapPin, Star } from 'lucide-react';
import { article as motionArticle } from 'framer-motion/m';
import Img from './Img';
import ScrollWordReveal from './ScrollWordReveal';

const FALLBACK_IMAGE = '/images/cafe-placeholder.svg';

export default function Featured({
    featured = [],
    cafes = [],
    favoriteCafeIds = [],
    onSelectCafe,
}) {
    const { auth } = usePage().props;
    const isAuthenticated = Boolean(auth?.user);
    const canPrefetchVisitorDashboard =
        auth?.user?.role === 'visitor' && Boolean(auth.user.email_verified_at);
    const cafesById = new Map(cafes.map((cafe) => [String(cafe.id), cafe]));
    const featuredCards = featured.flatMap((placement) => {
        const cafe = cafesById.get(String(placement.id));

        return cafe ? [{ ...cafe, placement: placement.placement, isSponsored: placement.isSponsored }] : [];
    });

    const toggleSave = (cafe) => {
        if (!isAuthenticated) {
            router.visit(route('login', { role: 'visitor' }));
            return;
        }

        if (!cafe?.id) {
            return;
        }

        router.post(
            route('visitor.favorites.toggle', cafe.id),
            {},
            { preserveScroll: true },
        );
    };

    return (
        <section
            id="promosi"
            className="w-full bg-stone-50 py-12 transition-colors duration-200 dark:bg-stone-950 md:py-16"
        >
            <div className="w-full px-4 sm:px-6 lg:px-10">
                <div>
                    <ScrollWordReveal
                        as="h2"
                        text="Gerai Pilihan Buat Kerja, Ngobrol, dan Ngopi Serius"
                        className="mt-1 text-2xl font-bold tracking-tight text-stone-950 dark:text-stone-100 sm:text-3xl lg:text-4xl"
                    />
                    <p className="mt-2 text-sm leading-relaxed text-stone-600 dark:text-stone-300">
                        Semua kartu menampilkan data gerai terdaftar langsung dari
                        database CafeFinder.
                    </p>
                </div>

                {featuredCards.length > 0 ? (
                    <div className="mt-8 grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-3">
                        {featuredCards.map((c, index) => {
                            const isSaved = favoriteCafeIds.includes(c.id);
                            const ratingValue =
                                c.rating !== null &&
                                c.rating !== undefined &&
                                Number(c.rating) > 0
                                    ? Number(c.rating).toFixed(1)
                                    : 'Baru';
                            const description =
                                c.note ||
                                c.desc ||
                                'Informasi kafe belum dilengkapi pemilik.';
                            const priceLabel =
                                c.price_range ||
                                c.price ||
                                'Harga segera hadir';

                            return (
                                <motionArticle
                                    key={c.id ?? c.slug ?? c.name}
                                    initial={{ opacity: 0, y: 30 }}
                                    whileInView={{ opacity: 1, y: 0 }}
                                    viewport={{ once: true, margin: '-40px' }}
                                    whileHover={{
                                        y: -6,
                                        transition: { duration: 0.25 },
                                    }}
                                    transition={{
                                        duration: 0.5,
                                        delay: (index % 3) * 0.1,
                                        ease: 'easeOut',
                                    }}
                                    className="cf-card-surface flex flex-col justify-between overflow-hidden transition hover:shadow-md"
                                >
                                    <div>
                                        <div className="relative">
                                            <Img
                                                src={
                                                    c.image ||
                                                    c.image_url ||
                                                    FALLBACK_IMAGE
                                                }
                                                fallbackSrc={FALLBACK_IMAGE}
                                                alt={c.name}
                                                srcSet={c.image_srcset}
                                                sizes="(max-width: 767px) 100vw, (max-width: 1023px) 50vw, 33vw"
                                                width={c.image_width ?? undefined}
                                                height={c.image_height ?? undefined}
                                                className="h-52 w-full object-cover transition duration-300 hover:scale-105"
                                            />
                                            <span className="absolute left-3 top-3 rounded-full border border-white/40 bg-stone-950/80 px-3 py-1 text-[10px] font-semibold text-white backdrop-blur-sm">
                                                    {c.placement === 'trial'
                                                        ? 'Unggulan · Trial'
                                                        : c.isSponsored
                                                          ? 'Unggulan · Benefit paket'
                                                          : 'Pilihan Organik'}
                                            </span>
                                            <button
                                                type="button"
                                                onClick={() => toggleSave(c)}
                                                aria-label={
                                                    isSaved
                                                        ? `Hapus ${c.name} dari favorit`
                                                        : `Simpan ${c.name} ke favorit`
                                                }
                                                className={`absolute right-3 top-3 rounded-full border border-stone-200 p-2 shadow-sm transition focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2 ${
                                                    isSaved
                                                        ? 'bg-rose-50 text-rose-600'
                                                        : 'bg-white/90 text-stone-600 hover:bg-white hover:text-rose-600 dark:bg-stone-900/90 dark:text-stone-300 dark:hover:bg-stone-800'
                                                }`}
                                            >
                                                <Heart
                                                    className={`h-4 w-4 ${isSaved ? 'fill-rose-600' : ''}`}
                                                />
                                            </button>
                                        </div>

                                        <div className="p-5">
                                            <div className="flex items-center justify-between text-[11px] text-stone-500">
                                                <span className="flex items-center gap-1 font-bold text-stone-800 dark:text-stone-200">
                                                    <Star className="h-3.5 w-3.5 fill-amber-500 text-amber-500" />
                                                    {ratingValue}
                                                </span>
                                                <span className="font-medium text-stone-500">
                                                    {c.area || 'Batam'}
                                                </span>
                                            </div>

                                            <h3 className="mt-2 text-lg font-bold text-stone-950 dark:text-stone-100">
                                                {c.name}
                                            </h3>
                                            <p className="mt-1.5 line-clamp-2 text-sm leading-relaxed text-stone-600 dark:text-stone-300">
                                                {description}
                                            </p>

                                            {Array.isArray(c.tags) &&
                                                c.tags.length > 0 && (
                                                    <div className="mt-4 flex flex-wrap gap-1.5">
                                                        {c.tags.map((t) => (
                                                            <span
                                                                key={t}
                                                                className="rounded-full border border-stone-200 bg-stone-50 px-2.5 py-1 text-[10px] font-medium text-stone-700 dark:border-stone-700 dark:bg-stone-800 dark:text-stone-300"
                                                            >
                                                                {t}
                                                            </span>
                                                        ))}
                                                    </div>
                                                )}
                                        </div>
                                    </div>

                                    <div className="mx-5 mb-5 flex flex-wrap items-center justify-between gap-2 border-t border-stone-100 pt-4 dark:border-stone-800">
                                        <span className="text-sm font-bold text-stone-950 dark:text-stone-100">
                                            {priceLabel}
                                        </span>
                                        <div className="flex items-center gap-2">
                                            <Link
                                                href={
                                                    c?.slug || c?.id
                                                        ? `/dashboard/visitor?tab=orders&cafe=${encodeURIComponent(c.slug || c.id)}`
                                                        : '/dashboard/visitor?tab=orders'
                                                }
                                                prefetch={canPrefetchVisitorDashboard ? 'hover' : false}
                                                className="rounded-xl bg-amber-900 px-4 py-2 text-[11px] font-semibold text-white shadow-sm transition hover:bg-amber-950 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2"
                                            >
                                                Lihat Menu &amp; Pesan
                                            </Link>
                                            {onSelectCafe ? (
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        onSelectCafe(c)
                                                    }
                                                    className="inline-flex items-center gap-1 rounded-xl border border-stone-200 bg-white px-3 py-2 text-[11px] font-semibold text-stone-700 transition hover:bg-stone-50 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2 dark:border-stone-700 dark:bg-stone-900 dark:text-stone-200 dark:hover:bg-stone-800"
                                                >
                                                    <MapPin className="h-3.5 w-3.5" />
                                                    Lokasi
                                                </button>
                                            ) : (
                                                <a
                                                    href="#maps"
                                                    className="inline-flex items-center gap-1 rounded-xl border border-stone-200 bg-white px-3 py-2 text-[11px] font-semibold text-stone-700 transition hover:bg-stone-50 focus-visible:ring-2 focus-visible:ring-amber-900 focus-visible:ring-offset-2 dark:border-stone-700 dark:bg-stone-900 dark:text-stone-200 dark:hover:bg-stone-800"
                                                >
                                                    <MapPin className="h-3.5 w-3.5" />
                                                    Lokasi
                                                </a>
                                            )}
                                        </div>
                                    </div>
                                </motionArticle>
                            );
                        })}
                    </div>
                ) : (
                    <div className="mt-8 rounded-3xl border border-dashed border-stone-300 bg-white px-6 py-12 text-center text-sm text-stone-500 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-400">
                        Belum ada kafe unggulan yang terdaftar di database saat
                        ini.
                    </div>
                )}
            </div>
        </section>
    );
}
