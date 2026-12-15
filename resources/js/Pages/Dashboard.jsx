import { Head } from '@inertiajs/react';
import LazyComponent from '@/Components/LazyComponent';

const loadAuthenticatedLayout = () => import('@/Layouts/AuthenticatedLayout');
const loadOwnerLayout = () => import('@/Layouts/OwnerLayout');
const loadAdminDashboard = () => import('@/Pages/Dashboard/AdminDashboard');
const loadCashierDashboard = () => import('@/Pages/Dashboard/CashierDashboard');
const loadOwnerDashboard = () => import('@/Pages/Dashboard/OwnerDashboard');
const loadVisitorDashboard = () => import('@/Pages/Dashboard/VisitorDashboard');

const roleMeta = {
    visitor: { label: 'Pengunjung', accent: 'from-amber-500 to-orange-500', title: 'Dashboard Pengunjung' },
    owner: { label: 'Owner Cafe', accent: 'from-emerald-500 to-teal-500', title: 'Dashboard Owner Cafe' },
    admin: { label: 'Admin', accent: 'from-violet-500 to-indigo-500', title: 'Dashboard Admin' },
    cashier: { label: 'Admin Kasir', accent: 'from-rose-500 to-pink-500', title: 'Dashboard Admin Kasir' },
};

export default function Dashboard({
    role = 'visitor',
    tab = 'orders',
    selectedCafeSlug = null,
    selectedMenuItemId = null,
    cashiers = [],
    storeCode = null,
    flashStatus = null,
    ...pageData
}) {
    const safeRole = roleMeta[role] ? role : 'visitor';
    const selectedRole = roleMeta[safeRole];

    if (safeRole === 'visitor') {
        return (
            <LazyComponent
                load={loadVisitorDashboard}
                componentProps={{ initialTab: tab, selectedCafeSlug, selectedMenuItemId, ...pageData }}
                errorMessage="Dashboard pengunjung belum dapat dimuat."
            />
        );
    }

    if (safeRole === 'owner') {
        return (
            <LazyComponent
                load={loadOwnerLayout}
                componentProps={{
                    children: (
                        <LazyComponent
                            load={loadOwnerDashboard}
                            componentProps={{ cashiers, storeCode, flashStatus, ...pageData }}
                            errorMessage="Dashboard gerai belum dapat dimuat."
                        />
                    ),
                }}
                errorMessage="Layout gerai belum dapat dimuat."
            />
        );
    }

    return (
        <LazyComponent
            load={loadAuthenticatedLayout}
            componentProps={{
                header: (
                <div className="flex flex-col gap-4 md:flex-row md:items-center md:justify-between">
                    <div>
                        <p className="text-xs font-semibold uppercase tracking-[0.2em] text-amber-900 dark:text-amber-400">
                            Portal CafeFinder
                        </p>
                        <h2 className="mt-1 text-2xl font-bold tracking-tight text-stone-950 dark:text-stone-100">
                            {selectedRole.title}
                        </h2>
                    </div>

                    <div className="flex items-center gap-2">
                        <span className={`rounded-full bg-linear-to-r ${selectedRole.accent} px-3.5 py-1 text-xs font-semibold uppercase tracking-wider text-white shadow-xs`}>
                            {selectedRole.label}
                        </span>
                    </div>
                </div>
                ),
                children: (
                    <>
                        <Head title={selectedRole.title} />

                        <div className="bg-stone-50 py-8 transition-colors duration-200 dark:bg-stone-950">
                            <div className="w-full px-4 sm:px-6 lg:px-8 xl:px-10">
                                <LazyComponent
                                    load={safeRole === 'admin' ? loadAdminDashboard : loadCashierDashboard}
                                    errorMessage="Ringkasan dashboard belum dapat dimuat."
                                />
                            </div>
                        </div>
                    </>
                ),
            }}
            errorMessage="Layout dashboard belum dapat dimuat."
        >
        </LazyComponent>
    );
}
