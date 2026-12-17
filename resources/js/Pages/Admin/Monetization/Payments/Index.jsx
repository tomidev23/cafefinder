import AdminLayout from '@/Layouts/AdminLayout';
import { Cell, FilterPanel, idr, localDateTime, PageHeading, Pagination, StatusBadge, statusText, TableFrame, TableHead } from '@/Components/Admin/MonetizationUI';

export default function Index({ payments, filters, period, statuses, applicationStatuses, methods }) {
    const fields = [
        { name: 'search', label: 'Cari reference, invoice, gerai', placeholder: 'Reference internal / invoice / gerai' },
        { name: 'period', label: 'Periode pembayaran', type: 'select', options: [{ value: 'today', label: 'Hari ini' }, { value: '7d', label: '7 hari terakhir' }, { value: '30d', label: '30 hari terakhir' }, { value: 'month', label: 'Bulan ini' }, { value: 'custom', label: 'Rentang khusus' }] },
        { name: 'status', label: 'Status provider', type: 'select', options: statuses.map((value) => ({ value, label: statusText(value) })) },
        { name: 'application_status', label: 'Aplikasi subscription', type: 'select', options: applicationStatuses.map((value) => ({ value, label: statusText(value) })) },
        { name: 'method', label: 'Metode', type: 'select', options: methods.map((value) => ({ value, label: value === 'virtual_account' ? 'Virtual Account' : value.toUpperCase() })) },
    ];
    return <AdminLayout title="Pembayaran langganan"><div className="space-y-5">
        <PageHeading eyebrow="Ledger pembayaran platform · hanya-baca" title="Pembayaran langganan" description={`Catatan pembayaran langganan saja, terpisah dari POS dan pesanan pengunjung. Rentang ${period?.from ?? '—'}–${period?.to ?? '—'} Asia/Jakarta.`} count={payments.total} />
        <FilterPanel action="admin.monetization.payments.index" filters={filters} fields={fields} exportType={['payments', 'receipts']} />
        <TableFrame empty={payments.data.length === 0} emptyTitle="Belum ada payment" emptyDetail="Payment attempt subscription yang tercatat pada ledger akan tampil di sini.">
            <table className="w-full min-w-[1000px] text-left"><thead><tr><TableHead>Payment / invoice</TableHead><TableHead>Gerai / paket</TableHead><TableHead>Nominal ledger</TableHead><TableHead>Status payment</TableHead><TableHead>Status penerapan</TableHead><TableHead>Waktu</TableHead><TableHead /></tr></thead><tbody>{payments.data.map((payment) => <tr key={payment.id} className="border-t border-stone-100 dark:border-stone-800">
                <Cell>{payment.reference}<span className="mt-1 block text-[10px] text-stone-500">{payment.invoiceNumber}</span></Cell>
                <Cell>{payment.cafe}<span className="mt-1 block text-[10px] text-stone-500">{payment.plan} · {payment.interval === 'annual' ? 'tahunan' : 'bulanan'}</span></Cell>
                <Cell>{idr(payment.amount)} {payment.currency}{payment.verifiedAmount !== null && <span className="mt-1 block text-[10px] text-stone-500">Provider verified: {idr(payment.verifiedAmount)} {payment.verifiedCurrency}</span>}</Cell>
                <Cell><StatusBadge value={payment.status} />{payment.verified && <span className="mt-1 block text-[10px] font-semibold text-emerald-700">Receipt terverifikasi</span>}</Cell>
                <Cell><StatusBadge value={payment.applicationStatus} /></Cell>
                <Cell>{localDateTime(payment.verifiedAt ?? payment.createdAt)}</Cell>
                <Cell><a href={route('admin.monetization.payments.show', payment.id)} className="font-bold text-amber-900 hover:underline dark:text-amber-400">Detail</a></Cell>
            </tr>)}</tbody></table>
        </TableFrame>
        <Pagination paginator={payments} label="payment" />
    </div></AdminLayout>;
}

