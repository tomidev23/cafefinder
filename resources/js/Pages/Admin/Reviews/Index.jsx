import { Link, useForm, usePage } from '@inertiajs/react';
import { Search, Star } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';
import { EmptyState, FilterError, PageHeading, Pagination, PeriodFields } from '@/Components/Admin/MonitoringUI';
import AdminActionMenu from '@/Components/Admin/AdminActionMenu';

const inputClass = 'mt-1 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950';
const reasonOptions = [
    ['spam', 'Spam'], ['harassment', 'Pelecehan'], ['inappropriate_content', 'Konten tidak pantas'],
    ['personal_information', 'Informasi pribadi'], ['fraudulent_review', 'Ulasan tidak autentik'],
    ['policy_violation', 'Pelanggaran kebijakan'], ['restored_after_review', 'Dipulihkan setelah peninjauan'],
];
const visibilityLabels = { visible: 'Visible', admin_hidden: 'Hidden by Admin', privacy_hold: 'Privacy Hold', admin_hidden_privacy_hold: 'Hidden by Admin + Privacy Hold' };
const visibilityClasses = {
    visible: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
    admin_hidden: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300',
    privacy_hold: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300',
    admin_hidden_privacy_hold: 'bg-violet-50 text-violet-800 dark:bg-violet-950/50 dark:text-violet-300',
};

export default function ReviewsIndex({ reviews, cafes, filters, ratingDistribution }) {
    const form = useForm({ ...filters, rating: filters.rating ?? '', status: filters.status ?? '' });
    const { errors = {} } = usePage().props;
    const submit = (event) => {
        event.preventDefault();
        form.get(route('admin.reviews.index'), { preserveScroll: true, preserveState: true, replace: true });
    };

    return <AdminLayout title="Ulasan">
        <div className="space-y-5">
            <PageHeading eyebrow="Reputasi gerai" title="Ulasan" description="Pemantauan ulasan dan balasan tanpa identitas pengunjung. Konten yang ditahan setelah anonimisasi tidak ditampilkan." count={reviews.total} />
            <section aria-label="Distribusi rating publik" className="grid gap-3 sm:grid-cols-5">{ratingDistribution.map((item) => <article key={item.rating} className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900"><div className="flex items-center gap-1.5 text-amber-700 dark:text-amber-400"><Star aria-hidden="true" className="h-4 w-4 fill-current" /><span className="text-sm font-bold">{item.rating}</span></div><p className="mt-2 text-2xl font-extrabold tabular-nums">{new Intl.NumberFormat('id-ID').format(item.count)}</p><p className="text-[11px] text-stone-500">ulasan terlihat</p></article>)}</section>
            <form onSubmit={submit} aria-busy={form.processing} className="grid gap-3 rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900 sm:grid-cols-2 xl:grid-cols-4">
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Cari gerai atau teks terlihat<input value={form.data.search} onChange={(event) => form.setData('search', event.target.value)} maxLength={100} className={inputClass} /></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Gerai<select value={form.data.cafe_id} onChange={(event) => form.setData('cafe_id', event.target.value)} className={inputClass}><option value="">Semua gerai</option>{cafes.map((cafe) => <option key={cafe.id} value={cafe.id}>{cafe.name}</option>)}</select></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Rating<select value={form.data.rating} onChange={(event) => form.setData('rating', event.target.value)} className={inputClass}><option value="">Semua rating</option>{[5, 4, 3, 2, 1].map((rating) => <option key={rating} value={rating}>{rating} bintang</option>)}</select></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Visibilitas<select value={form.data.status} onChange={(event) => form.setData('status', event.target.value)} className={inputClass}><option value="">Semua status</option><option value="visible">Visible</option><option value="admin_hidden">Hidden by Admin</option><option value="privacy_hold">Privacy Hold</option><option value="admin_hidden_privacy_hold">Hidden by Admin + Privacy Hold</option></select></label>
                <PeriodFields data={form.data} setData={form.setData} />
                <div className="flex items-end"><button disabled={form.processing} className="inline-flex h-10 items-center gap-2 rounded-lg bg-[#56311F] px-4 text-xs font-bold text-white disabled:opacity-60"><Search aria-hidden="true" className="h-3.5 w-3.5" />{form.processing ? 'Memuat…' : 'Terapkan filter'}</button></div>
                <div className="sm:col-span-2 xl:col-span-4"><FilterError errors={errors} /></div>
            </form>
            <section className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900" aria-label="Daftar ulasan">
                {reviews.data?.length ? <><div className="overflow-x-auto"><table className="w-full min-w-[1040px] text-left"><thead className="bg-stone-50 text-[10px] font-bold uppercase tracking-wide text-stone-500 dark:bg-stone-950/70"><tr><th scope="col" className="px-4 py-3">Ulasan</th><th scope="col" className="px-4 py-3">Gerai</th><th scope="col" className="px-4 py-3">Rating</th><th scope="col" className="px-4 py-3">Visibilitas</th><th scope="col" className="px-4 py-3">Alasan hide</th><th scope="col" className="px-4 py-3">Diterbitkan</th><th scope="col" className="px-4 py-3">Tindakan</th></tr></thead><tbody className="divide-y divide-stone-100 dark:divide-stone-800">{reviews.data.map((review) => <tr key={review.id} className="hover:bg-stone-50/70 dark:hover:bg-stone-800/40"><td className="px-4 py-4"><Link href={route('admin.reviews.show', review.id)} className="rounded text-xs font-bold text-amber-950 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:text-amber-300">Review #{review.id}</Link><p className="mt-1 max-w-xl truncate text-xs text-stone-600 dark:text-stone-300">{review.content ?? 'Teks disembunyikan untuk pemeriksaan privasi.'}</p></td><td className="px-4 py-4 text-xs font-semibold">{review.cafe.name}</td><td className="px-4 py-4 text-xs font-bold">★ {review.rating}/5</td><td className="px-4 py-4"><span className={`inline-flex max-w-48 rounded-full px-2.5 py-1 text-[10px] font-bold ${visibilityClasses[review.visibility] ?? visibilityClasses.visible}`}>{visibilityLabels[review.visibility] ?? review.visibility}</span></td><td className="px-4 py-4 text-xs text-stone-500">{review.adminHiddenReasonCode ?? '—'}</td><td className="whitespace-nowrap px-4 py-4 text-xs text-stone-500">{review.publishedAt ? new Date(`${review.publishedAt.replace(' ', 'T')}Z`).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' }) : '—'}</td><td className="px-4 py-4"><AdminActionMenu reasons={reasonOptions} actions={[{ label: review.adminHidden ? 'Restore review' : 'Hide review', href: route(review.adminHidden ? 'admin.reviews.restore' : 'admin.reviews.hide', review.id), danger: !review.adminHidden, description: review.adminHidden ? 'Menghapus hide administratif. Privacy Hold akibat anonimisasi tidak berubah dan dapat tetap menyembunyikan review dari publik.' : 'Review tidak akan muncul di katalog publik atau agregasi rating. Isi asli dan histori tetap tersimpan.' }]} /></td></tr>)}</tbody></table></div><Pagination paginator={reviews} label="ulasan" /></> : <EmptyState title="Tidak ada ulasan pada filter ini" detail="Ubah rentang waktu atau filter untuk melihat ulasan lain." />}
            </section>
            <p role="note" className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs leading-5 text-amber-950 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">Hide administratif mengeluarkan review dari katalog dan rating publik. Restore administratif tidak membatalkan Privacy Hold dari anonimisasi visitor.</p>
        </div>
    </AdminLayout>;
}
