import { Link, useForm, usePage } from '@inertiajs/react';
import { CalendarDays, Search } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { CafeField, EmptyState, FilterError, PageHeading, Pagination, PeriodFields, StatusBadge, StatusLabel, SummaryCard } from '@/Components/Admin/MonitoringUI';

const inputClass = 'mt-1 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950';
const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

export default function ReservationsIndex({ reservations, cafes, filters, summary }) {
    const form = useForm({ ...filters, status: filters.status ?? '' });
    const { errors = {} } = usePage().props;
    const submit = (event) => {
        event.preventDefault();
        form.get(route('admin.reservations.index'), { preserveScroll: true, preserveState: true, replace: true });
    };

    return <AdminLayout title="Reservations">
        <div className="space-y-5">
            <PageHeading eyebrow="Layanan gerai" title="Reservations" description="Monitoring read-only reservasi lintas gerai, termasuk gerai archived dan suspended." count={reservations.total} />
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4"><SummaryCard label="Reservasi" value={number(summary.total)} detail="Jumlah record pada periode dan gerai terpilih." /><SummaryCard label="Jumlah tamu" value={number(summary.guests)} /><SummaryCard label="Pending · confirmed" value={`${number(summary.pending)} · ${number(summary.confirmed)}`} /><SummaryCard label="Selesai · batal · ditolak" value={`${number(summary.completed)} · ${number(summary.cancelled)} · ${number(summary.rejected)}`} /></div>
            <form onSubmit={submit} aria-busy={form.processing} className="grid gap-3 rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900 sm:grid-cols-2 xl:grid-cols-4">
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Kode reservasi<input value={form.data.search} onChange={(event) => form.setData('search', event.target.value)} maxLength={100} placeholder="Cari kode booking" className={inputClass} /></label>
                <CafeField cafes={cafes} data={form.data} setData={form.setData} />
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Status<select value={form.data.status} onChange={(event) => form.setData('status', event.target.value)} className={inputClass}><option value="">Semua status</option>{['pending', 'confirmed', 'completed', 'rejected', 'cancelled'].map((status) => <option key={status} value={status}>{StatusLabel({ value: status })}</option>)}</select></label>
                <PeriodFields data={form.data} setData={form.setData} />
                <div className="flex items-end sm:col-span-2 xl:col-span-4"><button disabled={form.processing} className="inline-flex h-10 items-center gap-2 rounded-lg bg-[#56311F] px-4 text-xs font-bold text-white hover:bg-[#432516] disabled:opacity-60"><Search aria-hidden="true" className="h-3.5 w-3.5" />{form.processing ? 'Memuat…' : 'Terapkan filter'}</button></div>
                <div className="sm:col-span-2 xl:col-span-4"><FilterError errors={errors} /></div>
            </form>
            <section className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900" aria-label="Daftar reservasi">
                {reservations.data?.length ? <><div className="overflow-x-auto"><table className="w-full min-w-[780px] text-left"><thead className="bg-stone-50 text-[10px] font-bold uppercase tracking-wide text-stone-500 dark:bg-stone-950/70"><tr><th scope="col" className="px-4 py-3">Reservasi</th><th scope="col" className="px-4 py-3">Gerai</th><th scope="col" className="px-4 py-3">Jadwal</th><th scope="col" className="px-4 py-3">Meja / kapasitas</th><th scope="col" className="px-4 py-3 text-right">Tamu</th><th scope="col" className="px-4 py-3">Status</th></tr></thead><tbody className="divide-y divide-stone-100 dark:divide-stone-800">{reservations.data.map((reservation) => <tr key={reservation.id} className="hover:bg-stone-50/70 dark:hover:bg-stone-800/40"><td className="px-4 py-3.5"><Link href={route('admin.reservations.show', reservation.id)} className="text-xs font-bold text-amber-950 underline-offset-4 hover:underline dark:text-amber-300">{reservation.bookingCode}</Link></td><td className="px-4 py-3.5 text-xs font-semibold">{reservation.cafe}</td><td className="px-4 py-3.5 text-xs"><p className="font-semibold">{reservation.date}</p><p className="mt-1 text-stone-500">{reservation.timeSlot}</p></td><td className="px-4 py-3.5 text-xs">{reservation.table ? <><p>Meja {reservation.table.number} · {reservation.table.zone ?? '—'}</p><p className="mt-1 text-stone-500">Kapasitas {reservation.table.capacity ?? '—'}</p></> : <span className="text-stone-500">Belum ditetapkan</span>}</td><td className="px-4 py-3.5 text-right text-xs font-bold tabular-nums">{number(reservation.guests)}</td><td className="px-4 py-3.5"><StatusBadge value={reservation.status} /></td></tr>)}</tbody></table></div><Pagination paginator={reservations} label="reservasi" /></> : <EmptyState title="Tidak ada reservasi pada filter ini" detail="Ubah periode atau filter untuk melihat reservasi lain." />}
            </section>
            <p role="note" className="rounded-xl border border-stone-200 bg-stone-50 px-4 py-3 text-xs leading-5 text-stone-600 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-400"><CalendarDays aria-hidden="true" className="mr-2 inline h-4 w-4" />Super Admin hanya memantau data. Pengelolaan status reservasi tetap menjadi kewenangan gerai.</p>
        </div>
    </AdminLayout>;
}
