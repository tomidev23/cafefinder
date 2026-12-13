import { useForm } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import { idr, PageHeading, SummaryCard } from '@/Components/Admin/MonetizationUI';

const rolloutLabels = { billing: 'Billing', livePayments: 'Pembayaran live', productionGatewayMode: 'Gateway production', trial: 'Trial', growthTrialBenefits: 'Manfaat trial Growth', entitlements: 'Entitlement', homepageSpotlight: 'Homepage spotlight', prioritySearch: 'Prioritas pencarian', insights: 'Insights', promotionalPlacement: 'Promotional placement' };

function PeriodFilter({ period }) {
    const form = useForm({ period: period.key, from: period.from, to: period.to });
    const submit = (event) => { event.preventDefault(); form.get(route('admin.monetization.index'), { preserveScroll: true, preserveState: true, replace: true }); };
    const field = 'rounded-lg border-stone-300 bg-white py-2 text-xs dark:border-stone-700 dark:bg-stone-950';
    return <form onSubmit={submit} className="flex flex-wrap items-end gap-2 rounded-2xl border border-stone-200 bg-white p-3 dark:border-stone-800 dark:bg-stone-900">
        <label className="text-[10px] font-semibold text-stone-500">Periode<select value={form.data.period} onChange={(event) => form.setData('period', event.target.value)} className={`mt-1 block ${field}`}><option value="today">Hari ini</option><option value="7d">7 hari terakhir</option><option value="30d">30 hari terakhir</option><option value="month">Bulan ini</option><option value="custom">Rentang khusus</option></select></label>
        {form.data.period === 'custom' && <><label className="text-[10px] font-semibold text-stone-500">Dari<input type="date" value={form.data.from} onChange={(event) => form.setData('from', event.target.value)} className={`mt-1 block ${field}`} /></label><label className="text-[10px] font-semibold text-stone-500">Sampai<input type="date" value={form.data.to} onChange={(event) => form.setData('to', event.target.value)} className={`mt-1 block ${field}`} /></label></>}
        {form.errors && Object.keys(form.errors).length > 0 && <p role="alert" className="text-xs text-rose-700">{Object.values(form.errors).join(' ')}</p>}
        <button disabled={form.processing} className="rounded-lg bg-[#56311F] px-4 py-2.5 text-xs font-bold text-white disabled:opacity-60">{form.processing ? 'Memuat…' : 'Terapkan'}</button>
    </form>;
}

function ReceiptTrend({ rows }) {
    if (rows.length === 0) return <p className="py-12 text-center text-xs text-stone-500">Belum ada pembayaran subscription terverifikasi pada periode ini.</p>;
    const maximum = rows.reduce((value, row) => BigInt(row.amount) > value ? BigInt(row.amount) : value, 1n);
    return <div className="space-y-2" role="img" aria-label="Grafik pembayaran subscription terverifikasi per hari">
        {rows.map((row) => {
            const amount = BigInt(row.amount);
            const width = amount === 0n ? 0 : Math.max(2, Number((amount * 100n) / maximum));
            return <div key={row.date} className="grid grid-cols-[5.5rem_minmax(3rem,1fr)_auto] items-center gap-3 text-[10px]">
                <span className="text-stone-500">{row.date}</span><span className="h-2 overflow-hidden rounded-full bg-stone-100 dark:bg-stone-800"><span className="block h-full rounded-full bg-amber-700" style={{ width: `${width}%` }} /></span><span className="text-right font-semibold tabular-nums">{idr(row.amount)}</span>
            </div>;
        })}
    </div>;
}

export default function Overview({ period, snapshot, financial, receiptTrend, promotions, rollouts }) {
    return <AdminLayout title="Monetization Overview"><div className="space-y-6">
        <PageHeading eyebrow="Monetisasi platform" title="Subscription monitoring" description="Ringkasan subscription dan penerimaan subscription CafeFinder. Penjualan gerai ditampilkan pada Transaction Monitoring." />
        <PeriodFilter period={period} />
        <section aria-labelledby="subscription-kpis"><h2 id="subscription-kpis" className="mb-3 text-sm font-bold">Subscription efektif · snapshot saat ini</h2><div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <SummaryCard label="Total gerai" value={snapshot.totalCafes} detail={`${snapshot.cafesWithoutEffectiveSubscription} tanpa subscription efektif`} />
            <SummaryCard label="Gerai dengan subscription efektif" value={snapshot.cafesWithEffectiveSubscription} detail="Active, trialing, atau grace period" />
            <SummaryCard label="Subscription berbayar aktif" value={snapshot.activePaidSubscriptions} detail={`${snapshot.billingIntervals.monthly} bulanan · ${snapshot.billingIntervals.annual} tahunan`} />
            <SummaryCard label="Trial aktif" value={snapshot.activeTrialSubscriptions} detail="Tidak dihitung sebagai pelanggan berbayar" />
            <SummaryCard label="Grace period" value={snapshot.gracePeriodSubscriptions} detail="Nilai recurring berisiko dipisahkan dari MRR aktif" />
            <SummaryCard label="Pending payment" value={snapshot.pendingPaymentSubscriptions} detail="Tidak dihitung sebagai subscription berbayar" />
            <SummaryCard label="Expired" value={snapshot.expiredSubscriptions} />
            <SummaryCard label="Canceled" value={snapshot.canceledSubscriptions} />
            <SummaryCard label="Cancellation terjadwal" value={snapshot.scheduledCancellations} />
            <SummaryCard label="Downgrade terjadwal" value={snapshot.scheduledDowngrades} />
        </div></section>
        <section aria-labelledby="recurring-value"><h2 id="recurring-value" className="mb-3 text-sm font-bold">Recurring value · IDR sebelum pajak</h2><div className="grid gap-3 sm:grid-cols-3">
            <SummaryCard label="Active paid MRR" value={idr(financial.activePaidMrr)} detail="Annual price dinormalisasi menjadi 1/12; grace, trial, expired, canceled, dan pending tidak termasuk." />
            <SummaryCard label="ARR tahunanisasi" value={idr(financial.annualizedRecurringRevenue)} detail="Active paid MRR × 12; bukan penerimaan tahunan aktual atau recognized revenue." />
            <SummaryCard label="ARPA per gerai berbayar" value={snapshot.activePaidSubscriptions ? idr(financial.arpa) : '—'} detail={snapshot.activePaidSubscriptions ? `Denominator: ${financial.arpaCafeCount} gerai dengan subscription berbayar aktif.` : 'Belum ada gerai pada denominator.'} />
        </div><p className="mt-2 text-[11px] leading-5 text-stone-500">Pembulatan MRR dilakukan half-up satu kali pada agregat rupiah; ARR memakai MRR yang telah dibulatkan. {financial.revenueMeaning}</p></section>
        <section className="grid gap-4 xl:grid-cols-2">
            <article className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><h2 className="font-bold">Tagihan invoice</h2><p className="mt-1 text-[11px] text-stone-500">Snapshot invoice diterbitkan pada periode filter; bukan kas diterima.</p><div className="mt-4 grid grid-cols-2 gap-3"><SummaryCard label="Invoice diterbitkan" value={financial.grossInvoiceIssued.count} detail={idr(financial.grossInvoiceIssued.amount)} /><SummaryCard label="Snapshot pajak" value={idr(financial.grossInvoiceIssued.taxSnapshotAmount)} detail="Bukan pajak terutang atau disetor." /><SummaryCard label="Outstanding saat ini" value={financial.outstandingInvoices.count} detail={idr(financial.outstandingInvoices.amount)} /><SummaryCard label="Invoice void" value={idr(financial.grossInvoiceIssued.voidedAmount)} /></div></article>
            <article className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><h2 className="font-bold">Penerimaan terverifikasi</h2><p className="mt-1 text-[11px] text-stone-500">Berdasarkan waktu verifikasi provider dan referensi transaksi, tanpa join yang menggandakan nominal.</p><div className="mt-4 grid grid-cols-2 gap-3"><SummaryCard label="Gross receipts" value={financial.verifiedReceipts.count} detail={idr(financial.verifiedReceipts.amountIdr)} /><SummaryCard label="Sudah diterapkan" value={financial.verifiedReceipts.appliedCount} detail={idr(financial.verifiedReceipts.appliedAmountIdr)} /><SummaryCard label="Belum diterapkan" value={financial.verifiedReceipts.pendingApplicationCount} detail={idr(financial.verifiedReceipts.pendingApplicationAmountIdr)} /><SummaryCard label="Perlu rekonsiliasi" value={financial.verifiedReceipts.reconciliationRequiredCount} detail={idr(financial.verifiedReceipts.reconciliationRequiredAmountIdr)} /></div>{financial.verifiedReceipts.unattributedAmountOrCurrencyCount > 0 && <p className="mt-3 text-xs text-amber-800">{financial.verifiedReceipts.unattributedAmountOrCurrencyCount} receipt terverifikasi memiliki amount atau currency provider yang belum dapat diatribusikan ke total IDR.</p>}<p className="mt-2 text-[10px] leading-5 text-stone-500">{financial.verifiedReceipts.receiptAmountMeaning}</p></article>
        </section>
        <section className="grid gap-4 xl:grid-cols-2">
            <article className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><h2 className="font-bold">Tren gross receipt terverifikasi</h2><p className="mb-4 mt-1 text-[11px] text-stone-500">Period metric menurut verified timestamp, zona waktu Asia/Jakarta. Tidak termasuk POS atau order visitor.</p><ReceiptTrend rows={receiptTrend} /></article>
            <article className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><h2 className="font-bold">Subscription aktif menurut paket</h2><p className="mb-3 mt-1 text-[11px] text-stone-500">Snapshot subscription berbayar efektif saat ini, berdasarkan price version kontrak.</p>{snapshot.paidSubscriptionsByPlan.length ? <div className="overflow-x-auto"><table className="w-full text-left text-xs"><thead><tr className="border-b border-stone-100 text-[10px] uppercase text-stone-500"><th className="py-2">Paket</th><th className="py-2">Interval</th><th className="py-2 text-right">Gerai</th></tr></thead><tbody>{snapshot.paidSubscriptionsByPlan.map((row) => <tr key={`${row.plan}-${row.interval}`} className="border-b border-stone-100 last:border-0 dark:border-stone-800"><td className="py-3 font-semibold">{row.planName}</td><td className="py-3">{row.interval === 'annual' ? 'Tahunan' : 'Bulanan'}</td><td className="py-3 text-right tabular-nums">{row.count}</td></tr>)}</tbody></table></div> : <p className="py-8 text-center text-xs text-stone-500">Belum ada subscription berbayar aktif.</p>}</article>
        </section>
        <section className="grid gap-4 xl:grid-cols-2">
            <article className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><h2 className="font-bold">Manfaat promosi</h2><p className="mt-1 text-[11px] text-stone-500">Promosi aktif dan placement publik yang dipilih dibedakan; tidak ada metrik impression atau revenue iklan.</p><div className="mt-4 grid grid-cols-2 gap-3"><SummaryCard label="Aktif efektif tersimpan" value={promotions.effectiveStoredActive} /><SummaryCard label="Terjadwal" value={promotions.scheduled} /><SummaryCard label="Dijeda" value={promotions.paused} /><SummaryCard label="Placement publik terpilih" value={promotions.currentlySelectedPublicPlacements} detail={`Kapasitas pilihan: ${promotions.placementCapacity}; bukan jaminan tayang.`} /></div><h3 className="mt-4 text-xs font-bold">Slot tersimpan menurut paket efektif</h3>{promotions.storedActiveByPlan.length ? <div className="mt-2 space-y-2">{promotions.storedActiveByPlan.map((row) => <div key={row.slug} className="flex justify-between rounded-lg bg-stone-50 px-3 py-2 text-[11px] dark:bg-stone-950"><span>{row.name} · {row.cafesUsingSlots} gerai</span><span className="font-semibold">{row.activePromotions} promosi · kuota {row.slotLimitPerCafe}/gerai</span></div>)}</div> : <p className="mt-2 text-[11px] text-stone-500">Belum ada promosi aktif yang terkait dengan subscription efektif.</p>}</article>
            <article className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><h2 className="font-bold">Status rollout</h2><p className="mt-1 text-[11px] text-stone-500">Read-only. Nilai berasal dari konfigurasi backend saat ini.</p><div className="mt-4 flex flex-wrap gap-2">{Object.entries(rollouts).map(([key, enabled]) => <span key={key} className={`rounded-full px-3 py-1.5 text-[10px] font-bold ${enabled ? 'bg-amber-100 text-amber-900' : 'bg-stone-100 text-stone-600 dark:bg-stone-800 dark:text-stone-300'}`}>{rolloutLabels[key] ?? key}: {enabled ? 'Aktif' : 'Nonaktif'}</span>)}</div></article>
        </section>
        <p className="text-[11px] leading-5 text-stone-500">{financial.taxMeaning} {financial.revenueMeaning}</p>
    </div></AdminLayout>;
}

