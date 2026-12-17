import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Activity, Banknote, Building2, CalendarDays, CircleDollarSign, ShoppingBag, Store, Users } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { formatMoney as money } from '@/Components/Admin/formatMoney';

const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

function Metric({ label, value, detail, icon: Icon, emphasis = false }) {
    return <article className={`min-w-0 rounded-2xl border p-4 sm:p-5 ${emphasis ? 'border-amber-900/15 bg-amber-50/70 dark:border-amber-800/40 dark:bg-amber-950/20' : 'border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900'}`}>
        <div className="flex items-start justify-between gap-3"><div className="min-w-0"><p className="text-xs font-semibold text-stone-500 dark:text-stone-400">{label}</p><p className="mt-2 break-words text-2xl font-extrabold tracking-tight tabular-nums [overflow-wrap:anywhere] sm:text-[28px]">{value}</p></div>{Icon && <span className="shrink-0 rounded-xl bg-white/80 p-2.5 text-amber-900 dark:bg-stone-800 dark:text-amber-400"><Icon aria-hidden="true" className="h-4 w-4" /></span>}</div>
        {detail && <p className="mt-2 break-words text-xs leading-5 text-stone-500 dark:text-stone-400">{detail}</p>}
    </article>;
}

function SectionHeading({ eyebrow, title, description }) {
    return <div className="mb-3 flex flex-col gap-1 sm:flex-row sm:items-end sm:justify-between"><div><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">{eyebrow}</p><h3 className="mt-1 text-base font-bold">{title}</h3></div>{description && <p className="max-w-xl text-xs leading-5 text-stone-500 dark:text-stone-400">{description}</p>}</div>;
}

function Trend({ title, rows, format = number }) {
    const max = Math.max(1, ...rows.map((row) => Number(row.value)));
    return <section className="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5 dark:border-stone-800 dark:bg-stone-900">
        <div className="flex items-start justify-between gap-3"><div><h3 className="text-sm font-bold">{title}</h3><p className="mt-1 text-[11px] text-stone-500">Per hari · Asia/Jakarta</p></div><span className="rounded-lg bg-stone-100 px-2 py-1 text-[10px] font-semibold text-stone-600 dark:bg-stone-800">{rows.length} hari aktif</span></div>
        {rows.length ? <div className="mt-5">
            <div className="relative flex h-36 items-end gap-1.5 border-b border-stone-200 pb-1 dark:border-stone-700" role="img" aria-label={`${title}, ${rows.length} titik data`}>
                <div aria-hidden="true" className="pointer-events-none absolute inset-x-0 top-0 border-t border-dashed border-stone-200 dark:border-stone-800" />
                <div aria-hidden="true" className="pointer-events-none absolute inset-x-0 top-1/2 border-t border-dashed border-stone-200 dark:border-stone-800" />
                {rows.map((row) => <div key={row.date} title={`${row.date}: ${format(row.value)}`} className="group flex h-full min-w-1 flex-1 items-end justify-center"><span className="sr-only">{row.date}: {format(row.value)}</span><div className="w-full max-w-8 rounded-t-md bg-amber-800 transition-colors group-hover:bg-amber-600 dark:bg-amber-500 dark:group-hover:bg-amber-300" style={{ height: `${Math.max(3, (Number(row.value) / max) * 100)}%` }} /></div>)}
            </div>
            <div className="mt-2 flex justify-between text-[10px] text-stone-500"><span>{rows[0].date}</span><span>{rows.at(-1).date}</span></div>
        </div> : <div className="mt-5 rounded-xl border border-dashed border-stone-200 px-4 py-8 text-center dark:border-stone-700"><p className="text-sm font-semibold text-stone-600 dark:text-stone-300">Belum ada data pada periode ini</p><p className="mt-1 text-xs text-stone-500">Grafik akan terisi dari aktivitas yang tercatat.</p></div>}
    </section>;
}

function RoleBreakdown({ roles }) {
    const labels = [['owner', 'Pemilik gerai'], ['cashier', 'Kasir'], ['visitor', 'Pengunjung'], ['admin', 'Admin']];
    return <div className="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4">{labels.map(([key, label]) => <div key={key} className="rounded-xl border border-stone-200/80 bg-white/70 px-3 py-2.5 dark:border-stone-700 dark:bg-stone-900/60"><p className="text-[10px] font-semibold uppercase tracking-wide text-stone-500">{label}</p><p className="mt-1 text-lg font-bold">{number(roles[key])}</p></div>)}</div>;
}

export default function Overview({ period, stats, growth, recentActivity }) {
    const [from, setFrom] = useState(period.from);
    const [to, setTo] = useState(period.to);
    const [periodKey, setPeriodKey] = useState(period.key);
    const [loading, setLoading] = useState(false);
    const { errors = {} } = usePage().props;

    const submitPeriod = (event) => {
        event.preventDefault();
        const data = periodKey === 'custom' ? { period: 'custom', from, to } : { period: periodKey };
        router.get(route('admin.index'), data, { preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) });
    };

    return <AdminLayout title="Ikhtisar platform">
        <div className="space-y-8" aria-busy={loading}>
            <div className="flex flex-col gap-4 xl:flex-row xl:items-end xl:justify-between">
                <div><p className="text-sm text-stone-500 dark:text-stone-400">Ringkasan berdasarkan rekaman database</p><h2 className="mt-1 text-2xl font-extrabold tracking-tight sm:text-3xl">Selamat datang di CafeFinder</h2><p className="mt-2 text-sm text-stone-500 dark:text-stone-400">Pantau skala dan aktivitas platform dalam satu tempat.</p></div>
                <form onSubmit={submitPeriod} aria-busy={loading} className="grid w-full grid-cols-1 items-end gap-2.5 rounded-2xl border border-stone-200 bg-white p-3 dark:border-stone-800 dark:bg-stone-900 sm:grid-cols-2 xl:w-auto xl:min-w-[34rem] xl:grid-cols-4">
                    <label className="min-w-0 text-[11px] font-semibold text-stone-600 dark:text-stone-300">Periode<select aria-label="Pilih periode laporan" value={periodKey} onChange={(event) => setPeriodKey(event.target.value)} className="mt-1 block min-h-10 w-full rounded-lg border-stone-300 bg-white py-2 text-xs dark:border-stone-700 dark:bg-stone-800"><option value="today">Hari ini</option><option value="7d">7 hari terakhir</option><option value="30d">30 hari terakhir</option><option value="month">Bulan ini</option><option value="custom">Rentang khusus</option></select></label>
                    {periodKey === 'custom' && <><label className="min-w-0 text-[11px] font-semibold text-stone-600 dark:text-stone-300">Dari<input aria-label="Tanggal awal" type="date" value={from} onChange={(event) => setFrom(event.target.value)} className="mt-1 block min-h-10 w-full min-w-0 rounded-lg border-stone-300 bg-white py-2 text-xs dark:border-stone-700 dark:bg-stone-800" /></label><label className="min-w-0 text-[11px] font-semibold text-stone-600 dark:text-stone-300">Sampai<input aria-label="Tanggal akhir" type="date" value={to} onChange={(event) => setTo(event.target.value)} className="mt-1 block min-h-10 w-full min-w-0 rounded-lg border-stone-300 bg-white py-2 text-xs dark:border-stone-700 dark:bg-stone-800" /></label></>}
                    <button type="submit" disabled={loading} className="cf-focus-visible min-h-10 rounded-lg bg-[var(--cf-brand-primary)] px-4 text-xs font-bold text-white transition hover:bg-[var(--cf-brand-primary-hover)] disabled:cursor-wait disabled:opacity-60">{loading ? 'Memuat…' : 'Terapkan'}</button>
                    <p className="text-[10px] text-stone-500 sm:col-span-2 xl:col-span-4">Rentang data: {period.from} – {period.to} · {period.timezone}</p>
                    {Object.values(errors).map((error) => <p key={error} role="alert" className="text-xs text-rose-700 sm:col-span-2 xl:col-span-4">{error}</p>)}
                </form>
            </div>

            {loading && <p role="status" className="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-950 dark:bg-amber-950/30 dark:text-amber-200">Memuat statistik periode…</p>}

            <section>
                <SectionHeading eyebrow="Platform" title="Pengguna" description="Jumlah akun berdasarkan peran dan status akun." />
                <div className="grid gap-3 lg:grid-cols-[minmax(220px,0.7fr)_minmax(0,1.3fr)]">
                    <Metric label="Total pengguna" value={number(stats.users.total)} detail={`${number(stats.users.active)} aktif · ${number(stats.users.inactive)} nonaktif`} icon={Users} emphasis />
                    <div className="rounded-2xl border border-stone-200 bg-stone-50 p-3 dark:border-stone-800 dark:bg-stone-900/60"><p className="px-1 text-xs font-semibold text-stone-500">Komposisi role</p><RoleBreakdown roles={stats.users.roles} /></div>
                </div>
            </section>

            <section>
                <SectionHeading eyebrow="Platform" title="Gerai" description="Status arsip terpisah dari status buka atau tutup operasional." />
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <Metric label="Total gerai" value={number(stats.cafes.total)} detail={`${number(stats.cafes.registered)} terdaftar dalam periode`} icon={Building2} emphasis />
                    <Metric label="Aktif · Menunggu" value={`${number(stats.cafes.active)} · ${number(stats.cafes.pending)}`} detail={`${number(stats.cafes.archived)} arsip · ${number(stats.cafes.suspended)} ditangguhkan`} icon={Store} />
                    <Metric label="Sedang buka" value={number(stats.cafes.open)} detail="Berdasarkan status operasional" icon={Store} />
                    <Metric label="Sedang tutup" value={number(stats.cafes.closed)} detail="Termasuk gerai yang diarsipkan" icon={Building2} />
                </div>
            </section>

            <section>
                <SectionHeading eyebrow="Aktivitas" title="Transaksi gerai" description="Nilai order dan pembayaran milik gerai. Ini bukan pendapatan platform CafeFinder." />
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <Metric label="Pesanan pengunjung" value={number(stats.orders.total)} detail={`${number(stats.orders.pending)} menunggu · ${number(stats.orders.completed)} selesai · ${number(stats.orders.cancelled)} batal`} icon={ShoppingBag} />
                    <Metric label="Nilai pesanan tertunda" value={money(stats.orders.pendingAmount)} detail="Nilai pesanan tertunda; pembayaran berhasil tetap dihitung dari catatan pembayaran." icon={CircleDollarSign} />
                    <Metric label="Transaksi POS" value={number(stats.pos.transactions)} detail={`Nilai transaksi tercatat: ${money(stats.pos.transactionValue)}`} icon={Banknote} />
                    <Metric label="Pembayaran berhasil" value={money(stats.payments.amount)} detail={`${number(stats.payments.successful)} pembayaran berstatus berhasil`} icon={CircleDollarSign} emphasis />
                </div>
            </section>

            <section>
                <SectionHeading eyebrow="Layanan" title="Reservasi" description="Status reservasi dihitung dari catatan database pada periode terpilih." />
                <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                    <Metric label="Total reservasi" value={number(stats.reservations.total)} detail={`${number(stats.reservations.pending)} pending · ${number(stats.reservations.confirmed)} dikonfirmasi`} icon={CalendarDays} emphasis />
                    <Metric label="Selesai" value={number(stats.reservations.completed)} detail="Reservasi dengan status completed" icon={CalendarDays} />
                    <Metric label="Dibatalkan" value={number(stats.reservations.cancelled)} detail="Reservasi dengan status cancelled" icon={CalendarDays} />
                    <Metric label="Ditolak" value={number(stats.reservations.rejected)} detail="Reservasi dengan status rejected" icon={CalendarDays} />
                </div>
            </section>

            <section>
                <SectionHeading eyebrow="Analitik" title="Tren platform" description="Grafik memakai data aktual dan zona waktu laporan Asia/Jakarta." />
                <div className="grid gap-3 lg:grid-cols-2"><Trend title="Pertumbuhan pengguna" rows={growth.users} /><Trend title="Pertumbuhan gerai" rows={growth.cafes} /><Trend title="Order tercatat" rows={growth.orders} /><Trend title="Pembayaran berhasil (IDR)" rows={growth.payments} format={money} /><Trend title="Reservasi tercatat" rows={growth.reservations} /></div>
            </section>

            <section className="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5 dark:border-stone-800 dark:bg-stone-900">
                <div className="flex items-center gap-2"><Activity aria-hidden="true" className="h-4 w-4 text-amber-900 dark:text-amber-400" /><h3 className="text-sm font-bold">Aktivitas terbaru</h3></div>
                {recentActivity.length ? <ul className="mt-3 divide-y divide-stone-100 dark:divide-stone-800">{recentActivity.map((item, index) => <li key={`${item.type}-${item.at}-${index}`} className="flex flex-wrap items-center justify-between gap-2 py-3"><span className="text-sm text-stone-700 dark:text-stone-200">{item.label}</span><time className="text-xs text-stone-500">{new Date(`${item.at.replace(' ', 'T')}Z`).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' })}</time></li>)}</ul> : <div className="mt-4 rounded-xl border border-dashed border-stone-200 px-4 py-8 text-center dark:border-stone-700"><p className="text-sm font-semibold">Belum ada aktivitas</p><p className="mt-1 text-xs text-stone-500">Aktivitas platform yang tercatat akan muncul di sini.</p></div>}
                <p className="mt-4 rounded-xl bg-stone-50 p-3 text-xs leading-5 text-stone-600 dark:bg-stone-950 dark:text-stone-400">Pendapatan platform belum tersedia. Nilai transaksi dan pembayaran pada ringkasan ini milik gerai.</p>
            </section>
        </div>
    </AdminLayout>;
}
