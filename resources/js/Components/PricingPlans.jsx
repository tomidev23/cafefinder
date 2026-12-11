import { Link } from '@inertiajs/react';
import { ArrowRight, BadgeCheck, BarChart3, Megaphone, Store } from 'lucide-react';
import { useMemo, useState } from 'react';

const planIcons = {
    starter: Store,
    growth: Megaphone,
    pro: BarChart3,
};

const formatRupiah = (amount) => new Intl.NumberFormat('id-ID', {
    maximumFractionDigits: 0,
}).format(BigInt(amount));

export default function PricingPlans({ plans = [], compact = false }) {
    const [annual, setAnnual] = useState(false);
    const annualDiscountPercent = plans.length > 0
        && plans.every((plan) => plan.annualDiscountPercent === plans[0].annualDiscountPercent)
        ? plans[0].annualDiscountPercent
        : null;
    const featureRows = useMemo(() => {
        const features = new Map();

        plans.forEach((plan) => {
            plan.features.forEach((feature) => features.set(feature.code, feature.label));
        });

        return [...features.entries()];
    }, [plans]);

    return (
        <section id="paket" className={compact ? 'w-full px-4 py-14 sm:px-6 lg:px-10' : 'w-full'}>
            <div className={compact ? 'mx-auto max-w-7xl' : 'mx-auto max-w-7xl px-4 py-10 sm:px-6 lg:px-10 lg:py-16'}>
                <div className="flex flex-col gap-6 border-b border-stone-200 pb-8 dark:border-stone-800 lg:flex-row lg:items-end lg:justify-between">
                    <div className="max-w-2xl">
                        <h1 className="mt-3 text-3xl font-bold tracking-tight text-stone-950 dark:text-stone-100 sm:text-4xl">
                            Buat kafe kamu lebih mudah ditemukan.
                        </h1>
                        <p className="mt-3 text-sm leading-6 text-stone-600 dark:text-stone-300">
                            Pilih paket yang sesuai dengan tahap kafe kamu. Fitur yang belum tersedia tidak ditampilkan sebagai benefit aktif.
                        </p>
                    </div>

                    <div className="inline-flex w-fit rounded-full border border-stone-200 bg-stone-100 p-1 dark:border-stone-700 dark:bg-stone-900" aria-label="Periode harga">
                        <button
                            type="button"
                            onClick={() => setAnnual(false)}
                            aria-pressed={!annual}
                            className={`rounded-full px-4 py-2 text-xs font-semibold transition ${!annual ? 'bg-white text-stone-950 shadow-sm dark:bg-stone-700 dark:text-white' : 'text-stone-500 dark:text-stone-400'}`}
                        >
                            Bulanan
                        </button>
                        <button
                            type="button"
                            onClick={() => setAnnual(true)}
                            aria-pressed={annual}
                            className={`rounded-full px-4 py-2 text-xs font-semibold transition ${annual ? 'bg-white text-stone-950 shadow-sm dark:bg-stone-700 dark:text-white' : 'text-stone-500 dark:text-stone-400'}`}
                        >
                            Tahunan {annualDiscountPercent > 0 && (
                                <span className="text-emerald-700 dark:text-emerald-400">-{annualDiscountPercent}%</span>
                            )}
                        </button>
                    </div>
                </div>

                <div role="status" className="mt-6 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm leading-6 text-amber-950 dark:border-amber-900/70 dark:bg-amber-950/40 dark:text-amber-100">
                    Langganan belum dapat dibeli atau diaktifkan. Pendaftaran owner tidak memulai trial maupun pembayaran. Verifikasi gerai tetap dilakukan oleh Super Admin.
                </div>

                {plans.length === 0 ? (
                    <div className="mt-8 rounded-3xl border border-dashed border-stone-300 bg-white px-6 py-16 text-center dark:border-stone-700 dark:bg-stone-900">
                        <h2 className="text-lg font-semibold text-stone-900 dark:text-stone-100">Paket belum tersedia</h2>
                        <p className="mt-2 text-sm text-stone-600 dark:text-stone-300">Silakan kembali lagi setelah katalog paket tersedia.</p>
                    </div>
                ) : (
                    <>
                        <div className="mt-8 grid gap-4 lg:grid-cols-3">
                            {plans.map((plan) => {
                                const Icon = planIcons[plan.slug] ?? Store;
                                const price = annual ? plan.prices.annual : plan.prices.monthly;

                                return (
                                    <article
                                        key={plan.slug}
                                        className="relative flex flex-col rounded-3xl border border-stone-200 bg-white p-6 dark:border-stone-800 dark:bg-stone-900"
                                    >
                                        <Icon className="h-6 w-6 text-amber-800 dark:text-amber-400" aria-hidden="true" />
                                        <p className="mt-5 text-xs font-semibold uppercase tracking-wider text-stone-500 dark:text-stone-400">{plan.eyebrow}</p>
                                        <h2 className="mt-1 text-2xl font-bold text-stone-950 dark:text-stone-100">{plan.name}</h2>
                                        <p className="mt-3 min-h-12 text-sm leading-5 text-stone-600 dark:text-stone-300">{plan.description}</p>
                                        <div className="mt-6 flex flex-wrap items-baseline gap-x-1">
                                            <span className="text-sm">Rp</span>
                                            <span className="text-3xl font-bold tabular-nums">{formatRupiah(price.amount)}</span>
                                            <span className="text-xs text-stone-500 dark:text-stone-400">/ {annual ? 'tahun' : 'bulan'}</span>
                                        </div>
                                        {annual && (
                                            <p className="mt-2 text-xs font-medium text-emerald-700 dark:text-emerald-400">
                                                Hemat {plan.annualDiscountPercent}% (Rp{formatRupiah(plan.annualSavings)} per tahun)
                                            </p>
                                        )}
                                        <ul className="mt-6 space-y-3 border-t border-stone-200 pt-5 text-sm dark:border-stone-800">
                                            {plan.features.map((feature) => (
                                                <li key={feature.code} className="flex items-start gap-2 text-stone-700 dark:text-stone-300">
                                                    <BadgeCheck className="mt-0.5 h-4 w-4 shrink-0 text-emerald-700 dark:text-emerald-400" aria-hidden="true" />
                                                    <span>{feature.label}</span>
                                                </li>
                                            ))}
                                        </ul>
                                        <Link
                                            href={route('register', { role: 'owner', plan: plan.slug })}
                                            className="mt-7 inline-flex items-center justify-center gap-2 rounded-full bg-stone-900 px-4 py-3 text-sm font-semibold text-white transition hover:bg-amber-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-amber-500 focus-visible:ring-offset-2 dark:bg-stone-100 dark:text-stone-950 dark:hover:bg-amber-300"
                                        >
                                            Daftar sebagai owner <ArrowRight className="h-4 w-4" aria-hidden="true" />
                                        </Link>
                                    </article>
                                );
                            })}
                        </div>

                        {featureRows.length > 0 && (
                            <div className="mt-12 overflow-hidden rounded-3xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900">
                                <div className="border-b border-stone-200 px-5 py-5 dark:border-stone-800">
                                    <h2 className="text-lg font-bold text-stone-950 dark:text-stone-100">Fitur yang tersedia</h2>
                                    <p className="mt-1 text-sm text-stone-500 dark:text-stone-400">Benefit yang belum terhubung dengan backend tidak ditampilkan di tabel ini.</p>
                                </div>
                                <div className="overflow-x-auto">
                                    <table className="w-full min-w-160 text-left text-sm">
                                        <thead className="bg-stone-50 text-xs uppercase tracking-wider text-stone-500 dark:bg-stone-950 dark:text-stone-400">
                                            <tr>
                                                <th scope="col" className="px-5 py-4 font-semibold">Fitur</th>
                                                {plans.map((plan) => <th scope="col" key={plan.slug} className="px-5 py-4 font-semibold">{plan.name}</th>)}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-stone-200 dark:divide-stone-800">
                                            {featureRows.map(([code, label]) => (
                                                <tr key={code} className="text-stone-700 dark:text-stone-300">
                                                    <th scope="row" className="px-5 py-4 font-medium text-stone-950 dark:text-stone-100">{label}</th>
                                                    {plans.map((plan) => (
                                                        <td key={`${plan.slug}-${code}`} className="px-5 py-4">
                                                            {plan.features.some((feature) => feature.code === code) ? 'Termasuk' : '—'}
                                                        </td>
                                                    ))}
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        )}
                    </>
                )}

                <p className="mt-6 text-xs text-stone-500 dark:text-stone-400">Harga belum termasuk pajak. Total harga tahunan ditagihkan per tahun.</p>
            </div>
        </section>
    );
}
