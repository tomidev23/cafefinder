import { Link } from '@inertiajs/react';

const statusLabels = { completed: 'Selesai', served: 'Disajikan', pending: 'Menunggu', pending_payment: 'Menunggu pembayaran', trialing: 'Trial aktif', active: 'Aktif', past_due: 'Masa tenggang', expired: 'Kedaluwarsa', held: 'Ditahan', cancelled: 'Dibatalkan', canceled: 'Dibatalkan', confirmed: 'Dikonfirmasi', rejected: 'Ditolak', paid: 'Berhasil', successful: 'Berhasil', failed: 'Gagal', refunded: 'Dikembalikan', partially_refunded: 'Pengembalian sebagian', unpaid: 'Belum dibayar', open: 'Berlangsung', closed: 'Ditutup', issued: 'Diterbitkan', voided: 'Dibatalkan', reconciliation_required: 'Perlu rekonsiliasi', applied: 'Diterapkan', scheduled_application: 'Menunggu periode efektif', pending_application: 'Menunggu penerapan', not_applied: 'Belum diterapkan', creating: 'Menyiapkan pembayaran', scheduled: 'Terjadwal', inactive: 'Nonaktif', draft: 'Draft', paused: 'Dijeda', ended: 'Berakhir' };
const paymentMethodLabels = { cash: 'Tunai', cash_on_site: 'Tunai di gerai', qris: 'QRIS', card: 'Kartu', virtual_account: 'Virtual Account' };

export function PageHeading({ eyebrow, title, description, count }) {
    return <div className="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
        <div className="min-w-0"><p className="text-[10px] font-bold uppercase tracking-[0.16em] text-[var(--cf-brand-secondary)]">{eyebrow}</p><h2 className="mt-1 break-words text-2xl font-extrabold tracking-tight">{title}</h2><p className="mt-1 max-w-3xl text-sm leading-6 text-[var(--cf-text-secondary)]">{description}</p></div>
        {count !== undefined && <span className="w-fit rounded-xl border border-stone-200 bg-white px-3 py-2 text-xs font-semibold text-stone-600 dark:border-stone-800 dark:bg-stone-900 dark:text-stone-300">{new Intl.NumberFormat('id-ID').format(count)} catatan</span>}
    </div>;
}

export function PeriodFields({ data, setData }) {
    return <>
        <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Periode<select value={data.period} onChange={(event) => setData('period', event.target.value)} className="mt-1 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950"><option value="today">Hari ini</option><option value="7d">7 hari terakhir</option><option value="30d">30 hari terakhir</option><option value="month">Bulan ini</option><option value="custom">Rentang khusus</option></select></label>
        {data.period === 'custom' && <><label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Dari<input type="date" value={data.from} onChange={(event) => setData('from', event.target.value)} className="mt-1 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label><label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Sampai<input type="date" value={data.to} onChange={(event) => setData('to', event.target.value)} className="mt-1 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950" /></label></>}
    </>;
}

export function CafeField({ cafes, data, setData }) {
    return <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Gerai<select value={data.cafe_id} onChange={(event) => setData('cafe_id', event.target.value)} className="mt-1 block w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs dark:border-stone-700 dark:bg-stone-950"><option value="">Semua gerai</option>{cafes.map((cafe) => <option key={cafe.id} value={cafe.id}>{cafe.name}</option>)}</select></label>;
}

export function FilterError({ errors = {} }) {
    const messages = Object.values(errors);
    return messages.length ? <p role="alert" className="rounded-lg bg-rose-50 px-3 py-2 text-xs text-rose-800 dark:bg-rose-950/40 dark:text-rose-300">{messages.join(' ')}</p> : null;
}

export function SummaryCard({ label, value, detail }) {
    return <article className="cf-card-surface min-w-0 p-4"><p className="text-xs font-semibold text-[var(--cf-text-secondary)]">{label}</p><p className="mt-2 break-words text-xl font-extrabold tracking-tight tabular-nums [overflow-wrap:anywhere]">{value}</p>{detail && <p className="mt-1 break-words text-[11px] leading-5 text-[var(--cf-text-secondary)]">{detail}</p>}</article>;
}

export function StatusBadge({ value }) {
    const tones = {
        paid: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
        active: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
        successful: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
        applied: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
        completed: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
        confirmed: 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300',
        open: 'bg-blue-50 text-blue-800 dark:bg-blue-950/50 dark:text-blue-300',
        pending: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300',
        pending_payment: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300',
        past_due: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300',
        reconciliation_required: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300',
        trialing: 'bg-blue-50 text-blue-800 dark:bg-blue-950/50 dark:text-blue-300',
        issued: 'bg-blue-50 text-blue-800 dark:bg-blue-950/50 dark:text-blue-300',
        scheduled: 'bg-blue-50 text-blue-800 dark:bg-blue-950/50 dark:text-blue-300',
        unpaid: 'bg-amber-50 text-amber-900 dark:bg-amber-950/50 dark:text-amber-300',
        failed: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300',
        cancelled: 'bg-stone-100 text-stone-700 dark:bg-stone-800 dark:text-stone-300',
        rejected: 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-300',
        closed: 'bg-stone-100 text-stone-700 dark:bg-stone-800 dark:text-stone-300',
    };
    const label = statusLabels[value] ?? value ?? 'Belum ada pembayaran';
    return <span className={`inline-flex rounded-full px-2.5 py-1 text-[10px] font-bold ${tones[value] ?? 'bg-stone-100 text-stone-700 dark:bg-stone-800 dark:text-stone-300'}`}>{label}</span>;
}

export function Pagination({ paginator, label }) {
    if (!paginator.last_page || paginator.last_page <= 1) return null;
    const links = paginator.links ?? [];
    const previous = links[0];
    const next = links.at(-1);
    return <nav aria-label={`Navigasi halaman ${label}`} className="flex flex-wrap items-center justify-between gap-3 border-t border-stone-200 px-4 py-3 dark:border-stone-800">
        <p className="text-xs text-stone-500">Menampilkan {new Intl.NumberFormat('id-ID').format(paginator.from ?? 0)}–{new Intl.NumberFormat('id-ID').format(paginator.to ?? 0)} dari {new Intl.NumberFormat('id-ID').format(paginator.total)} {label}</p>
        <div className="flex items-center gap-2">
            {previous?.url ? <Link href={previous.url} preserveScroll className="cf-focus-visible inline-flex min-h-10 items-center rounded-lg border border-stone-200 px-3 text-xs font-semibold text-stone-600 hover:bg-stone-50 dark:border-stone-700 dark:text-stone-300 dark:hover:bg-stone-800">Sebelumnya</Link> : <span aria-disabled="true" className="inline-flex min-h-10 items-center rounded-lg border border-stone-100 px-3 text-xs text-stone-300 dark:border-stone-800">Sebelumnya</span>}
            <span aria-current="page" className="inline-flex min-h-10 items-center rounded-lg bg-[var(--cf-brand-primary)] px-3 text-xs font-bold text-white">{paginator.current_page} / {paginator.last_page}</span>
            {next?.url ? <Link href={next.url} preserveScroll className="cf-focus-visible inline-flex min-h-10 items-center rounded-lg border border-stone-200 px-3 text-xs font-semibold text-stone-600 hover:bg-stone-50 dark:border-stone-700 dark:text-stone-300 dark:hover:bg-stone-800">Berikutnya</Link> : <span aria-disabled="true" className="inline-flex min-h-10 items-center rounded-lg border border-stone-100 px-3 text-xs text-stone-300 dark:border-stone-800">Berikutnya</span>}
        </div>
    </nav>;
}

export function EmptyState({ title, detail }) {
    return <div className="px-6 py-16 text-center"><h3 className="text-sm font-bold">{title}</h3><p className="mt-1 text-xs text-stone-500">{detail}</p></div>;
}

export function money(value) {
    const normalized = String(value ?? '0.00');
    const match = normalized.match(/^(-?)(\d+)(?:\.(\d{1,2}))?$/);

    if (!match) return 'Rp 0,00';

    const [, sign, whole, fraction = ''] = match;
    const grouped = new Intl.NumberFormat('id-ID').format(BigInt(whole));
    return `Rp ${sign}${grouped},${fraction.padEnd(2, '0')}`;
}

export function localDateTime(value) {
    if (!value) return '—';
    return new Date(`${String(value).replace(' ', 'T')}Z`).toLocaleString('id-ID', { timeZone: 'Asia/Jakarta' });
}

export function StatusLabel({ value }) {
    return statusLabels[value] ?? value ?? '—';
}

export function statusText(value) {
    return statusLabels[value] ?? String(value ?? '—').replaceAll('_', ' ');
}

export function paymentMethodLabel(value) {
    return paymentMethodLabels[value] ?? value ?? '—';
}
