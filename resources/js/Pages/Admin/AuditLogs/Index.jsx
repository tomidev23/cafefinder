import { Link, useForm, usePage } from '@inertiajs/react';
import { Activity, Search } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';

const number = (value) => new Intl.NumberFormat('id-ID').format(Number(value) || 0);

function Pagination({ logs }) {
    if (!logs.last_page || logs.last_page <= 1) return null;
    return <nav aria-label="Navigasi halaman audit" className="flex flex-wrap items-center justify-between gap-3 border-t border-stone-200 px-4 py-3 dark:border-stone-800"><p className="text-xs text-stone-500">Menampilkan {number(logs.from)}–{number(logs.to)} dari {number(logs.total)} aktivitas</p><div className="flex gap-2">{logs.links.filter((item) => ['Previous', 'Next'].some((name) => String(item.label).includes(name))).map((item) => item.url ? <Link key={item.label} href={item.url} preserveScroll className="rounded-lg px-3 py-2 text-xs font-semibold hover:bg-stone-100 dark:hover:bg-stone-800">{String(item.label).includes('Previous') ? 'Sebelumnya' : 'Berikutnya'}</Link> : <span key={item.label} aria-disabled="true" className="rounded-lg px-3 py-2 text-xs text-stone-400">{String(item.label).includes('Previous') ? 'Sebelumnya' : 'Berikutnya'}</span>)}</div></nav>;
}

export default function AuditLogsIndex({ logs, filters }) {
    const form = useForm(filters);
    const { errors = {} } = usePage().props;
    const submit = (event) => {
        event.preventDefault();
        form.get(route('admin.audit.index'), { preserveScroll: true, preserveState: true, replace: true });
    };

    return <AdminLayout title="Audit Logs">
        <div className="space-y-5">
            <header><p className="text-sm text-stone-500 dark:text-stone-400">Jejak tindakan administratif yang tersimpan</p><h2 className="mt-1 text-2xl font-extrabold tracking-tight">Audit Logs</h2></header>
            <form onSubmit={submit} className="grid gap-3 rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900 sm:grid-cols-2 xl:grid-cols-6">
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Action<input value={form.data.action} onChange={(event) => form.setData('action', event.target.value)} maxLength={100} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">ID actor<input type="number" min="1" value={form.data.actor} onChange={(event) => form.setData('actor', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Jenis target<select value={form.data.target_type} onChange={(event) => form.setData('target_type', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950"><option value="">Semua</option><option value="user">User</option><option value="cafe">Cafe</option><option value="review">Review</option><option value="review_reply">Balasan review</option></select></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">ID target<input value={form.data.target_id} onChange={(event) => form.setData('target_id', event.target.value)} maxLength={64} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Dari tanggal<input type="date" value={form.data.from} onChange={(event) => form.setData('from', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label>
                <div className="flex flex-col gap-2"><label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Sampai tanggal<input type="date" value={form.data.to} onChange={(event) => form.setData('to', event.target.value)} className="mt-1.5 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label><button type="submit" disabled={form.processing} className="inline-flex min-h-9 items-center justify-center gap-2 rounded-lg bg-[#56311F] px-3 text-xs font-bold text-white disabled:opacity-60"><Search aria-hidden="true" className="h-3.5 w-3.5" />{form.processing ? 'Memuat…' : 'Filter'}</button></div>
                {Object.values(errors).map((error) => <p role="alert" key={error} className="text-xs text-rose-700 dark:text-rose-300 xl:col-span-full">{error}</p>)}
            </form>
            <section aria-label="Riwayat audit administratif" className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900">
                {logs.data.length ? <><div className="overflow-x-auto"><table className="w-full min-w-[780px] text-left"><thead className="bg-stone-50 text-[10px] font-bold uppercase tracking-wide text-stone-500 dark:bg-stone-950/70"><tr><th scope="col" className="px-4 py-3">Waktu</th><th scope="col" className="px-4 py-3">Administrator</th><th scope="col" className="px-4 py-3">Tindakan</th><th scope="col" className="px-4 py-3">Target</th><th scope="col" className="px-4 py-3">Detail</th></tr></thead><tbody className="divide-y divide-stone-100 dark:divide-stone-800">{logs.data.map((log) => <tr key={log.id}><td className="whitespace-nowrap px-4 py-3.5 text-xs text-stone-500">{new Date(`${log.createdAt.replace(' ', 'T')}Z`).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' })}</td><td className="px-4 py-3.5 text-xs"><span className="font-semibold">{log.actor?.name ?? 'Actor tidak tersedia'}</span><span className="mt-0.5 block text-[10px] text-stone-500">ID {log.actor?.id ?? '—'}</span></td><td className="px-4 py-3.5"><span className="rounded-full bg-amber-50 px-2.5 py-1 text-[10px] font-bold text-amber-950 dark:bg-amber-950/40 dark:text-amber-200">{log.action}</span></td><td className="px-4 py-3.5 text-xs text-stone-600 dark:text-stone-300">{log.targetType} #{log.targetId}</td><td className="px-4 py-3.5"><Link href={route('admin.audit.show', log.id)} className="rounded-lg px-2.5 py-2 text-xs font-bold text-[#56311F] hover:bg-amber-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:text-amber-300 dark:hover:bg-amber-950/40">Lihat detail</Link></td></tr>)}</tbody></table></div><Pagination logs={logs} /></> : <div className="px-6 py-16 text-center"><Activity aria-hidden="true" className="mx-auto h-6 w-6 text-stone-400" /><h3 className="mt-4 text-sm font-bold">Belum ada aktivitas audit</h3><p className="mt-1 text-xs text-stone-500">Aktivitas administratif akan muncul setelah ada perubahan yang tercatat.</p></div>}
            </section>
            <p className="text-xs leading-5 text-stone-500">Audit log dapat dibaca administrator. Aplikasi tidak menyediakan edit atau hapus; akses langsung ke database berada di luar perlindungan level aplikasi.</p>
        </div>
    </AdminLayout>;
}
