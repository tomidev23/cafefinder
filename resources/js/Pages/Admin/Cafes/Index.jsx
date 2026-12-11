import { Link, useForm, usePage } from '@inertiajs/react';
import { Building2, Search } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import AdminActionMenu from '@/Components/Admin/AdminActionMenu';

const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

function Badge({ children, tone = 'stone' }) {
    const tones = { green: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300', amber: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300', rose: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300', stone: 'bg-stone-100 text-stone-700 dark:bg-stone-800 dark:text-stone-300' };
    return <span className={`inline-flex rounded-full px-2.5 py-1 text-[10px] font-bold ${tones[tone]}`}>{children}</span>;
}

function Pagination({ cafes }) {
    const links = cafes.links ?? [];
    const meta = cafes;
    if (!meta.last_page || meta.last_page <= 1) return null;
    const numerics = links.filter((link) => /^\d+$/.test(String(link.label)));
    const stepLinks = links.filter((link) => String(link.label).includes('Previous') || String(link.label).includes('Next'));
    return <nav aria-label="Navigasi halaman gerai" className="flex flex-wrap items-center justify-between gap-3 border-t border-stone-200 px-4 py-3 dark:border-stone-800"><p className="text-xs text-stone-500">Menampilkan {number(meta.from)}–{number(meta.to)} dari {number(meta.total)} gerai</p><div className="flex items-center gap-1">{stepLinks.map((link) => link.url ? <Link key={link.label} href={link.url} preserveScroll className="rounded-lg px-2.5 py-2 text-xs font-semibold text-stone-600 hover:bg-stone-100 dark:text-stone-300 dark:hover:bg-stone-800">{String(link.label).includes('Previous') ? 'Sebelumnya' : 'Berikutnya'}</Link> : <span key={link.label} aria-disabled="true" className="cursor-not-allowed rounded-lg px-2.5 py-2 text-xs font-semibold text-stone-300 dark:text-stone-700">{String(link.label).includes('Previous') ? 'Sebelumnya' : 'Berikutnya'}</span>)}{numerics.map((link) => link.url ? <Link key={link.label} href={link.url} preserveScroll aria-current={link.active ? 'page' : undefined} className={`min-w-9 rounded-lg px-2.5 py-2 text-center text-xs font-bold ${link.active ? 'bg-[#56311F] text-white' : 'text-stone-600 hover:bg-stone-100 dark:text-stone-300 dark:hover:bg-stone-800'}`}>{link.label}</Link> : <span key={link.label} aria-current="page" className="min-w-9 rounded-lg bg-[#56311F] px-2.5 py-2 text-center text-xs font-bold text-white">{link.label}</span>)}</div></nav>;
}

function actionsFor(cafe) {
    const actions = [];
    if (cafe.verificationStatus === 'pending') {
        actions.push({ label: 'Setujui gerai', href: route('admin.cafes.approve', cafe.id), description: 'Gerai yang disetujui dapat tampil di katalog dan menerima operasi publik setelah owner aktif.' });
    }
    if (!cafe.isArchived && !cafe.isSuspended && cafe.verificationStatus === 'approved') {
        actions.push({ label: 'Suspend gerai', href: route('admin.cafes.suspend', cafe.id), danger: true, description: 'Gerai tidak dapat menerima transaksi atau reservasi baru sampai suspend dicabut.', blockers: 'Tindakan ditolak selama ada shift terbuka, order pending atau held, maupun reservasi pending atau confirmed.' });
    }
    if (!cafe.isArchived && cafe.isSuspended && cafe.ownerIsActive && cafe.verificationStatus === 'approved') {
        actions.push({ label: 'Cabut suspend', href: route('admin.cafes.unsuspend', cafe.id), description: 'Gerai kembali dapat menerima operasi baru setelah validasi owner dan verifikasi.' });
    }
    if (!cafe.isArchived) {
        actions.push({ label: 'Arsipkan gerai', href: route('admin.cafes.archive', cafe.id), danger: true, description: 'Gerai dikeluarkan dari operasional baru. Data transaksi, shift, dan relasi tetap tersimpan.', blockers: 'Archive ditolak selama ada kewajiban operasional yang belum selesai.' });
    } else if (cafe.ownerIsActive && cafe.verificationStatus === 'approved' && !cafe.isSuspended) {
        actions.push({ label: 'Pulihkan gerai', href: route('admin.cafes.restore', cafe.id), description: 'Gerai dipulihkan setelah pemeriksaan owner aktif, status verifikasi, dan lifecycle.' });
    }
    return actions;
}

export default function CafesIndex({ cafes, filters }) {
    const form = useForm({ search: filters.search, status: filters.status, operation: filters.operation });
    const { errors = {} } = usePage().props;
    const submit = (event) => {
        event.preventDefault();
        form.get(route('admin.cafes.index'), { preserveState: true, preserveScroll: true, replace: true });
    };

    return <AdminLayout title="Cafes">
        <div className="space-y-5">
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between"><div><p className="text-sm text-stone-500 dark:text-stone-400">Status dan aktivitas gerai CafeFinder</p><h2 className="mt-1 text-2xl font-extrabold tracking-tight">Cafes</h2></div><div className="inline-flex items-center gap-2 rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs font-semibold text-stone-600 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-300"><Building2 aria-hidden="true" className="h-4 w-4 text-amber-900 dark:text-amber-400" />{number(cafes.total)} gerai</div></div>
            <form onSubmit={submit} aria-busy={form.processing} className="grid gap-3 rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900 lg:grid-cols-[minmax(220px,1fr)_repeat(2,minmax(150px,0.5fr))_auto]">
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Cari gerai<input value={form.data.search} onChange={(event) => form.setData('search', event.target.value)} maxLength={100} placeholder="Nama gerai" className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Status gerai<select value={form.data.status} onChange={(event) => form.setData('status', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950"><option value="">Semua status</option><option value="active">Aktif</option><option value="pending">Pending</option><option value="suspended">Suspended</option><option value="archived">Arsip</option></select></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Operasional<select value={form.data.operation} onChange={(event) => form.setData('operation', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950"><option value="">Buka dan tutup</option><option value="open">Buka</option><option value="closed">Tutup</option></select></label>
                <button type="submit" disabled={form.processing} className="inline-flex h-10 items-center justify-center gap-2 self-end rounded-lg bg-[#56311F] px-4 text-xs font-bold text-white hover:bg-[#432516] disabled:opacity-60"><Search aria-hidden="true" className="h-3.5 w-3.5" />{form.processing ? 'Memuat…' : 'Cari'}</button>
                {Object.values(errors).map((error) => <p key={error} role="alert" className="text-xs text-rose-700 dark:text-rose-300 lg:col-span-full">{error}</p>)}
            </form>
                    <section className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900" aria-label="Daftar gerai">
                {cafes.data?.length ? <><div className="overflow-x-auto"><table className="w-full min-w-[1050px] border-collapse text-left"><thead className="bg-stone-50 text-[10px] font-bold uppercase tracking-wide text-stone-500 dark:bg-stone-950/70"><tr><th scope="col" className="px-4 py-3">Gerai</th><th scope="col" className="px-4 py-3">Owner</th><th scope="col" className="px-4 py-3">Status</th><th scope="col" className="px-4 py-3">Menu · Cashier</th><th scope="col" className="px-4 py-3">Order · POS</th><th scope="col" className="px-4 py-3">Reservasi</th><th scope="col" className="px-4 py-3">Tindakan</th></tr></thead><tbody className="divide-y divide-stone-100 dark:divide-stone-800">{cafes.data.map((cafe) => <tr key={cafe.id} className="transition hover:bg-stone-50/70 dark:hover:bg-stone-800/40"><td className="px-4 py-3.5"><Link href={route('admin.cafes.show', cafe.id)} className="group inline-flex items-center gap-3 rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800"><span aria-hidden="true" className="flex h-9 w-9 items-center justify-center rounded-xl bg-amber-50 text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300"><Building2 className="h-4 w-4" /></span><span><span className="block text-xs font-bold group-hover:text-amber-900 dark:group-hover:text-amber-300">{cafe.name}</span><span className="mt-0.5 block text-[11px] text-stone-500">{cafe.area || 'Area belum diisi'}</span></span></Link></td><td className="px-4 py-3.5"><p className="text-xs font-semibold">{cafe.owner || 'Belum ada owner'}</p><p className="mt-1 text-[10px] text-stone-500">{cafe.ownerIsActive ? 'Akun owner aktif' : 'Owner belum aktif/terhubung'}</p></td><td className="px-4 py-3.5"><div className="flex flex-wrap gap-1.5"><Badge tone={cafe.isArchived ? 'rose' : cafe.isSuspended ? 'rose' : cafe.verificationStatus === 'pending' ? 'amber' : 'green'}>{cafe.isArchived ? 'Arsip' : cafe.isSuspended ? 'Suspended' : cafe.verificationStatus === 'pending' ? 'Pending verifikasi' : 'Terverifikasi'}</Badge><Badge tone={cafe.isArchived || cafe.isSuspended ? 'rose' : cafe.isOpen ? 'green' : 'amber'}>{cafe.isArchived || cafe.isSuspended ? 'Operasional dihentikan' : cafe.isOpen ? 'Buka' : 'Tutup'}</Badge></div></td><td className="px-4 py-3.5 text-xs text-stone-600 dark:text-stone-300">{number(cafe.counts.menus)} menu<span className="mx-1.5 text-stone-300">·</span>{number(cafe.counts.cashiers)} cashier</td><td className="px-4 py-3.5 text-xs text-stone-600 dark:text-stone-300">{number(cafe.counts.orders)} order<span className="mx-1.5 text-stone-300">·</span>{number(cafe.counts.posTransactions)} transaksi POS</td><td className="px-4 py-3.5 text-xs text-stone-600 dark:text-stone-300">{number(cafe.counts.reservations)}</td><td className="px-4 py-3.5">{actionsFor(cafe).length ? <AdminActionMenu actions={actionsFor(cafe)} /> : <span className="text-[11px] text-stone-400">Tidak tersedia</span>}</td></tr>)}</tbody></table></div><Pagination cafes={cafes} /></> : <div className="px-6 py-16 text-center"><span className="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-stone-100 text-stone-500 dark:bg-stone-800"><Building2 aria-hidden="true" className="h-5 w-5" /></span><h3 className="mt-4 text-sm font-bold">Tidak ada gerai ditemukan</h3><p className="mt-1 text-xs text-stone-500">Ubah kata pencarian atau filter untuk melihat hasil lain.</p></div>}
            </section>
        </div>
    </AdminLayout>;
}
