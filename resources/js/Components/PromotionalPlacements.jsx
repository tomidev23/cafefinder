import { Link } from '@inertiajs/react';
import { ArrowUpRight, Megaphone } from 'lucide-react';

export default function PromotionalPlacements({ placements = [] }) {
    if (!placements.length) return null;

    return (
        <section aria-labelledby="paid-promotions-title" className="bg-amber-50/70 py-12 dark:bg-stone-900 md:py-16">
            <div className="mx-auto w-full max-w-7xl px-4 sm:px-6 lg:px-10">
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div>
                        <p className="inline-flex items-center gap-2 text-xs font-semibold uppercase tracking-[0.16em] text-amber-800 dark:text-amber-300">
                            <Megaphone aria-hidden="true" className="h-4 w-4" /> Promosi gerai
                        </p>
                        <h2 id="paid-promotions-title" className="mt-2 text-2xl font-bold tracking-tight text-stone-950 dark:text-stone-100 sm:text-3xl">
                            Cerita dan menu dari gerai pilihan
                        </h2>
                        <p className="mt-2 max-w-2xl text-sm leading-6 text-stone-600 dark:text-stone-300">
                            Penempatan promosi ditandai dengan jelas dan tidak mengubah urutan pencarian organik.
                        </p>
                    </div>
                    <span className="text-xs text-stone-500 dark:text-stone-400">Penempatan tidak menjamin jumlah tayangan.</span>
                </div>

                <div className="mt-7 grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    {placements.map((promotion) => (
                        <article key={promotion.id} className="cf-card-surface flex min-h-52 flex-col justify-between p-5">
                            <div>
                                {promotion.media?.src && (
                                    <img
                                        src={promotion.media.src}
                                        srcSet={promotion.media.srcSet || undefined}
                                        sizes="(max-width: 767px) 100vw, (max-width: 1279px) 50vw, 33vw"
                                        alt={promotion.media.alt || `Gambar promosi ${promotion.title}`}
                                        width={promotion.media.width || undefined}
                                        height={promotion.media.height || undefined}
                                        loading="lazy"
                                        className="mb-4 aspect-[16/9] w-full rounded-xl object-cover"
                                        onError={(event) => {
                                            event.currentTarget.removeAttribute('srcset');
                                            event.currentTarget.hidden = true;
                                        }}
                                    />
                                )}
                                <span className="inline-flex rounded-full bg-amber-100 px-2.5 py-1 text-[11px] font-semibold text-amber-900 dark:bg-amber-950 dark:text-amber-200">
                                    {promotion.label}
                                </span>
                                <p className="mt-4 text-xs font-medium text-stone-500 dark:text-stone-400">
                                    {promotion.cafeName}{promotion.area ? ` · ${promotion.area}` : ''}
                                </p>
                                <h3 className="mt-1 text-lg font-semibold text-stone-900 dark:text-white">{promotion.title}</h3>
                                {promotion.menuName && <p className="mt-1 text-sm font-medium text-amber-800 dark:text-amber-300">{promotion.menuName}</p>}
                                {promotion.description && <p className="mt-3 line-clamp-3 text-sm leading-6 text-stone-600 dark:text-stone-300">{promotion.description}</p>}
                            </div>
                            <Link href={promotion.destination} className="mt-5 inline-flex w-fit items-center gap-2 rounded-lg text-sm font-semibold text-amber-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-amber-700 dark:text-amber-300">
                                Lihat gerai dan menu <ArrowUpRight aria-hidden="true" className="h-4 w-4" />
                            </Link>
                        </article>
                    ))}
                </div>
            </div>
        </section>
    );
}
