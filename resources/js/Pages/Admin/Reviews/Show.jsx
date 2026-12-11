import { Link } from '@inertiajs/react';
import { ArrowLeft, ShieldAlert, Star } from 'lucide-react';
import AdminActionMenu from '@/Components/Admin/AdminActionMenu';
import AdminLayout from '@/Layouts/AdminLayout';

const reasonOptions = [
    ['spam', 'Spam'],
    ['harassment', 'Pelecehan'],
    ['inappropriate_content', 'Konten tidak pantas'],
    ['personal_information', 'Informasi pribadi'],
    ['fraudulent_review', 'Ulasan tidak autentik'],
    ['policy_violation', 'Pelanggaran kebijakan'],
    ['restored_after_review', 'Dipulihkan setelah peninjauan'],
];

const visibilityLabels = {
    visible: 'Visible',
    admin_hidden: 'Hidden by Admin',
    privacy_hold: 'Privacy Hold',
    admin_hidden_privacy_hold: 'Hidden by Admin + Privacy Hold',
};

const visibilityClasses = {
    visible: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
    admin_hidden: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300',
    privacy_hold: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300',
    admin_hidden_privacy_hold: 'bg-violet-50 text-violet-800 dark:bg-violet-950/50 dark:text-violet-300',
};

const date = (value) => value
    ? new Date(`${value.replace(' ', 'T')}Z`).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' })
    : '—';

function VisibilityBadge({ value }) {
    return (
        <span className={`inline-flex max-w-64 rounded-full px-3 py-1 text-[10px] font-bold ${visibilityClasses[value] ?? visibilityClasses.visible}`}>
            {visibilityLabels[value] ?? value}
        </span>
    );
}

function ModerationAction({ hidden, href, target }) {
    const action = {
        label: hidden ? `Restore ${target}` : `Hide ${target}`,
        href,
        danger: !hidden,
        description: hidden
            ? 'Menghapus hide administratif. Privacy Hold karena anonimisasi tetap aktif dan konten mungkin masih tidak terlihat publik.'
            : 'Konten akan disembunyikan dari publik. Isi asli dan histori tetap tersimpan.',
    };

    return <AdminActionMenu reasons={reasonOptions} actions={[action]} />;
}

export default function ReviewsShow({ review, replies, auditTrail }) {
    const reviewHref = route(review.adminHidden ? 'admin.reviews.restore' : 'admin.reviews.hide', review.id);

    return (
        <AdminLayout title={`Review #${review.id}`}>
            <div className="mx-auto max-w-5xl space-y-5">
                <Link href={route('admin.reviews.index')} className="inline-flex items-center gap-2 rounded-lg text-xs font-semibold text-stone-600 hover:text-stone-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:text-stone-300">
                    <ArrowLeft aria-hidden="true" className="h-4 w-4" />Kembali ke Reviews
                </Link>

                <section className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900 sm:p-7">
                    <div className="flex flex-wrap items-start justify-between gap-4">
                        <div>
                            <p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">Review #{review.id}</p>
                            <h2 className="mt-1 text-xl font-extrabold">{review.cafe.name}</h2>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            <VisibilityBadge value={review.visibility} />
                            <ModerationAction hidden={review.adminHidden} href={reviewHref} target="review" />
                        </div>
                    </div>

                    <div className="mt-5 flex flex-wrap gap-4 text-xs text-stone-500">
                        <span className="inline-flex items-center gap-1 font-bold text-amber-700 dark:text-amber-400"><Star aria-hidden="true" className="h-4 w-4 fill-current" />{review.rating}/5</span>
                        <span>{review.category ?? 'Tanpa kategori'}</span>
                        <span>{review.verified ? 'Terverifikasi' : 'Belum terverifikasi'}</span>
                        <span>{date(review.publishedAt)}</span>
                    </div>

                    {review.content === null ? (
                        <p className="mt-6 flex items-start gap-2 rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm leading-6 text-amber-950 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200">
                            <ShieldAlert aria-hidden="true" className="mt-0.5 h-4 w-4 shrink-0" />
                            Konten ditahan untuk perlindungan privasi visitor dan tidak ditampilkan kepada administrator.
                        </p>
                    ) : (
                        <p className="mt-6 whitespace-pre-wrap text-sm leading-7 text-stone-700 dark:text-stone-200">{review.content}</p>
                    )}
                    {review.adminHiddenReasonCode && <p className="mt-4 text-xs text-stone-500">Alasan hide administratif: <span className="font-semibold">{review.adminHiddenReasonCode}</span></p>}
                    <p className="mt-5 text-xs text-stone-500">Helpful: {review.helpfulCount} · Identitas visitor tidak ditampilkan.</p>
                </section>

                <section className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900 sm:p-7">
                    <h3 className="text-sm font-bold">Balasan gerai</h3>
                    {replies.length === 0 ? (
                        <p className="mt-3 text-sm text-stone-500">Belum ada balasan.</p>
                    ) : (
                        <div className="mt-3 divide-y divide-stone-100 dark:divide-stone-800">
                            {replies.map((reply, index) => {
                                const replyHref = route(reply.adminHidden ? 'admin.review-replies.restore' : 'admin.review-replies.hide', reply.id);

                                return (
                                    <article key={`${reply.repliedAt}-${index}`} className="py-4 first:pt-1 last:pb-0">
                                        <div className="flex flex-wrap items-start justify-between gap-3">
                                            <div className="flex flex-wrap items-center gap-2">
                                                <VisibilityBadge value={reply.visibility} />
                                                <span className="text-xs text-stone-500">{date(reply.repliedAt)}</span>
                                            </div>
                                            <ModerationAction hidden={reply.adminHidden} href={replyHref} target="balasan" />
                                        </div>
                                        {reply.content === null ? (
                                            <p className="mt-3 rounded-xl bg-amber-50 p-4 text-sm text-amber-950 dark:bg-amber-950/30 dark:text-amber-200">Teks ditahan untuk perlindungan privasi dan tidak ditampilkan.</p>
                                        ) : (
                                            <p className="mt-3 whitespace-pre-wrap text-sm leading-7 text-stone-700 dark:text-stone-200">{reply.content}</p>
                                        )}
                                        {reply.adminHiddenReasonCode && <p className="mt-2 text-xs text-stone-500">Alasan hide administratif: {reply.adminHiddenReasonCode}</p>}
                                    </article>
                                );
                            })}
                        </div>
                    )}
                </section>

                <section className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900 sm:p-7">
                    <h3 className="text-sm font-bold">Riwayat moderasi</h3>
                    {auditTrail.length === 0 ? (
                        <p className="mt-3 text-sm text-stone-500">Belum ada tindakan moderasi administratif.</p>
                    ) : (
                        <ol className="mt-4 divide-y divide-stone-100 dark:divide-stone-800">
                            {auditTrail.map((entry, index) => (
                                <li key={`${entry.at}-${index}`} className="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0">
                                    <div>
                                        <p className="text-xs font-bold">{entry.action} <span className="font-normal text-stone-500">· {entry.target}</span></p>
                                        <p className="mt-1 text-[11px] text-stone-500">Oleh {entry.actor} · alasan {entry.reasonCode ?? '—'} · {entry.before ? 'tersembunyi' : 'tampil'} → {entry.after ? 'tersembunyi' : 'tampil'}</p>
                                    </div>
                                    <time className="text-[11px] text-stone-500">{date(entry.at)}</time>
                                </li>
                            ))}
                        </ol>
                    )}
                </section>

                <p role="note" className="rounded-xl border border-stone-200 bg-stone-50 px-4 py-3 text-xs leading-5 text-stone-600 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-400">Moderasi hanya mengubah visibilitas administratif. Tidak ada penghapusan atau penyuntingan teks review dan tidak ada perubahan rating pada record historis.</p>
            </div>
        </AdminLayout>
    );
}
