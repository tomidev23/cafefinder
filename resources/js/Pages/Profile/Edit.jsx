import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import OwnerLayout from '@/Layouts/OwnerLayout';
import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowLeft, Settings } from 'lucide-react';
import DeleteUserForm from './Partials/DeleteUserForm';
import UpdatePasswordForm from './Partials/UpdatePasswordForm';
import UpdateProfileInformationForm from './Partials/UpdateProfileInformationForm';

export default function Edit({ mustVerifyEmail, status }) {
    const { auth } = usePage().props;
    const isOwner = auth?.user?.role === 'owner';
    const Layout = isOwner ? OwnerLayout : AuthenticatedLayout;

    return (
        <Layout>
            <Head title="Pengaturan Profil" />

            <div className={`py-8 ${isOwner ? '' : 'bg-[#FAF8F5] dark:bg-stone-950'}`}>
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    <header className={`flex flex-col gap-4 rounded-3xl border bg-white p-5 shadow-xs sm:flex-row sm:items-center sm:justify-between sm:p-7 dark:border-stone-800 dark:bg-stone-900 ${
                        isOwner ? 'border-[#E7E8F0]' : 'border-[#EFEAE3]'
                    }`}>
                        <div className="space-y-2">
                            <span className="inline-flex items-center gap-1.5 rounded-full border border-amber-200/70 bg-amber-50 px-3 py-1 text-[11px] font-bold text-amber-900 dark:border-amber-900/60 dark:bg-amber-950/40 dark:text-amber-300">
                                <Settings className="h-3.5 w-3.5" />
                                {isOwner ? 'PORTAL PEMILIK' : 'AKUN CAFEFINDER'}
                            </span>
                            <h1 className="text-2xl font-extrabold tracking-tight text-stone-900 dark:text-stone-100">
                                Pengaturan Profil
                            </h1>
                            <p className="max-w-2xl text-sm leading-relaxed text-stone-500 dark:text-stone-400">
                                {isOwner
                                    ? 'Perbarui informasi profil dan keamanan akun pemilik kafe Anda.'
                                    : 'Perbarui informasi akun dan keamanan Anda.'}
                            </p>
                        </div>

                        <Link
                            href={route('dashboard')}
                            className="inline-flex w-fit items-center gap-2 rounded-xl border border-stone-200 bg-white px-4 py-2.5 text-xs font-bold text-stone-700 transition hover:bg-stone-50 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#56311F] dark:border-stone-700 dark:bg-stone-800 dark:text-stone-200 dark:hover:bg-stone-700"
                        >
                            <ArrowLeft className="h-3.5 w-3.5" />
                            Kembali ke dashboard
                        </Link>
                    </header>

                    <div className="grid items-start gap-6 lg:grid-cols-2">
                        <UpdateProfileInformationForm
                            mustVerifyEmail={mustVerifyEmail}
                            status={status}
                            className={`rounded-3xl border bg-white p-5 shadow-xs sm:p-6 dark:border-stone-800 dark:bg-stone-900 ${
                                isOwner ? 'border-[#E7E8F0]' : 'border-[#EFEAE3]'
                            }`}
                        />

                        <UpdatePasswordForm className={`rounded-3xl border bg-white p-5 shadow-xs sm:p-6 dark:border-stone-800 dark:bg-stone-900 ${
                            isOwner ? 'border-[#E7E8F0]' : 'border-[#EFEAE3]'
                        }`} />
                    </div>

                    <DeleteUserForm className="rounded-3xl border border-rose-200/80 bg-white p-5 shadow-xs sm:p-6 dark:border-rose-900/60 dark:bg-stone-900" />
                </div>
            </div>
        </Layout>
    );
}
