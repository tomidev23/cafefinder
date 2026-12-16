import { Link, useForm, usePage } from '@inertiajs/react';
import { ClipboardList, Search } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { CafeField, EmptyState, FilterError, localDateTime, money, PageHeading, Pagination, paymentMethodLabel, PeriodFields, StatusBadge, StatusLabel, SummaryCard } from '@/Components/Admin/MonitoringUI';

const inputClass = 'mt-1 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950';
const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

function Filters({ filters, cafes, paymentMethods }) {
    const form = useForm({ ...filters, order_status: filters.order_status ?? '', payment_status: filters.payment_status ?? '', payment_method: filters.payment_method ?? '', type: filters.type ?? '', sort: filters.sort ?? 'date', direction: filters.direction ?? 'desc' });
    const { errors = {} } = usePage().props;
    const submit = (event) => {
        event.preventDefault();
        form.get(route('admin.transactions.index'), { preserveScroll: true, preserveState: true, replace: true });
    };

    return <form onSubmit={submit} aria-busy={form.processing} className="grid gap-3 rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900 sm:grid-cols-2 xl:grid-cols-4">
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Nomor order<input value={form.data.search} onChange={(event) => form.setData('search', event.target.value)} maxLength={100} placeholder="Cari nomor order" className={inputClass} /></label>
        <CafeField cafes={cafes} data={form.data} setData={form.setData} />
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Jenis<select value={form.data.type} onChange={(event) => form.setData('type', event.target.value)} className={inputClass}><option value="">Semua jenis</option><option value="pos">POS</option><option value="visitor">Visitor</option></select></label>
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Status order<select value={form.data.order_status} onChange={(event) => form.setData('order_status', event.target.value)} className={inputClass}><option value="">Semua status</option>{['held', 'pending', 'completed', 'served', 'cancelled', 'canceled'].map((status) => <option key={status} value={status}>{StatusLabel({ value: status })}</option>)}</select></label>
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Status pembayaran<select value={form.data.payment_status} onChange={(event) => form.setData('payment_status', event.target.value)} className={inputClass}><option value="">Semua status</option>{['unpaid', 'pending', 'paid', 'failed', 'refunded', 'cancelled'].map((status) => <option key={status} value={status}>{StatusLabel({ value: status })}</option>)}</select></label>
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Metode pembayaran<select value={form.data.payment_method} onChange={(event) => form.setData('payment_method', event.target.value)} className={inputClass}><option value="">Semua metode</option>{paymentMethods.map((method) => <option key={method} value={method}>{paymentMethodLabel(method)}</option>)}</select></label>
        <PeriodFields data={form.data} setData={form.setData} />
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Urutkan<select value={`${form.data.sort}:${form.data.direction}`} onChange={(event) => { const [sort, direction] = event.target.value.split(':'); form.setData((data) => ({ ...data, sort, direction })); }} className={inputClass}><option value="date:desc">Terbaru</option><option value="date:asc">Terlama</option><option value="amount:desc">Nominal terbesar</option><option value="amount:asc">Nominal terkecil</option><option value="cafe:asc">Nama gerai</option><option value="status:asc">Status</option></select></label>
        <div className="flex items-end sm:col-span-2 xl:col-span-4"><button disabled={form.processing} className="inline-flex h-10 items-center gap-2 rounded-lg bg-[#56311F] px-4 text-xs font-bold text-white hover:bg-[#432516] disabled:opacity-60"><Search aria-hidden="true" className="h-3.5 w-3.5" />{form.processing ? 'Memuat…' : 'Terapkan filter'}</button></div>
        <div className="sm:col-span-2 xl:col-span-4"><FilterError errors={errors} /></div>
    </form>;
}

export default function TransactionsIndex({ orders, cafes, filters, paymentSummary, paymentMethods }) {
    return <AdminLayout title="Transaksi gerai">
        <div className="space-y-5">
            <PageHeading eyebrow="Pemantauan keuangan gerai" title="Transaksi gerai" description="Riwayat pesanan dan pembayaran aktual lintas gerai, termasuk gerai arsip dan ditangguhkan." count={orders.total} />
            <div className="grid gap-3 sm:grid-cols-2"><SummaryCard label="Pembayaran berhasil pada periode" value={number(paymentSummary.count)} detail="Dihitung dari record payment berstatus paid berdasarkan paid_at." /><SummaryCard label="Nilai pembayaran tercatat" value={money(paymentSummary.amount)} detail="Nilai pembayaran milik gerai; bukan pendapatan platform CafeFinder." /></div>
            <Filters filters={filters} cafes={cafes} paymentMethods={paymentMethods} />
            <section className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900" aria-label="Daftar transaksi">
                {orders.data?.length ? <><div className="overflow-x-auto"><table className="w-full min-w-[980px] text-left"><thead className="bg-stone-50 text-[10px] font-bold uppercase tracking-wide text-stone-500 dark:bg-stone-950/70"><tr><th scope="col" className="px-4 py-3">Transaksi</th><th scope="col" className="px-4 py-3">Gerai / cashier</th><th scope="col" className="px-4 py-3">Status</th><th scope="col" className="px-4 py-3">Pembayaran</th><th scope="col" className="px-4 py-3 text-right">Nilai order</th><th scope="col" className="px-4 py-3">Waktu</th></tr></thead><tbody className="divide-y divide-stone-100 dark:divide-stone-800">{orders.data.map((order) => <tr key={order.id} className="hover:bg-stone-50/70 dark:hover:bg-stone-800/40"><td className="px-4 py-3.5"><Link href={route('admin.transactions.show', order.id)} className="rounded font-bold text-amber-950 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:text-amber-300">{order.orderCode}</Link><p className="mt-1 text-[10px] uppercase text-stone-500">{order.type === 'pos' ? 'POS' : 'Visitor'}</p></td><td className="px-4 py-3.5 text-xs"><p className="font-semibold">{order.cafe}</p><p className="mt-1 text-stone-500">{order.cashier ?? '—'}</p></td><td className="px-4 py-3.5"><StatusBadge value={order.orderStatus} /><p className="mt-1.5 text-[10px] text-stone-500">Order: {StatusLabel({ value: order.orderStatus })}</p></td><td className="px-4 py-3.5"><StatusBadge value={order.paymentStatus} /><p className="mt-1.5 text-[10px] text-stone-500">{order.paymentMethod ?? '—'} · {order.paymentCount} catatan</p></td><td className="px-4 py-3.5 text-right text-xs"><p className="font-bold tabular-nums">{money(order.totalAmount)}</p><p className="mt-1 text-[10px] text-stone-500">Dibayar: {money(order.paidAmount)}</p></td><td className="whitespace-nowrap px-4 py-3.5 text-xs text-stone-500">{localDateTime(order.orderedAt)}</td></tr>)}</tbody></table></div><Pagination paginator={orders} label="order" /></> : <EmptyState title="Tidak ada transaksi pada filter ini" detail="Ubah periode atau filter untuk melihat catatan transaksi lain." />}
            </section>
            <p role="note" className="rounded-xl border border-stone-200 bg-stone-50 px-4 py-3 text-xs leading-5 text-stone-600 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-400"><ClipboardList aria-hidden="true" className="mr-2 inline h-4 w-4" />Halaman ini hanya untuk monitoring. Tidak tersedia perubahan, void, refund, atau penghapusan transaksi.</p>
        </div>
    </AdminLayout>;
}
