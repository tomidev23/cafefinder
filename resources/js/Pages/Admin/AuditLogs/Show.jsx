import { Link } from '@inertiajs/react';
import { ArrowLeft, ShieldCheck } from 'lucide-react';
import AdminLayout from '@/Layouts/AdminLayout';

const reasonLabels = {
    policy_violation: 'Pelanggaran kebijakan', security_review: 'Tinjauan keamanan', account_request: 'Permintaan akun',
    operational_review: 'Tinjauan operasional', verification_complete: 'Verifikasi selesai', risk_review: 'Tinjauan risiko', other: 'Lainnya',
};

function State({ title, data }) {
    return <article className="rounded-xl border border-stone-200 p-4 dark:border-stone-800"><h3 className="text-xs font-bold uppercase tracking-wide text-stone-500">{title}</h3><dl className="mt-3 space-y-2 text-sm">{Object.entries(data ?? {}).map(([key, value]) => <div key={key} className="flex flex-wrap justify-between gap-3"><dt className="text-stone-500">{key.replaceAll('_', ' ')}</dt><dd className="font-semibold">{String(value ?? '—')}</dd></div>)}</dl></article>;
}

export default function AuditLogsShow({ log }) {
    const before = log.metadata.before ?? {};
    const after = log.metadata.after ?? {};
    const reason = reasonLabels[log.metadata.reason_code] ?? '—';
    return <AdminLayout title="Detail Audit">
        <div className="mx-auto max-w-4xl space-y-5">
            <Link href={route('admin.audit.index')} className="inline-flex items-center gap-2 text-xs font-semibold text-stone-500 hover:text-amber-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800"><ArrowLeft aria-hidden="true" className="h-3.5 w-3.5" />Kembali ke Audit Logs</Link>
            <section className="rounded-2xl border border-stone-200 bg-white p-5 dark:border-stone-800 dark:bg-stone-900 sm:p-7"><div className="flex min-w-0 items-start gap-4"><span className="shrink-0 rounded-xl bg-amber-50 p-3 text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300"><ShieldCheck aria-hidden="true" className="h-5 w-5" /></span><div className="min-w-0"><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-amber-900 dark:text-amber-400">Aktivitas #{log.id}</p><h2 className="mt-1 break-words text-xl font-extrabold [overflow-wrap:anywhere]">{log.action}</h2><p className="mt-2 break-words text-sm text-stone-500 [overflow-wrap:anywhere]">Target {log.targetType} #{log.targetId}</p></div></div><dl className="mt-6 grid gap-4 border-t border-stone-100 pt-5 text-xs sm:grid-cols-3 dark:border-stone-800"><div><dt className="text-stone-500">Administrator</dt><dd className="mt-1 break-words font-semibold [overflow-wrap:anywhere]">{log.actor.name} · #{log.actor.id}</dd></div><div><dt className="text-stone-500">Waktu</dt><dd className="mt-1 break-words font-semibold [overflow-wrap:anywhere]">{new Date(log.createdAt).toLocaleString('id-ID', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Asia/Jakarta' })}</dd></div><div><dt className="text-stone-500">Alasan</dt><dd className="mt-1 break-words font-semibold [overflow-wrap:anywhere]">{reason}</dd></div></dl></section>
            <section className="grid gap-4 sm:grid-cols-2"><State title="Status sebelum" data={before} /><State title="Status sesudah" data={after} /></section>
            <p role="note" className="rounded-xl bg-stone-100 px-4 py-3 text-xs leading-5 text-stone-600 dark:bg-stone-900 dark:text-stone-400">Log ini bersifat append-only melalui aplikasi. Administrator aplikasi tidak memiliki endpoint untuk mengubah atau menghapus catatan. Akses langsung ke database berada di luar perlindungan aplikasi.</p>
        </div>
    </AdminLayout>;
}
