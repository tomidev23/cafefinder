import { Link, useForm, usePage } from '@inertiajs/react';
import { Search, Wallet } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { CafeField, EmptyState, FilterError, localDateTime, money, PageHeading, Pagination, PeriodFields, StatusBadge, SummaryCard } from '@/Components/Admin/MonitoringUI';

const inputClass = 'mt-1 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950';
const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

export default function PosSessionsIndex({ sessions, cafes, filters, summary }) {
    const form = useForm({ ...filters, status: filters.status ?? '' });
    const { errors = {} } = usePage().props;
    const submit = (event) => {
        event.preventDefault();
        form.get(route('admin.pos-sessions.index'), { preserveScroll: true, preserveState: true, replace: true });
    };

    return <AdminLayout title="POS Sessions">
        <div className="space-y-5">
            <PageHeading eyebrow="Operasional kasir" title="POS Sessions" description="Riwayat shift dan ringkasan kas berdasarkan order serta payment yang tercatat." count={sessions.total} />
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4"><SummaryCard label="Shift" value={number(summary.shifts)} detail={`${number(summary.open)} berlangsung · ${number(summary.closed)} ditutup`} /><SummaryCard label="Transaksi dibayar" value={number(summary.transactions)} /><SummaryCard label="Nilai penjualan" value={money(summary.salesAmount)} detail="Payment paid pada transaksi POS selesai." /><SummaryCard label="Tunai · expected cash shift aktif" value={money(summary.cashAmount)} detail={`Expected pada shift aktif: ${money(summary.expectedOpenCash)}`} /></div>
            <form onSubmit={submit} aria-busy={form.processing} className="grid gap-3 rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900 sm:grid-cols-2 xl:grid-cols-4">
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Cari gerai atau kasir<input value={form.data.search} onChange={(event) => form.setData('search', event.target.value)} maxLength={100} placeholder="Nama gerai / kasir" className={inputClass} /></label>
                <CafeField cafes={cafes} data={form.data} setData={form.setData} />
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Status shift<select value={form.data.status} onChange={(event) => form.setData('status', event.target.value)} className={inputClass}><option value="">Semua status</option><option value="open">Berlangsung</option><option value="closed">Ditutup</option></select></label>
                <PeriodFields data={form.data} setData={form.setData} />
                <div className="flex items-end sm:col-span-2 xl:col-span-4"><button disabled={form.processing} className="inline-flex h-10 items-center gap-2 rounded-lg bg-[#56311F] px-4 text-xs font-bold text-white hover:bg-[#432516] disabled:opacity-60"><Search aria-hidden="true" className="h-3.5 w-3.5" />{form.processing ? 'Memuat…' : 'Terapkan filter'}</button></div>
                <div className="sm:col-span-2 xl:col-span-4"><FilterError errors={errors} /></div>
            </form>
            <section className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900" aria-label="Daftar shift POS">
                {sessions.data?.length ? <><div className="overflow-x-auto"><table className="w-full min-w-[1080px] text-left"><thead className="bg-stone-50 text-[10px] font-bold uppercase tracking-wide text-stone-500 dark:bg-stone-950/70"><tr><th scope="col" className="px-4 py-3">Shift</th><th scope="col" className="px-4 py-3">Gerai / cashier</th><th scope="col" className="px-4 py-3">Status & waktu</th><th scope="col" className="px-4 py-3 text-right">Transaksi</th><th scope="col" className="px-4 py-3 text-right">Penjualan / tunai</th><th scope="col" className="px-4 py-3 text-right">Saldo kas</th></tr></thead><tbody className="divide-y divide-stone-100 dark:divide-stone-800">{sessions.data.map((session) => <tr key={session.id} className="hover:bg-stone-50/70 dark:hover:bg-stone-800/40"><td className="px-4 py-3.5"><Link href={route('admin.pos-sessions.show', session.id)} className="inline-flex items-center gap-2 text-xs font-bold text-amber-950 underline-offset-4 hover:underline dark:text-amber-300"><Wallet aria-hidden="true" className="h-3.5 w-3.5" />Shift #{session.id}</Link></td><td className="px-4 py-3.5 text-xs"><p className="font-semibold">{session.cafe}</p><p className="mt-1 text-stone-500">{session.cashier}</p></td><td className="px-4 py-3.5"><StatusBadge value={session.status} /><p className="mt-1.5 text-[10px] text-stone-500">Buka {localDateTime(session.openedAt)}</p><p className="mt-1 text-[10px] text-stone-500">Tutup {localDateTime(session.closedAt)}</p></td><td className="px-4 py-3.5 text-right text-xs font-bold tabular-nums">{number(session.transactionCount)}</td><td className="px-4 py-3.5 text-right text-xs"><p className="font-bold tabular-nums">{money(session.salesAmount)}</p><p className="mt-1 text-[10px] text-stone-500">Tunai {money(session.cashAmount)}</p></td><td className="px-4 py-3.5 text-right text-xs"><p>Awal {money(session.openingFloat)}</p><p className="mt-1 font-semibold">Expected {money(session.expectedCash)}</p><p className="mt-1 text-stone-500">Aktual {session.actualCash === null ? '—' : money(session.actualCash)}</p><p className="mt-1 text-stone-500">Selisih {session.variance === null ? '—' : money(session.variance)}</p></td></tr>)}</tbody></table></div><Pagination paginator={sessions} label="shift" /></> : <EmptyState title="Tidak ada shift pada filter ini" detail="Ubah periode atau filter untuk melihat shift lainnya." />}
            </section>
            <p role="note" className="rounded-xl border border-stone-200 bg-stone-50 px-4 py-3 text-xs leading-5 text-stone-600 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-400">Expected cash = saldo awal + pembayaran tunai sukses yang tercatat. Data aktual dan selisih hanya tersedia setelah kasir menutup shift.</p>
        </div>
    </AdminLayout>;
}
