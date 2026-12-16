import { Link, useForm, usePage } from '@inertiajs/react';
import { Search, Users } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import AdminActionMenu from '@/Components/Admin/AdminActionMenu';

const roleNames = { admin: 'Admin', owner: 'Owner', cashier: 'Cashier', visitor: 'Visitor' };
const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);
const badge = 'inline-flex items-center rounded-full px-2.5 py-1 text-[10px] font-bold';

function StatusBadge({ children, tone = 'stone' }) {
    const tones = {
        green: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
        amber: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300',
        rose: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300',
        stone: 'bg-stone-100 text-stone-700 dark:bg-stone-800 dark:text-stone-300',
    };
    return <span className={`${badge} ${tones[tone]}`}>{children}</span>;
}

function Filters({ filters }) {
    const form = useForm({ search: filters.search, role: filters.role, status: filters.status, verification: filters.verification });
    const { errors = {} } = usePage().props;
    const submit = (event) => {
        event.preventDefault();
        form.get(route('admin.users.index'), { preserveState: true, preserveScroll: true, replace: true });
    };

    return <form onSubmit={submit} aria-busy={form.processing} className="grid gap-3 rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900 lg:grid-cols-[minmax(220px,1fr)_repeat(3,minmax(130px,0.55fr))_auto]">
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Cari pengguna<input value={form.data.search} onChange={(event) => form.setData('search', event.target.value)} maxLength={100} placeholder="Nama atau email" className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label>
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Role<select value={form.data.role} onChange={(event) => form.setData('role', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950"><option value="">Semua role</option><option value="owner">Owner</option><option value="cashier">Cashier</option><option value="visitor">Visitor</option><option value="admin">Admin</option></select></label>
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Status akun<select value={form.data.status} onChange={(event) => form.setData('status', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950"><option value="">Semua status</option><option value="active">Aktif</option><option value="inactive">Nonaktif</option></select></label>
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Email<select value={form.data.verification} onChange={(event) => form.setData('verification', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950"><option value="">Semua status</option><option value="verified">Terverifikasi</option><option value="unverified">Belum terverifikasi</option></select></label>
        <button type="submit" disabled={form.processing} className="inline-flex h-10 items-center justify-center gap-2 self-end rounded-lg bg-[#56311F] px-4 text-xs font-bold text-white hover:bg-[#432516] disabled:opacity-60"><Search aria-hidden="true" className="h-3.5 w-3.5" />{form.processing ? 'Memuat…' : 'Cari'}</button>
        {Object.values(errors).map((error) => <p key={error} role="alert" className="text-xs text-rose-700 dark:text-rose-300 lg:col-span-full">{error}</p>)}
    </form>;
}

function Pagination({ users }) {
    const links = users.links ?? [];
    const meta = users;
    const pageLinks = links.filter((link) => /^\d+$/.test(String(link.label)));
    const stepLinks = links.filter((link) => String(link.label).includes('Previous') || String(link.label).includes('Next'));
    if (!meta.last_page || meta.last_page <= 1) return null;

    return <nav aria-label="Navigasi halaman pengguna" className="flex flex-wrap items-center justify-between gap-3 border-t border-stone-200 px-4 py-3 dark:border-stone-800">
        <p className="text-xs text-stone-500">Menampilkan {number(meta.from)}–{number(meta.to)} dari {number(meta.total)} pengguna</p>
        <div className="flex items-center gap-1">
            {stepLinks.map((link) => link.url ? <Link key={link.label} href={link.url} preserveScroll className="rounded-lg px-2.5 py-2 text-xs font-semibold text-stone-600 hover:bg-stone-100 dark:text-stone-300 dark:hover:bg-stone-800">{String(link.label).includes('Previous') ? 'Sebelumnya' : 'Berikutnya'}</Link> : <span key={link.label} aria-disabled="true" className="cursor-not-allowed rounded-lg px-2.5 py-2 text-xs font-semibold text-stone-300 dark:text-stone-700">{String(link.label).includes('Previous') ? 'Sebelumnya' : 'Berikutnya'}</span>)}
            {pageLinks.map((link) => link.url ? <Link key={link.label} href={link.url} preserveScroll aria-current={link.active ? 'page' : undefined} className={`min-w-9 rounded-lg px-2.5 py-2 text-center text-xs font-bold ${link.active ? 'bg-[#56311F] text-white' : 'text-stone-600 hover:bg-stone-100 dark:text-stone-300 dark:hover:bg-stone-800'}`}>{link.label}</Link> : <span key={link.label} aria-current={link.active ? 'page' : undefined} className="min-w-9 rounded-lg px-2.5 py-2 text-center text-xs font-bold text-stone-300 dark:text-stone-700">{link.label}</span>)}
        </div>
    </nav>;
}

export default function UsersIndex({ users, filters }) {
    return <AdminLayout title="Pengguna">
        <div className="space-y-5">
            <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between"><div><p className="text-sm text-stone-500 dark:text-stone-400">Akun platform dan ringkasan aktivitas</p><h2 className="mt-1 text-2xl font-extrabold tracking-tight">Users</h2></div><div className="inline-flex items-center gap-2 rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs font-semibold text-stone-600 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-300"><Users aria-hidden="true" className="h-4 w-4 text-amber-900 dark:text-amber-400" />{number(users.total)} akun</div></div>
            <Filters filters={filters} />
            <section className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900" aria-label="Daftar pengguna">
                {users.data?.length ? <>
                    <div className="overflow-x-auto"><table className="w-full min-w-[980px] border-collapse text-left"><thead className="bg-stone-50 text-[10px] font-bold uppercase tracking-wide text-stone-500 dark:bg-stone-950/70"><tr><th scope="col" className="px-4 py-3">Pengguna</th><th scope="col" className="px-4 py-3">Role</th><th scope="col" className="px-4 py-3">Status</th><th scope="col" className="px-4 py-3">Relasi</th><th scope="col" className="px-4 py-3">Aktivitas</th><th scope="col" className="px-4 py-3">Dibuat</th><th scope="col" className="px-4 py-3">Tindakan</th></tr></thead><tbody className="divide-y divide-stone-100 dark:divide-stone-800">{users.data.map((user) => <tr key={user.id} className="transition hover:bg-stone-50/70 dark:hover:bg-stone-800/40"><td className="px-4 py-3.5"><Link href={route('admin.users.show', user.id)} className="group inline-flex items-center gap-3 rounded-lg focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800"><span aria-hidden="true" className="flex h-9 w-9 items-center justify-center rounded-full bg-amber-50 text-xs font-bold text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300">{user.name.split(/\s+/).slice(0, 2).map((part) => part[0]).join('').toUpperCase()}</span><span><span className="block text-xs font-bold text-stone-900 group-hover:text-amber-900 dark:text-stone-100 dark:group-hover:text-amber-300">{user.name}</span><span className="mt-0.5 block text-[11px] text-stone-500">{user.email ?? 'Identitas disamarkan'}</span></span></Link></td><td className="px-4 py-3.5"><StatusBadge>{roleNames[user.role] ?? user.role}</StatusBadge></td><td className="px-4 py-3.5"><div className="flex flex-wrap gap-1.5"><StatusBadge tone={user.isActive ? 'green' : 'rose'}>{user.isActive ? 'Aktif' : 'Nonaktif'}</StatusBadge><StatusBadge tone={user.isVerified ? 'green' : 'amber'}>{user.isVerified ? 'Terverifikasi' : 'Belum verifikasi'}</StatusBadge>{user.isAnonymized && <StatusBadge tone="stone">Anonim</StatusBadge>}</div></td><td className="max-w-52 px-4 py-3.5 text-xs text-stone-600 dark:text-stone-300">{user.relationship}</td><td className="px-4 py-3.5 text-xs text-stone-600 dark:text-stone-300"><span>{number(user.activity.orders)} order</span><span className="mx-1.5 text-stone-300">·</span><span>{number(user.activity.reservations)} reservasi</span><span className="mx-1.5 text-stone-300">·</span><span>{number(user.activity.reviews)} ulasan</span></td><td className="whitespace-nowrap px-4 py-3.5 text-xs text-stone-500">{new Date(`${user.createdAt.replace(' ', 'T')}Z`).toLocaleDateString('id-ID', { timeZone: 'Asia/Jakarta' })}</td><td className="px-4 py-3.5">{user.canAdminister ? <AdminActionMenu actions={[{ label: user.isActive ? 'Nonaktifkan akun' : 'Aktifkan akun', href: route(user.isActive ? 'admin.users.deactivate' : 'admin.users.activate', user.id), danger: user.isActive, description: user.isActive ? 'Akun kehilangan akses aplikasi dan sesi database dicabut. Hubungan serta histori tetap dipertahankan.' : 'Akun akan dapat menggunakan kembali jalur autentikasi yang sudah berlaku.' }]} /> : <span className="text-[11px] text-stone-400">Tidak tersedia</span>}</td></tr>)}</tbody></table></div>
                    <Pagination users={users} />
                </> : <div className="px-6 py-16 text-center"><span className="mx-auto flex h-12 w-12 items-center justify-center rounded-2xl bg-stone-100 text-stone-500 dark:bg-stone-800"><Users aria-hidden="true" className="h-5 w-5" /></span><h3 className="mt-4 text-sm font-bold">Tidak ada pengguna ditemukan</h3><p className="mt-1 text-xs text-stone-500">Ubah kata pencarian atau filter untuk melihat hasil lain.</p></div>}
            </section>
        </div>
    </AdminLayout>;
}
