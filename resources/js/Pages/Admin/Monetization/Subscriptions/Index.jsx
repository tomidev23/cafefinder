import { Link } from '@inertiajs/react';
import AdminLayout from '@/Layouts/AdminLayout';
import { Cell, FilterPanel, localDateTime, PageHeading, Pagination, StatusBadge, TableFrame, TableHead, idr } from '@/Components/Admin/MonetizationUI';

const statusOptions = [{ value: 'pending_payment', label: 'Menunggu pembayaran' }, { value: 'trialing', label: 'Trial aktif' }, { value: 'active', label: 'Aktif berbayar' }, { value: 'past_due', label: 'Grace period' }, { value: 'expired', label: 'Kedaluwarsa' }, { value: 'canceled', label: 'Dibatalkan' }];

export default function Index({ subscriptions, filters, plans, statuses }) {
    const fields = [
        { name: 'search', label: 'Cari gerai atau owner', placeholder: 'Nama gerai atau owner', type: 'search' },
        { name: 'plan', label: 'Paket', type: 'select', options: plans.map((plan) => ({ value: plan.slug, label: plan.name })) },
        { name: 'status', label: 'Status efektif', type: 'select', options: statusOptions.filter((item) => statuses.some((status) => status.value === item.value)) },
        { name: 'interval', label: 'Interval', type: 'select', options: [{ value: 'monthly', label: 'Bulanan' }, { value: 'annual', label: 'Tahunan' }] },
        { name: 'scheduled', label: 'Perubahan terjadwal', type: 'select', options: [{ value: 'yes', label: 'Ada jadwal' }, { value: 'no', label: 'Tanpa jadwal' }] },
        { name: 'sort', label: 'Urutkan', type: 'select', options: [{ value: 'newest', label: 'Terbaru' }, { value: 'oldest', label: 'Terlama' }, { value: 'cafe', label: 'Nama gerai' }, { value: 'status', label: 'Status' }, { value: 'period_end', label: 'Akhir periode' }] },
    ];

    return <AdminLayout title="Subscriptions"><div className="space-y-5">
        <PageHeading eyebrow="Pemantauan monetisasi" title="Subscriptions" description="Status efektif dihitung dari status dan batas waktu lifecycle. Halaman ini read-only." count={subscriptions.total} />
        <FilterPanel action="admin.monetization.subscriptions.index" filters={filters} fields={fields} exportType="subscriptions" />
        <TableFrame empty={subscriptions.data.length === 0} emptyTitle="Belum ada subscription" emptyDetail="Subscription yang dibuat backend akan muncul di sini; cafe tanpa subscription tidak dianggap Starter berbayar.">
            <table className="w-full min-w-[880px] text-left"><thead><tr><TableHead>Gerai / Owner</TableHead><TableHead>Paket efektif</TableHead><TableHead>Status</TableHead><TableHead>Periode</TableHead><TableHead>Perubahan terjadwal</TableHead><TableHead /></tr></thead><tbody>{subscriptions.data.map((item) => <tr key={item.id} className="border-t border-stone-100 dark:border-stone-800">
                <Cell>{item.cafe.name}<span className="mt-1 block text-[10px] text-stone-500">{item.owner?.name ?? 'Owner tidak tersedia'}</span></Cell>
                <Cell>{item.plan?.name ?? 'Paket tidak tersedia'}<span className="mt-1 block text-[10px] text-stone-500">{item.priceSnapshot ? `${idr(item.priceSnapshot.amount)} / ${item.priceSnapshot.interval === 'annual' ? 'tahun' : 'bulan'} · v${item.priceSnapshot.version}` : 'Snapshot harga tidak tersedia'}</span></Cell>
                <Cell><StatusBadge value={item.status} /></Cell>
                <Cell>{localDateTime(item.currentPeriodStartsAt)}<span className="mt-1 block text-[10px] text-stone-500">s.d. {localDateTime(item.currentPeriodEndsAt)}</span></Cell>
                <Cell>{item.cancelAtPeriodEnd ? `Batal ${localDateTime(item.currentPeriodEndsAt)}` : item.scheduledChange ? `${item.scheduledChange.plan} · ${localDateTime(item.scheduledChange.effectiveAt)}` : '—'}</Cell>
                <Cell><Link href={route('admin.monetization.subscriptions.show', item.id)} className="font-bold text-amber-900 underline-offset-2 hover:underline dark:text-amber-400">Detail</Link></Cell>
            </tr>)}</tbody></table>
        </TableFrame>
        <Pagination paginator={subscriptions} label="subscription" />
    </div></AdminLayout>;
}

