import { Link } from '@inertiajs/react';
import { ArrowLeft, CalendarDays } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { StatusBadge, SummaryCard } from '@/Components/Admin/MonitoringUI';

export default function ReservationShow({ reservation }) {
    return <AdminLayout title={`Reservasi ${reservation.bookingCode}`}>
        <div className="space-y-5">
            <Link href={route('admin.reservations.index')} className="inline-flex items-center gap-2 rounded-lg text-xs font-semibold text-stone-600 hover:text-amber-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:text-stone-300 dark:hover:text-amber-300"><ArrowLeft aria-hidden="true" className="h-4 w-4" />Kembali ke reservasi</Link>
            <header className="flex flex-col gap-3 rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900 sm:flex-row sm:items-start sm:justify-between"><div><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">Detail reservasi</p><h2 className="mt-1 break-all text-2xl font-extrabold tracking-tight">{reservation.bookingCode}</h2><p className="mt-2 text-sm text-stone-500">{reservation.cafe.name}</p></div><StatusBadge value={reservation.status} /></header>
            <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-label="Detail jadwal"><SummaryCard label="Tanggal" value={reservation.date} /><SummaryCard label="Waktu" value={reservation.timeSlot} /><SummaryCard label="Jumlah tamu" value={new Intl.NumberFormat('id-ID').format(reservation.guests)} /><SummaryCard label="Meja" value={reservation.table ? `Meja ${reservation.table.number}` : 'Belum ditetapkan'} detail={reservation.table ? `Kapasitas ${reservation.table.capacity ?? '—'} · ${reservation.table.zone ?? '—'}` : 'Catatan meja tidak tersedia'} /></section>
            <section className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900"><div className="flex items-start gap-3"><span className="rounded-xl bg-amber-50 p-2.5 text-amber-900 dark:bg-amber-950/40 dark:text-amber-300"><CalendarDays aria-hidden="true" className="h-4 w-4" /></span><div><h3 className="text-sm font-bold">Monitoring read-only</h3><p className="mt-1 max-w-2xl text-xs leading-5 text-stone-500">Identitas visitor dan catatan bebas tidak disajikan. Perubahan status reservasi tetap dilakukan oleh gerai melalui alur operasionalnya.</p></div></div></section>
        </div>
    </AdminLayout>;
}
