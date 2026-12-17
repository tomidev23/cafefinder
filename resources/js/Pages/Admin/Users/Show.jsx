import { Link } from '@inertiajs/react';
import { ArrowLeft, Building2, CalendarDays, MessageSquareText, ShoppingBag, UserRound } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import AdminActionMenu from '@/Components/Admin/AdminActionMenu';

const roleNames = { admin: 'Admin', owner: 'Owner', cashier: 'Cashier', visitor: 'Visitor' };
const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

function Badge({ children, tone = 'stone' }) {
    const styles = { green: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300', amber: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300', rose: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300', stone: 'bg-stone-100 text-stone-700 dark:bg-stone-800 dark:text-stone-300' };
    return <span className={`inline-flex rounded-full px-2.5 py-1 text-[10px] font-bold ${styles[tone]}`}>{children}</span>;
}

function DateLabel({ value }) {
    return value ? new Date(`${value.replace(' ', 'T')}Z`).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' }) : '—';
}

export default function UserShow({ user, relationship, activity, recentActivity }) {
    const cards = [
        ['Order', activity.orders, ShoppingBag],
        ['Reservasi', activity.reservations, CalendarDays],
        ['Ulasan', activity.reviews, MessageSquareText],
    ];

    return <AdminLayout title="Detail pengguna">
        <div className="space-y-5">
            <Link href={route('admin.users.index')} className="inline-flex items-center gap-2 rounded-lg text-xs font-semibold text-stone-500 hover:text-amber-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:hover:text-amber-300"><ArrowLeft aria-hidden="true" className="h-3.5 w-3.5" />Kembali ke pengguna</Link>
            <section className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900 sm:p-7">
                <div className="flex flex-col gap-5 sm:flex-row sm:items-start sm:justify-between">
                    <div className="flex min-w-0 items-center gap-4"><span aria-hidden="true" className="flex h-14 w-14 shrink-0 items-center justify-center rounded-2xl bg-amber-50 text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300"><UserRound className="h-6 w-6" /></span><div className="min-w-0"><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">User #{user.id}</p><h2 className="mt-1 truncate text-xl font-extrabold sm:text-2xl">{user.name}</h2><p className="mt-1 truncate text-sm text-stone-500">{user.email ?? 'Identitas disamarkan untuk privasi'}</p></div></div>
                    <div className="flex flex-wrap items-center gap-2"><Badge>{roleNames[user.role] ?? user.role}</Badge><Badge tone={user.isActive ? 'green' : 'rose'}>{user.isActive ? 'Aktif' : 'Nonaktif'}</Badge><Badge tone={user.isVerified ? 'green' : 'amber'}>{user.isVerified ? 'Email terverifikasi' : 'Belum verifikasi'}</Badge>{user.isAnonymized && <Badge>Akun anonim</Badge>}{user.canAdminister && <AdminActionMenu actions={[{ label: user.isActive ? 'Nonaktifkan akun' : 'Aktifkan akun', href: route(user.isActive ? 'admin.users.deactivate' : 'admin.users.activate', user.id), danger: user.isActive, description: user.isActive ? 'Akun kehilangan akses aplikasi dan sesi database dicabut. Hubungan serta histori tetap dipertahankan.' : 'Akun akan dapat menggunakan kembali jalur autentikasi yang sudah berlaku.' }]} />}</div>
                </div>
                <dl className="mt-7 grid gap-4 border-t border-stone-100 pt-5 text-xs sm:grid-cols-2 dark:border-stone-800"><div><dt className="text-stone-500">Terdaftar</dt><dd className="mt-1 font-semibold"><DateLabel value={user.createdAt} /></dd></div><div><dt className="text-stone-500">Pembaruan akun</dt><dd className="mt-1 font-semibold"><DateLabel value={user.updatedAt} /></dd></div>{user.deactivatedAt && <div><dt className="text-stone-500">Dinonaktifkan</dt><dd className="mt-1 font-semibold"><DateLabel value={user.deactivatedAt} /></dd></div>}</dl>
            </section>

            <section><div className="mb-3"><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">Ringkasan</p><h3 className="mt-1 text-base font-bold">Aktivitas tercatat</h3></div><div className="grid gap-3 sm:grid-cols-3">{cards.map(([label, value, Icon]) => <article key={label} className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><div className="flex items-center justify-between text-xs font-semibold text-stone-500"><span>{label}</span><Icon aria-hidden="true" className="h-4 w-4 text-amber-900 dark:text-amber-400" /></div><p className="mt-3 text-2xl font-extrabold">{number(value)}</p></article>)}</div></section>

            <section className="grid gap-4 xl:grid-cols-2">
                <article className="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5 dark:border-stone-800 dark:bg-stone-900"><h3 className="text-sm font-bold">Relasi platform</h3>
                    {user.role === 'owner' && <div className="mt-4 space-y-2">{relationship?.length ? relationship.map((cafe) => <div key={cafe.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-stone-100 p-3 dark:border-stone-800"><span className="flex items-center gap-2 text-sm font-semibold"><Building2 aria-hidden="true" className="h-4 w-4 text-amber-900 dark:text-amber-400" />{cafe.name}</span><span className="text-xs text-stone-500">{cafe.area || 'Area belum diisi'} · {cafe.isArchived ? 'Arsip' : cafe.isOpen ? 'Buka' : 'Tutup'}</span></div>) : <p className="mt-4 text-sm text-stone-500">Belum memiliki gerai terhubung.</p>}</div>}
                    {user.role === 'cashier' && <div className="mt-4 rounded-xl border border-stone-100 p-3 dark:border-stone-800">{relationship ? <><p className="text-sm font-semibold">{relationship.name}</p><p className="mt-1 text-xs text-stone-500">{relationship.isArchived ? 'Gerai arsip' : 'Terhubung ke gerai'}</p></> : <p className="text-sm text-stone-500">Belum terhubung ke gerai.</p>}</div>}
                    {user.role === 'visitor' && <p className="mt-4 rounded-xl border border-stone-100 p-3 text-sm text-stone-600 dark:border-stone-800 dark:text-stone-300">{user.isAnonymized ? 'Identitas autentikasi dan informasi pribadi telah dianonimkan.' : 'Akun pengunjung CafeFinder.'}</p>}
                    {user.role === 'admin' && <p className="mt-4 rounded-xl border border-stone-100 p-3 text-sm text-stone-600 dark:border-stone-800 dark:text-stone-300">Administrator platform tidak memiliki relasi operasional POS otomatis.</p>}
                </article>
                <article className="rounded-2xl border border-stone-200 bg-white p-4 sm:p-5 dark:border-stone-800 dark:bg-stone-900"><h3 className="text-sm font-bold">Aktivitas terbaru</h3>{recentActivity.length ? <ul className="mt-3 divide-y divide-stone-100 dark:divide-stone-800">{recentActivity.map((item, index) => <li key={`${item.type}-${item.at}-${index}`} className="flex items-center justify-between gap-3 py-3"><div><p className="text-xs font-semibold">{item.type}</p><p className="mt-0.5 text-[11px] text-stone-500">Status: {item.status}</p></div><time className="shrink-0 text-[10px] text-stone-500"><DateLabel value={item.at} /></time></li>)}</ul> : <div className="mt-4 rounded-xl border border-dashed border-stone-200 px-3 py-7 text-center text-xs text-stone-500 dark:border-stone-700">Belum ada aktivitas untuk ditampilkan.</div>}</article>
            </section>
            {user.isAnonymized && <p role="note" className="rounded-xl bg-stone-100 px-4 py-3 text-xs leading-5 text-stone-600 dark:bg-stone-900 dark:text-stone-400">Riwayat finansial tetap tersimpan. Data ini tidak menampilkan email asli, nomor telepon, kredensial, maupun isi teks bebas.</p>}
        </div>
    </AdminLayout>;
}
