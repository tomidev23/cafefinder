import AdminLayout from '@/Layouts/AdminLayout';
import { Cell, FilterPanel, idr, localDateTime, PageHeading, Pagination, StatusBadge, statusText, TableFrame, TableHead } from '@/Components/Admin/MonetizationUI';

export default function Index({ invoices, filters, period, statuses }) {
    const fields = [
        { name: 'search', label: 'Cari invoice atau gerai', placeholder: 'Nomor invoice / nama gerai' },
        { name: 'period', label: 'Periode terbit', type: 'select', options: [{ value: 'today', label: 'Hari ini' }, { value: '7d', label: '7 hari terakhir' }, { value: '30d', label: '30 hari terakhir' }, { value: 'month', label: 'Bulan ini' }, { value: 'custom', label: 'Rentang khusus' }] },
        { name: 'status', label: 'Status', type: 'select', options: statuses.map((value) => ({ value, label: statusText(value) })) },
        { name: 'plan', label: 'Snapshot paket', type: 'select', options: [{ value: 'starter', label: 'Starter' }, { value: 'growth', label: 'Growth' }, { value: 'pro', label: 'Pro' }] },
    ];
    return <AdminLayout title="Subscription Invoices"><div className="space-y-5">
        <PageHeading eyebrow="Billing platform · read-only" title="Subscription invoices" description={`Snapshot harga dan pajak invoice; periode terbit ${period?.from ?? '—'}–${period?.to ?? '—'} (${period?.timezone ?? 'Asia/Jakarta'}). Ini bukan invoice order gerai.`} count={invoices.total} />
        <FilterPanel action="admin.monetization.invoices.index" filters={filters} fields={fields} exportType="invoices" />
        <TableFrame empty={invoices.data.length === 0} emptyTitle="Belum ada invoice" emptyDetail="Invoice subscription yang benar-benar diterbitkan akan muncul di sini.">
            <table className="w-full min-w-[950px] text-left"><thead><tr><TableHead>Invoice</TableHead><TableHead>Gerai / paket</TableHead><TableHead>Periode tagihan</TableHead><TableHead>Nilai snapshot</TableHead><TableHead>Status / aplikasi</TableHead><TableHead>Terbit</TableHead><TableHead /></tr></thead><tbody>{invoices.data.map((invoice) => <tr key={invoice.id} className="border-t border-stone-100 dark:border-stone-800">
                <Cell>{invoice.number}<span className="mt-1 block text-[10px] text-stone-500">{invoice.cafe}</span></Cell>
                <Cell>{invoice.plan.name}<span className="mt-1 block text-[10px] text-stone-500">{invoice.interval === 'annual' ? 'Tahunan' : 'Bulanan'} · v{invoice.plan.version}</span></Cell>
                <Cell>{localDateTime(invoice.periodStartsAt)}<span className="mt-1 block text-[10px] text-stone-500">s.d. {localDateTime(invoice.periodEndsAt)}</span></Cell>
                <Cell>{idr(invoice.total)}<span className="mt-1 block text-[10px] text-stone-500">Subtotal {idr(invoice.subtotal)} · pajak snapshot {idr(invoice.taxAmount)}</span></Cell>
                <Cell><StatusBadge value={invoice.status} /><span className="mt-1 block text-[10px] text-stone-500">Aplikasi: {statusText(invoice.applicationStatus)}</span></Cell>
                <Cell>{localDateTime(invoice.issuedAt)}</Cell>
                <Cell><a href={route('admin.monetization.invoices.show', invoice.id)} className="font-bold text-amber-900 hover:underline dark:text-amber-400">Detail</a></Cell>
            </tr>)}</tbody></table>
        </TableFrame>
        <Pagination paginator={invoices} label="invoice" />
    </div></AdminLayout>;
}

