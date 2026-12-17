import { Link } from '@inertiajs/react';
import { ArrowLeft, Banknote, CalendarDays, Coffee, ShoppingBag, Users } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import AdminActionMenu from '@/Components/Admin/AdminActionMenu';

const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

function Badge({ children, tone = 'stone' }) {
    const tones = { green: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300', amber: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300', rose: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300', stone: 'bg-stone-100 text-stone-700 dark:bg-stone-800 dark:text-stone-300' };
    return <span className={`inline-flex rounded-full px-2.5 py-1 text-[10px] font-bold ${tones[tone]}`}>{children}</span>;
}

function DateLabel({ value }) {
    return value ? new Date(`${value.replace(' ', 'T')}Z`).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' }) : '—';
}

function actionsFor(cafe) {
    const actions = [];
    if (cafe.verificationStatus === 'pending') actions.push({ label: 'Setujui gerai', href: route('admin.cafes.approve', cafe.id), description: 'Gerai dapat tampil di katalog setelah diverifikasi dan owner aktif.' });
    if (!cafe.isArchived && !cafe.isSuspended && cafe.verificationStatus === 'approved') actions.push({ label: 'Suspend gerai', href: route('admin.cafes.suspend', cafe.id), danger: true, description: 'Operasi transaksi dan reservasi baru dihentikan.', blockers: 'Shift terbuka, order pending/held, atau reservasi pending/confirmed harus diselesaikan lebih dahulu.' });
    if (!cafe.isArchived && cafe.isSuspended && cafe.ownerIsActive && cafe.verificationStatus === 'approved') actions.push({ label: 'Cabut suspend', href: route('admin.cafes.unsuspend', cafe.id), description: 'Gerai aktif kembali setelah validasi owner dan verifikasi.' });
    if (!cafe.isArchived) actions.push({ label: 'Arsipkan gerai', href: route('admin.cafes.archive', cafe.id), danger: true, description: 'Operasional baru dihentikan dan histori tetap dipertahankan.', blockers: 'Archive ditolak selama terdapat kewajiban operasional aktif.' });
    if (cafe.isArchived && !cafe.isSuspended && cafe.verificationStatus === 'approved' && cafe.ownerIsActive) actions.push({ label: 'Pulihkan gerai', href: route('admin.cafes.restore', cafe.id), description: 'Pemulihan memerlukan owner aktif, verifikasi approved, dan status tidak suspended.' });
    return actions;
}

const countCards = [
    ['Menu aktif', 'menus', Coffee],
    ['Cashier', 'cashiers', Users],
    ['Order', 'orders', ShoppingBag],
    ['Transaksi POS', 'posTransactions', Banknote],
    ['Reservasi', 'reservations', CalendarDays],
];

export default function CafeShow({ cafe, owner, activity }) {
    return <AdminLayout title="Detail gerai">
        <div className="space-y-5">
            <Link href={route('admin.cafes.index')} className="inline-flex items-center gap-2 rounded-lg text-xs font-semibold text-stone-500 hover:text-amber-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:hover:text-amber-300"><ArrowLeft aria-hidden="true" className="h-3.5 w-3.5" />Kembali ke gerai</Link>
            <section className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900 sm:p-7">
                <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between"><div><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">Gerai #{cafe.id}</p><h2 className="mt-1 text-2xl font-extrabold tracking-tight">{cafe.name}</h2><p className="mt-1 text-sm text-stone-500">{cafe.area || 'Area belum diisi'} · {cafe.address || 'Alamat belum diisi'}</p></div><div className="flex flex-wrap items-center gap-2"><Badge tone={cafe.isArchived ? 'rose' : cafe.isSuspended ? 'rose' : cafe.verificationStatus === 'pending' ? 'amber' : 'green'}>{cafe.isArchived ? `Arsip sejak ${new Date(`${cafe.archivedAt.replace(' ', 'T')}Z`).toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta' })}` : cafe.isSuspended ? 'Suspended' : cafe.verificationStatus === 'pending' ? 'Pending verifikasi' : 'Terverifikasi'}</Badge><Badge tone={cafe.isArchived || cafe.isSuspended ? 'rose' : cafe.isOpen ? 'green' : 'amber'}>{cafe.isArchived || cafe.isSuspended ? 'Operasional dihentikan' : cafe.isOpen ? 'Operasional buka' : 'Operasional tutup'}</Badge>{actionsFor(cafe).length > 0 && <AdminActionMenu actions={actionsFor(cafe)} />}</div></div>
                <dl className="mt-6 grid gap-3 border-t border-stone-100 pt-4 text-xs sm:grid-cols-3 dark:border-stone-800"><div><dt className="text-stone-500">Dibuat</dt><dd className="mt-1 font-semibold"><DateLabel value={cafe.createdAt} /></dd></div><div><dt className="text-stone-500">Pembaruan terakhir</dt><dd className="mt-1 font-semibold"><DateLabel value={cafe.updatedAt} /></dd></div><div><dt className="text-stone-500">Slug publik</dt><dd className="mt-1 break-all font-semibold">{cafe.slug}</dd></div></dl>
            </section>

            <section><div className="mb-3"><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">Operasional</p><h3 className="mt-1 text-base font-bold">Ringkasan gerai</h3></div><div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">{countCards.map(([label, key, Icon]) => <article key={key} className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><div className="flex items-center justify-between text-xs font-semibold text-stone-500"><span>{label}</span><Icon aria-hidden="true" className="h-4 w-4 text-amber-900 dark:text-amber-400" /></div><p className="mt-3 text-2xl font-extrabold">{number(cafe.counts[key])}</p></article>)}</div></section>

            <section className="grid gap-4 xl:grid-cols-2">
                <article className="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5 dark:border-stone-800 dark:bg-stone-900"><h3 className="text-sm font-bold">Pemilik gerai</h3>{owner ? <div className="mt-4 rounded-xl border border-stone-100 p-4 dark:border-stone-800"><p className="font-semibold">{owner.name}</p><p className="mt-1 text-xs text-stone-500">{owner.email}</p><div className="mt-3 flex flex-wrap gap-2"><Badge tone={owner.isActive ? 'green' : 'rose'}>{owner.isActive ? 'Akun aktif' : 'Akun nonaktif'}</Badge><Badge tone={owner.isVerified ? 'green' : 'amber'}>{owner.isVerified ? 'Email terverifikasi' : 'Belum verifikasi'}</Badge></div><Link href={route('admin.users.show', owner.id)} className="mt-4 inline-flex items-center gap-2 text-xs font-bold text-amber-900 hover:underline dark:text-amber-300">Lihat profil owner <span aria-hidden="true">→</span></Link></div> : <p className="mt-4 rounded-xl border border-dashed border-stone-200 p-4 text-sm text-stone-500 dark:border-stone-700">Belum ada owner yang terhubung.</p>}</article>
                <article className="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5 dark:border-stone-800 dark:bg-stone-900"><h3 className="text-sm font-bold">Aktivitas terbaru</h3>{activity.length ? <ul className="mt-3 divide-y divide-stone-100 dark:divide-stone-800">{activity.map((item, index) => <li key={`${item.type}-${item.at}-${index}`} className="flex items-center justify-between gap-3 py-3"><div><p className="text-xs font-semibold">{item.type}</p><p className="mt-0.5 text-[11px] text-stone-500">Status: {item.status}</p></div><time className="shrink-0 text-[10px] text-stone-500"><DateLabel value={item.at} /></time></li>)}</ul> : <div className="mt-4 rounded-xl border border-dashed border-stone-200 px-3 py-7 text-center text-xs text-stone-500 dark:border-stone-700">Belum ada aktivitas tercatat.</div>}</article>
            </section>
            <p role="note" className="rounded-xl bg-stone-100 px-4 py-3 text-xs leading-5 text-stone-600 dark:bg-stone-900 dark:text-stone-400">Tindakan platform dicatat sebagai audit log. Transaksi, pembayaran, shift historis, dan status buka/tutup operasional tidak dapat diubah dari halaman ini.</p>
        </div>
    </AdminLayout>;
}
