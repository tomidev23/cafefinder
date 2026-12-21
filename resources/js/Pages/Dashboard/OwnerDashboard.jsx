import { useEffect, useRef, useState } from 'react';
import { Head } from '@inertiajs/react';
import LazyComponent from '@/Components/LazyComponent';
import { CheckCircle2 } from 'lucide-react';
import OwnerSidebar from '@/Components/Owner/OwnerSidebar';
import { useFrontendData, buildMetrics, formatRupiah } from '@/utils/frontendData';
import BiHeader from './Owner/BiHeader';
import CapacityHeatmapCard from './Owner/CapacityHeatmapCard';
import HourlyRushCard from './Owner/HourlyRushCard';
import RetentionCard from './Owner/RetentionCard';
import StatCards from './Owner/StatCards';
import TopItemsCard from './Owner/TopItemsCard';
import SubscriptionInsightsCard from './Owner/SubscriptionInsightsCard';

const loadCafeProfileView = () => import('./Owner/CafeProfileView');
const loadCashierStaffView = () => import('./Owner/CashierStaffView');
const loadDevicesView = () => import('./Owner/DevicesView');
const loadScheduleView = () => import('./Owner/ScheduleView');
const loadReviewsView = () => import('./Owner/ReviewsView');
const loadReservationManagementView = () => import('./Owner/ReservationManagementView');
const loadCafePromotionsView = () => import('./Owner/CafePromotionsView');
const loadOwnerModal = () => import('@/Components/Owner/OwnerModal');
const loadPaymentSettingsView = () => import('./Owner/PaymentSettingsView');

const ownerViewTitles = {
    profile: 'Profil & Setup Kafe',
    bi: 'Ringkasan Gerai',
    reviews: 'Ulasan & Reputasi Pelanggan',
    menu: 'Menu Kafe',
    devices: 'Perangkat Kasir',
    tables: 'Meja Kafe',
    schedule: 'Jadwal & Shift',
    cashierStaff: 'Kelola Staf Kasir & POS',
    reservations: 'Reservasi Gerai',
    promotions: 'Promosi Visibilitas',
    payments: 'Pengaturan Pembayaran',
};

const ownerViewIds = Object.keys(ownerViewTitles);

const orderStatusLabels = {
    pending: 'Menunggu diproses',
    held: 'Ditahan',
    completed: 'Selesai',
    served: 'Disajikan',
    canceled: 'Dibatalkan',
    cancelled: 'Dibatalkan',
};

function getOwnerViewFromUrl() {
    if (typeof window === 'undefined') {
        return 'bi';
    }

    const requestedView = new URLSearchParams(window.location.search).get('view');

    return ownerViewIds.includes(requestedView) ? requestedView : 'bi';
}

function formatOrderDate(value) {
    if (!value) {
        return 'Waktu tidak tersedia';
    }

    const date = new Date(value);

    return Number.isNaN(date.getTime())
        ? 'Waktu tidak tersedia'
        : date.toLocaleString('id-ID');
}

export default function OwnerDashboard({
    cashiers = [],
    storeCode = null,
    flashStatus = null,
    cafeProfile = null,
    tablesList = [],
    operatingHours = [],
    menuItems: databaseMenuItems = [],
    merchantPaymentSettings = null,
}) {
    const {
        branches = {},
        hourLabels = [],
        liveOrders = [],
        menuItems = [],
        topMenuItems = [],
    } = useFrontendData('ownerDashboard');
    const resolvedMenuItems = databaseMenuItems.length > 0
        ? databaseMenuItems
        : menuItems;
    const branchKeys = Object.keys(branches);
    const [activeView, setActiveView] = useState(() => {
        if (typeof window !== 'undefined') {
            const requestedView = new URLSearchParams(window.location.search).get('view');

            if (ownerViewIds.includes(requestedView)) {
                return requestedView;
            }
        }

        return resolvedMenuItems.length === 0 && tablesList.length === 0
            ? 'profile'
            : 'bi';
    });
    const [branchId, setBranchId] = useState(branchKeys[0] ?? 'default');
    const [activeModal, setActiveModal] = useState(null);
    const [ownerModalLoaded, setOwnerModalLoaded] = useState(false);
    const [catalogExpanded, setCatalogExpanded] = useState(false);
    const [toast, setToast] = useState(null);
    const toastTimer = useRef(null);
    const branch = branches[branchId] ?? Object.values(branches)[0] ?? {
        id: 'default',
        label: 'Profil gerai belum tersedia',
        storeName: 'Belum ada kafe',
        area: '',
        seatsOccupied: 0,
        seatsTotal: 0,
        tablesOccupied: 0,
        tablesTotal: 0,
        revenue: 0,
        orders: 0,
        averageTicket: 0,
        averageRating: null,
        reviewCount: 0,
        positiveReviews: 0,
        repeatRate: 0,
        repeatCustomers: 0,
        customerCount: 0,
        chart: { orders: [], revenue: [] },
        settlements: [],
    };
    const metrics = buildMetrics(branch, 'all', null);

    const openOrdersModal = () => {
        setOwnerModalLoaded(true);
        setActiveModal('orders');
    };

    useEffect(() => {
        const syncViewFromHistory = () => setActiveView(getOwnerViewFromUrl());

        window.addEventListener('popstate', syncViewFromHistory);

        return () => window.removeEventListener('popstate', syncViewFromHistory);
    }, []);

    useEffect(
        () => () => {
            if (toastTimer.current) {
                window.clearTimeout(toastTimer.current);
            }
        },
        [],
    );

    const navigateView = (view) => {
        if (!ownerViewIds.includes(view)) {
            return;
        }

        setActiveModal(null);

        if (view !== activeView) {
            setActiveView(view);
            const url = new URL(window.location.href);

            if (view === 'bi') {
                url.searchParams.delete('view');
            } else {
                url.searchParams.set('view', view);
            }

            url.hash = '';
            window.history.pushState({}, '', url);
        }

        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const showToast = (message) => {
        setToast(message);

        if (toastTimer.current) {
            window.clearTimeout(toastTimer.current);
        }

        toastTimer.current = window.setTimeout(() => setToast(null), 3600);
    };

    useEffect(() => {
        if (flashStatus) {
            showToast(flashStatus);
        }
    }, [flashStatus]);

    const handleExport = () => {
        const rows = [
            ['CafeFinder — Ringkasan Gerai'],
            ['Gerai', branch.storeName],
            ['Area', branch.area],
            ['Periode', 'Semua data tersimpan'],
            ['Dibuat', new Date().toLocaleString('id-ID')],
            [],
            ['Metrik', 'Nilai'],
            ['Pendapatan pesanan selesai', formatRupiah(metrics.revenue)],
            ['Pesanan selesai', metrics.orders],
            ['Rata-rata nilai pesanan', formatRupiah(metrics.average)],
            ['Rata-rata rating', metrics.satisfaction ?? 'Belum ada data'],
            ['Jumlah ulasan', metrics.reviewCount],
            ['Pelanggan berulang', `${branch.repeatRate}%`],
            [],
            ['Metode pembayaran', 'Bagian (%)', 'Jumlah'],
            ...branch.settlements.map((method) => [
                method.label,
                `${method.share}%`,
                formatRupiah(method.amount),
            ]),
            [],
            ['Jam', 'Pesanan selesai', 'Pendapatan'],
            ...hourLabels.map((label, index) => [
                label,
                branch.chart.orders[index] ?? 0,
                formatRupiah(branch.chart.revenue[index] ?? 0),
            ]),
            [],
            ['Peringkat', 'Menu', 'Kategori', 'Pendapatan', 'Jumlah terjual', 'Stok'],
            ...topMenuItems.map((item) => [
                item.rank,
                item.name,
                item.category,
                formatRupiah(item.revenue),
                item.units,
                item.stock.label,
            ]),
        ];
        const csv = rows
            .map((row) =>
                row
                    .map((cell) => `"${String(cell ?? '').replaceAll('"', '""')}"`)
                    .join(','),
            )
            .join('\r\n');
        const blob = new Blob([`\uFEFF${csv}`], {
            type: 'text/csv;charset=utf-8;',
        });
        const url = URL.createObjectURL(blob);
        const anchor = document.createElement('a');

        anchor.href = url;
        anchor.download = `cafefinder-bi-${branch.id}-all-data.csv`;
        document.body.appendChild(anchor);
        anchor.click();
        anchor.remove();
        URL.revokeObjectURL(url);
        showToast(`Laporan BI ${branch.label} berhasil diekspor.`);
    };

    return (
        <>
            <Head title={ownerViewTitles[activeView]} />

            <div className="grid grid-cols-1 gap-5 lg:grid-cols-[260px_minmax(0,1fr)] lg:gap-7">
                <OwnerSidebar
                    branch={branch}
                    activeView={activeView}
                    onNavigate={navigateView}
                    onOpenOrders={openOrdersModal}
                />

                <div className="min-w-0" data-owner-view={activeView}>
                    {activeView === 'profile' && (
                        <LazyComponent
                            load={loadCafeProfileView}
                            componentProps={{
                                cafeProfile,
                                menuItems: resolvedMenuItems,
                                tablesList,
                                operatingHours,
                                storeCode,
                                notify: showToast,
                            }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Profil gerai belum dapat dimuat."
                        />
                    )}

                    {activeView === 'menu' && (
                        <LazyComponent
                            load={loadCafeProfileView}
                            componentProps={{
                                view: 'menu',
                                cafeProfile,
                                menuItems: resolvedMenuItems,
                                tablesList,
                                storeCode,
                                notify: showToast,
                            }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Menu gerai belum dapat dimuat."
                        />
                    )}

                    {activeView === 'tables' && (
                        <LazyComponent
                            load={loadCafeProfileView}
                            componentProps={{
                                view: 'tables',
                                cafeProfile,
                                menuItems: resolvedMenuItems,
                                tablesList,
                                storeCode,
                                notify: showToast,
                            }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Data meja gerai belum dapat dimuat."
                        />
                    )}

                    {activeView === 'bi' && (
                        <div className="space-y-6">
                            <BiHeader
                                branch={branch}
                                onBranchChange={setBranchId}
                                onExport={handleExport}
                            />
                            <SubscriptionInsightsCard />
                            <StatCards metrics={metrics} branch={branch} />
                            <div className="grid gap-5 xl:grid-cols-[1.72fr_1fr]">
                                <HourlyRushCard branch={branch} />
                                <RetentionCard
                                    branch={branch}
                                    revenue={metrics.revenue}
                                />
                            </div>
                            <div className="grid gap-5 xl:grid-cols-[2.4fr_1fr]">
                                <TopItemsCard
                                    items={topMenuItems}
                                    expanded={catalogExpanded}
                                    onToggle={() =>
                                        setCatalogExpanded((expanded) => !expanded)
                                    }
                                />
                                <CapacityHeatmapCard branch={branch} />
                            </div>
                        </div>
                    )}

                    {activeView === 'reviews' && (
                        <LazyComponent
                            load={loadReviewsView}
                            componentProps={{ branch, notify: showToast, onNavigate: navigateView }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Ulasan gerai belum dapat dimuat."
                        />
                    )}

                    {activeView === 'reservations' && (
                        <LazyComponent
                            load={loadReservationManagementView}
                            componentProps={{ notify: showToast }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Reservasi gerai belum dapat dimuat."
                        />
                    )}

                    {activeView === 'promotions' && (
                        <LazyComponent
                            load={loadCafePromotionsView}
                            componentProps={{ notify: showToast }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Promosi gerai belum dapat dimuat."
                        />
                    )}

                    {activeView === 'payments' && (
                        <LazyComponent
                            load={loadPaymentSettingsView}
                            componentProps={{ settings: merchantPaymentSettings, cafeName: cafeProfile?.name || branch.storeName, flashStatus }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Pengaturan pembayaran belum dapat dimuat."
                        />
                    )}

                    {activeView === 'devices' && (
                        <LazyComponent
                            load={loadDevicesView}
                            componentProps={{ notify: showToast, onNavigate: navigateView }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Perangkat kasir belum dapat dimuat."
                        />
                    )}

                    {activeView === 'schedule' && (
                        <LazyComponent
                            load={loadScheduleView}
                            componentProps={{ notify: showToast, onNavigate: navigateView }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Jadwal dan shift belum dapat dimuat."
                        />
                    )}

                    {activeView === 'cashierStaff' && (
                        <LazyComponent
                            load={loadCashierStaffView}
                            componentProps={{
                                cashiers,
                                storeCode,
                                cafeName: cafeProfile?.name || branch?.name || 'Gerai Anda',
                                flashStatus,
                                notify: showToast,
                            }}
                            loadingFallback={<div role="status" className="min-h-96 animate-pulse rounded-2xl bg-stone-100 dark:bg-stone-900" />}
                            errorMessage="Data staf kasir belum dapat dimuat."
                        />
                    )}
                </div>
            </div>

            {ownerModalLoaded && (
                <LazyComponent
                    load={loadOwnerModal}
                    componentProps={{
                        show: activeModal === 'orders',
                        onClose: () => setActiveModal(null),
                        title: 'Pesanan gerai',
                        description: `${liveOrders.length} pesanan tercatat untuk ${branch.label}.`,
                        maxWidth: '2xl',
                    }}
                    loadingFallback={<div role="status" aria-live="polite" className="fixed inset-0 z-100 flex items-center justify-center bg-stone-950/45 text-sm text-white">Memuat pesanan gerai…</div>}
                    errorMessage="Pesanan gerai belum dapat dimuat."
                    errorFallback={(onRetry) => (
                        <div role="alert" className="fixed inset-0 z-100 flex items-center justify-center bg-stone-950/50 p-4">
                            <div className="rounded-2xl bg-white p-6 text-center shadow-xl dark:bg-stone-900">
                                <p className="text-sm text-stone-700 dark:text-stone-200">Pesanan gerai belum dapat dimuat.</p>
                                <div className="mt-4 flex justify-center gap-3">
                                    <button type="button" onClick={() => setActiveModal(null)} className="rounded-lg border border-stone-300 px-3 py-2 text-sm font-semibold dark:border-stone-700">Tutup</button>
                                    <button type="button" onClick={onRetry} className="rounded-lg bg-amber-900 px-3 py-2 text-sm font-semibold text-white">Coba lagi</button>
                                </div>
                            </div>
                        </div>
                    )}
                >
                    <div className="px-5 py-5">
                        {liveOrders.length > 0 ? (
                            <ul className="divide-y divide-[#F0EFF4]">
                                {liveOrders.map((order) => (
                                    <li
                                        key={order.id}
                                        className="flex flex-wrap items-center justify-between gap-3 py-3 first:pt-0 last:pb-0"
                                    >
                                        <div className="min-w-0">
                                            <p className="truncate text-[12px] font-semibold text-[#292632]">
                                                {order.order_code || `#${order.id}`}
                                            </p>
                                            <p className="mt-1 text-[10.5px] text-[#77727F]">
                                                {orderStatusLabels[order.status] ?? order.status} · {formatOrderDate(order.ordered_at)}
                                            </p>
                                        </div>
                                        <p className="text-[12px] font-semibold text-[#3F3B47]">
                                            {formatRupiah(order.total_amount)}
                                        </p>
                                    </li>
                                ))}
                            </ul>
                        ) : (
                            <p className="rounded-xl border border-dashed border-[#E6E3EA] px-4 py-8 text-center text-[12px] text-[#77727F]">
                                Belum ada pesanan untuk gerai ini.
                            </p>
                        )}
                    </div>
                </LazyComponent>
            )}

            {toast && (
                <div
                    role="status"
                    aria-live="polite"
                    className="fixed bottom-5 right-5 z-70 flex max-w-90 items-start gap-2 rounded-xl bg-[#231F2B] px-4 py-3 text-[11.5px] font-medium leading-4 text-white shadow-xl shadow-[#231F2B]/25"
                >
                    <CheckCircle2
                        aria-hidden="true"
                        className="mt-0.5 h-4 w-4 shrink-0 text-[#8FE5C6]"
                    />
                    {toast}
                </div>
            )}
        </>
    );
}
