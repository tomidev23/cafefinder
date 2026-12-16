import { useForm } from '@inertiajs/react';
import { EmptyState, localDateTime, money, PageHeading, Pagination, StatusBadge, StatusLabel, SummaryCard, statusText } from '@/Components/Admin/MonitoringUI';

export { EmptyState, localDateTime, money, PageHeading, Pagination, StatusBadge, StatusLabel, SummaryCard, statusText };

export function idr(value) {
    const amount = String(value ?? '0');
    if (!/^\d+$/.test(amount)) return 'Belum tersedia';

    return `Rp ${new Intl.NumberFormat('id-ID').format(BigInt(amount))}`;
}

export function FilterPanel({ action, filters = {}, fields = [], exportType }) {
    const form = useForm({ period: filters.period ?? '30d', from: filters.from ?? '', to: filters.to ?? '', ...filters });
    const submit = (event) => {
        event.preventDefault();
        form.get(route(action), { preserveScroll: true, preserveState: true, replace: true });
    };
    const exportTypes = Array.isArray(exportType) ? exportType : (exportType ? [exportType] : []);
    const fieldClass = 'block min-h-10 w-full rounded-lg border-stone-300 bg-white py-2.5 text-xs text-stone-800 focus:border-amber-800 focus:ring-amber-800 dark:border-stone-700 dark:bg-stone-950 dark:text-stone-100';

    return <form onSubmit={submit} aria-busy={form.processing} className="rounded-2xl border border-stone-200 bg-white p-4 dark:border-stone-800 dark:bg-stone-900">
        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            {fields.map((field) => <label key={field.name} className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">{field.label}
                {field.type === 'select' ? <select value={form.data[field.name] ?? ''} onChange={(event) => form.setData(field.name, event.target.value)} className={`mt-1 ${fieldClass}`}><option value="">{field.placeholder ?? 'Semua'}</option>{field.options.map((option) => <option key={option.value} value={option.value}>{option.label}</option>)}</select>
                    : <input aria-label={field.label} type={field.type ?? 'search'} value={form.data[field.name] ?? ''} onChange={(event) => form.setData(field.name, event.target.value)} maxLength={field.maxLength ?? 100} placeholder={field.placeholder ?? ''} className={`mt-1 ${fieldClass}`} />}
            </label>)}
            {fields.some((field) => field.name === 'period') && form.data.period === 'custom' && <>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Dari<input type="date" value={form.data.from ?? ''} onChange={(event) => form.setData('from', event.target.value)} className={`mt-1 ${fieldClass}`} /></label>
                <label className="text-[11px] font-semibold text-stone-600 dark:text-stone-300">Sampai<input type="date" value={form.data.to ?? ''} onChange={(event) => form.setData('to', event.target.value)} className={`mt-1 ${fieldClass}`} /></label>
            </>}
        </div>
        {form.errors && Object.keys(form.errors).length > 0 && <p role="alert" className="mt-3 text-xs text-rose-700 dark:text-rose-300">{Object.values(form.errors).join(' ')}</p>}
        <div className="mt-4 flex flex-wrap items-center gap-2">
            <button type="submit" disabled={form.processing} className="cf-focus-visible min-h-10 rounded-lg bg-[var(--cf-brand-primary)] px-4 text-xs font-bold text-white transition hover:bg-[var(--cf-brand-primary-hover)] disabled:cursor-wait disabled:opacity-60">{form.processing ? 'Memuat…' : 'Terapkan filter'}</button>
            {exportTypes.map((type) => <a key={type} href={route('admin.monetization.export', { ...form.data, type })} className="cf-focus-visible inline-flex min-h-10 items-center rounded-lg border border-stone-200 px-4 text-xs font-semibold text-stone-700 hover:bg-stone-50 dark:border-stone-700 dark:text-stone-200 dark:hover:bg-stone-800">{type === 'receipts' ? 'Ekspor penerimaan terverifikasi (CSV)' : `Ekspor ${type === 'invoices' ? 'invoice' : type === 'payments' ? 'pembayaran' : type === 'subscriptions' ? 'langganan' : 'data'} (CSV)`}</a>)}
            {form.processing && <p role="status" className="text-xs text-stone-500 dark:text-stone-400">Memuat hasil filter…</p>}
        </div>
    </form>;
}

export function TableFrame({ children, empty, emptyTitle = 'Belum ada data', emptyDetail = 'Data akan muncul setelah catatan subscription tersedia.' }) {
    return <div className="overflow-hidden rounded-2xl border border-stone-200 bg-white dark:border-stone-800 dark:bg-stone-900">
        {empty ? <EmptyState title={emptyTitle} detail={emptyDetail} /> : <div role="region" aria-label="Tabel pemantauan, gulir horizontal jika diperlukan" tabIndex={0} className="overflow-x-auto focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-[-2px] focus-visible:outline-amber-800">{children}</div>}
    </div>;
}

export function Cell({ children, secondary }) {
    return <td className="px-4 py-3 align-top text-xs text-stone-700 dark:text-stone-200">{children}{secondary && <span className="mt-1 block text-[10px] text-stone-500 dark:text-stone-400">{secondary}</span>}</td>;
}

export function TableHead({ children }) {
    return <th scope="col" className="whitespace-nowrap bg-stone-50 px-4 py-3 text-left text-[10px] font-bold uppercase tracking-wide text-stone-500 dark:bg-stone-950 dark:text-stone-400">{children}</th>;
}

