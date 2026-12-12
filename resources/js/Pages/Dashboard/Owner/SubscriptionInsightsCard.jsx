import { useEffect, useState } from 'react';
import { Activity, BarChart3, LoaderCircle } from 'lucide-react';

function toMinorUnits(value) {
    const [whole = '0', fraction = ''] = String(value ?? '0').split('.');
    return BigInt(whole) * 100n + BigInt(fraction.padEnd(2, '0').slice(0, 2));
}

function formatRupiah(value) {
    const minor = toMinorUnits(value);
    const whole = minor / 100n;
    const fraction = String(minor % 100n).padStart(2, '0');
    const grouped = new Intl.NumberFormat('id-ID').format(whole);

    return `Rp${grouped}${fraction === '00' ? '' : `,${fraction}`}`;
}

function denialMessage(code) {
    if (code === 'subscription_required') {
        return 'Insight premium memerlukan subscription Growth atau Pro yang efektif.';
    }

    if (code === 'feature_not_included') {
        return 'Paket aktif belum menyertakan laporan untuk periode ini.';
    }

    return 'Insight subscription belum tersedia saat ini.';
}

export default function SubscriptionInsightsCard() {
    const [period, setPeriod] = useState('monthly');
    const [report, setReport] = useState(null);
    const [subscription, setSubscription] = useState(null);
    const [state, setState] = useState({ status: 'loading', message: '' });
    const [retryCount, setRetryCount] = useState(0);

    useEffect(() => {
        const controller = new AbortController();

        async function loadInsights() {
            setState({ status: 'loading', message: '' });
            setReport(null);
            setSubscription(null);

            try {
                const response = await fetch(`/owner/subscription/insights?period=${period}`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                    signal: controller.signal,
                });
                const payload = await response.json().catch(() => ({}));

                if (!response.ok) {
                    setState({
                        status: response.status === 402 || response.status === 403 ? 'locked' : 'error',
                        message: denialMessage(payload.code),
                    });
                    return;
                }

                setReport(payload.data.report);
                setSubscription(payload.data.subscription);
                setState({ status: 'ready', message: '' });
            } catch (error) {
                if (error.name !== 'AbortError') {
                    setState({ status: 'error', message: 'Insight gagal dimuat. Coba lagi.' });
                }
            }
        }

        loadInsights();

        return () => controller.abort();
    }, [period, retryCount]);

    const retry = () => setRetryCount((current) => current + 1);

    return (
        <section
            aria-labelledby="subscription-insights-title"
            aria-busy={state.status === 'loading'}
            className="rounded-2xl border border-[#E6E3EA] bg-white p-5 shadow-sm"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div className="flex items-center gap-2 text-[#56311F]">
                        <BarChart3 aria-hidden="true" className="h-4 w-4" />
                        <h2 id="subscription-insights-title" className="text-sm font-bold">
                            Insight gerai
                        </h2>
                    </div>
                    {subscription && (
                        <p className="mt-1 text-[11px] text-stone-500">
                            Paket {subscription.plan} · {subscription.status === 'past_due' ? 'Masa tenggang' : 'Aktif'}
                        </p>
                    )}
                </div>
                <div aria-label="Periode insight" className="inline-flex rounded-lg border border-stone-200 p-1">
                    {[
                        ['monthly', 'Bulanan'],
                        ['weekly', 'Mingguan'],
                    ].map(([value, label]) => (
                        <button
                            key={value}
                            type="button"
                            aria-pressed={period === value}
                            onClick={() => setPeriod(value)}
                            className={`rounded-md px-3 py-1.5 text-[11px] font-semibold ${period === value ? 'bg-[#56311F] text-white' : 'text-stone-600 hover:bg-stone-100'}`}
                        >
                            {label}
                        </button>
                    ))}
                </div>
            </div>

            {state.status === 'loading' && (
                <div className="mt-5 flex items-center gap-2 text-xs text-stone-500" role="status">
                    <LoaderCircle aria-hidden="true" className="h-4 w-4 animate-spin" />
                    Memuat insight aktual…
                </div>
            )}

            {(state.status === 'locked' || state.status === 'error') && (
                <div className="mt-5 rounded-xl border border-dashed border-stone-300 bg-stone-50 px-4 py-5 text-sm text-stone-600" role="status">
                    <p>{state.message}</p>
                    {state.status === 'error' && (
                        <button type="button" onClick={retry} className="mt-3 font-semibold text-[#56311F] underline underline-offset-2">
                            Coba lagi
                        </button>
                    )}
                </div>
            )}

            {state.status === 'ready' && report && (
                <>
                    <p className="mt-3 text-[11px] text-stone-500">
                        {report.period.startsAt} – {report.period.endsAt} · {report.period.timezone}
                    </p>
                    <div className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                        <Metric label="Order dibayar" value={report.summary.paidOrders} />
                        <Metric label="Pembayaran gerai terverifikasi" value={formatRupiah(report.summary.verifiedMerchantPayments)} />
                        <Metric label="Rata-rata order" value={formatRupiah(report.summary.averageOrderValue)} />
                        <Metric label="Reservasi" value={report.summary.reservations} />
                    </div>
                    <div className="mt-5 grid gap-5 lg:grid-cols-2">
                        <div>
                            <h3 className="text-xs font-bold text-stone-700">Tren pembayaran per hari</h3>
                            {report.dailyPayments.length > 0 ? (
                                <div className="mt-3 space-y-2">
                                    {report.dailyPayments.map((day) => (
                                        <DailyPayment key={day.date} day={day} values={report.dailyPayments} />
                                    ))}
                                </div>
                            ) : (
                                <p className="mt-3 text-xs text-stone-500">Belum ada pembayaran pada periode ini.</p>
                            )}
                        </div>
                        <div>
                            <h3 className="text-xs font-bold text-stone-700">Menu terlaris</h3>
                            {report.topItems.length > 0 ? (
                                <ul className="mt-3 divide-y divide-stone-100">
                                    {report.topItems.map((item) => (
                                        <li key={item.id} className="flex justify-between gap-3 py-2 text-xs">
                                            <span className="truncate text-stone-700">{item.name}</span>
                                            <span className="shrink-0 font-semibold text-stone-900">{item.units} terjual</span>
                                        </li>
                                    ))}
                                </ul>
                            ) : (
                                <p className="mt-3 text-xs text-stone-500">Belum ada item terjual pada periode ini.</p>
                            )}
                        </div>
                    </div>
                    <div className="mt-4 flex items-center gap-2 text-[11px] text-stone-500">
                        <Activity aria-hidden="true" className="h-3.5 w-3.5" />
                        {report.summary.publicReviews} ulasan publik
                        {report.summary.averageRating !== null && ` · rating ${report.summary.averageRating}/5`}
                    </div>
                </>
            )}
        </section>
    );
}

function Metric({ label, value }) {
    return (
        <div className="rounded-xl border border-stone-100 bg-stone-50 px-3.5 py-3">
            <p className="text-[10px] font-medium text-stone-500">{label}</p>
            <p className="mt-1 text-sm font-bold text-stone-900">{value}</p>
        </div>
    );
}

function DailyPayment({ day, values }) {
    const current = toMinorUnits(day.amount);
    const max = values.reduce((value, item) => {
        const amount = toMinorUnits(item.amount);
        return amount > value ? amount : value;
    }, 0n);
    const width = max === 0n ? 0 : Number((current * 100n) / max);

    return (
        <div className="grid grid-cols-[5rem_1fr_auto] items-center gap-2 text-[10px]">
            <span className="text-stone-500">{day.date}</span>
            <div className="h-2 overflow-hidden rounded-full bg-stone-100" aria-hidden="true">
                <div className="h-full rounded-full bg-amber-700" style={{ width: `${width}%` }} />
            </div>
            <span className="min-w-20 text-right font-medium text-stone-700">{formatRupiah(day.amount)}</span>
        </div>
    );
}
