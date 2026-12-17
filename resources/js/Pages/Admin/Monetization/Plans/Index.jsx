import AdminLayout from '@/Layouts/AdminLayout';
import { idr, PageHeading, TableFrame, TableHead, Cell, StatusBadge } from '@/Components/Admin/MonetizationUI';

export default function Index({ plans, currency, priceMeaning }) {
    const priceCount = plans.reduce((count, plan) => count + plan.prices.length, 0);
    return <AdminLayout title="Paket dan harga"><div className="space-y-5">
        <PageHeading eyebrow="Katalog backend · hanya-baca" title="Paket dan harga" description={`${priceMeaning} Mata uang: ${currency}. Harga belum termasuk pajak.`} count={priceCount} />
        <div className="grid gap-4 xl:grid-cols-3">{plans.map((plan) => <article key={plan.id} className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900">
            <div className="flex items-start justify-between gap-3"><div><p className="text-[10px] font-bold uppercase tracking-wider text-amber-900">{plan.eyebrow}</p><h2 className="mt-1 text-lg font-extrabold">{plan.name}</h2></div><StatusBadge value={plan.status} /></div>
            <p className="mt-2 text-xs leading-5 text-stone-500">{plan.description}</p>
            <div className="mt-4 grid grid-cols-2 gap-3"><div className="rounded-xl bg-stone-50 p-3 dark:bg-stone-950"><p className="text-[10px] text-stone-500">Bulanan</p><p className="mt-1 text-sm font-extrabold">{plan.currentMonthly ? idr(plan.currentMonthly.amount) : 'Tidak tersedia'}</p></div><div className="rounded-xl bg-stone-50 p-3 dark:bg-stone-950"><p className="text-[10px] text-stone-500">Tahunan · total</p><p className="mt-1 text-sm font-extrabold">{plan.currentAnnual ? idr(plan.currentAnnual.amount) : 'Tidak tersedia'}</p></div></div>
            <p className="mt-2 text-[10px] text-stone-500">Penghematan tahunan: {plan.annualSavings === null ? '—' : idr(plan.annualSavings)} · tidak termasuk pajak.</p>
            <h3 className="mt-5 text-xs font-bold">Fitur katalog</h3><ul className="mt-2 space-y-2">{plan.features.map((feature) => <li key={feature.code} className="flex items-start justify-between gap-2 text-[11px]"><span>{feature.label}{typeof feature.value === 'number' ? ` · ${feature.value}` : ''}</span><span className={`shrink-0 rounded-full px-2 py-0.5 text-[9px] font-bold ${feature.implemented ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-800'}`}>{feature.implemented ? 'Backend tersedia' : 'Belum diaktifkan'}</span></li>)}</ul>
        </article>)}</div>
        <TableFrame empty={priceCount === 0} emptyTitle="Belum ada price version" emptyDetail="Katalog belum memiliki harga yang tersimpan.">
            <table className="w-full min-w-[760px] text-left"><thead><tr><TableHead>Paket</TableHead><TableHead>Versi harga</TableHead><TableHead>Interval</TableHead><TableHead>Harga</TableHead><TableHead>Periode efektif</TableHead><TableHead>Subscription efektif</TableHead><TableHead>Status</TableHead></tr></thead><tbody>{plans.flatMap((plan) => plan.prices.map((price) => <tr key={price.id} className="border-t border-stone-100 dark:border-stone-800"><Cell>{plan.name}</Cell><Cell>v{price.version}</Cell><Cell>{price.interval === 'annual' ? 'Tahunan' : 'Bulanan'}</Cell><Cell>{idr(price.amount)} <span className="text-stone-500">{price.currency}</span></Cell><Cell>{price.effectiveFrom?.slice(0, 10) ?? '—'}<span className="mt-1 block text-[10px] text-stone-500">s.d. {price.effectiveUntil?.slice(0, 10) ?? 'tanpa tanggal akhir'}</span></Cell><Cell>{price.effectiveSubscriptions}</Cell><Cell><StatusBadge value={price.isCurrent ? 'active' : price.available ? 'pending' : 'expired'} /></Cell></tr>))}</tbody></table>
        </TableFrame>
    </div></AdminLayout>;
}

