import { useState } from 'react';
import { Head, useForm } from '@inertiajs/react';
import { ArrowRight, Eye, EyeOff, LockKeyhole, ShieldCheck } from 'lucide-react';

export default function AdminLogin({ status }) {
    const [showPassword, setShowPassword] = useState(false);
    const form = useForm({ email: '', password: '', remember: false });

    const submit = (event) => {
        event.preventDefault();
        form.post(route('admin.login.store'));
    };

    return (
        <main className="flex min-h-screen items-center justify-center bg-stone-100 px-4 py-10 text-stone-900 dark:bg-stone-950 dark:text-stone-100 sm:px-6">
            <Head title="Login Administrator" />
            <div className="grid w-full max-w-5xl overflow-hidden rounded-[2rem] border border-stone-200 bg-white shadow-xl shadow-stone-900/10 dark:border-stone-800 dark:bg-stone-900 lg:grid-cols-[1fr_1.05fr]">
                <section className="relative flex min-h-64 flex-col justify-between overflow-hidden bg-[#56311F] p-7 text-white sm:p-10 lg:min-h-[620px]">
                    <div aria-hidden="true" className="pointer-events-none absolute -right-24 -top-24 h-72 w-72 rounded-full border-[38px] border-amber-100/10" />
                    <div aria-hidden="true" className="pointer-events-none absolute -bottom-28 -left-20 h-72 w-72 rounded-full border-[38px] border-amber-100/10" />
                    <div className="relative flex items-center gap-3">
                        <span className="rounded-2xl bg-white/10 p-3 ring-1 ring-white/20"><ShieldCheck aria-hidden="true" className="h-6 w-6" /></span>
                        <div><p className="text-lg font-extrabold tracking-tight">CafeFinder</p><p className="text-xs text-amber-100/75">Platform administration</p></div>
                    </div>
                    <div className="relative mt-10 max-w-md lg:mt-0">
                        <p className="text-xs font-bold uppercase tracking-[0.22em] text-amber-200">Super Admin</p>
                        <h1 className="mt-4 text-3xl font-extrabold leading-tight sm:text-4xl">Kelola platform dengan aman.</h1>
                        <p className="mt-4 max-w-sm text-sm leading-6 text-amber-50/80">Masuk ke ruang pengelolaan CafeFinder. Akses ini khusus untuk administrator platform.</p>
                    </div>
                    <p className="relative mt-10 text-xs text-amber-100/65 lg:mt-0">Akses gerai dan terminal POS tetap terpisah dari akun administrator.</p>
                </section>

                <section className="flex items-center justify-center p-6 sm:p-10 lg:p-14">
                    <div className="w-full max-w-md">
                        <div className="mb-8 lg:hidden"><p className="text-xs font-bold uppercase tracking-[0.2em] text-amber-900 dark:text-amber-400">CafeFinder · Super Admin</p></div>
                        <div className="mb-8">
                            <div className="mb-5 inline-flex rounded-xl bg-amber-50 p-3 text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300"><LockKeyhole aria-hidden="true" className="h-5 w-5" /></div>
                            <h2 className="text-2xl font-extrabold tracking-tight">Login administrator</h2>
                            <p className="mt-2 text-sm leading-6 text-stone-500 dark:text-stone-400">Gunakan email dan password akun administrator yang telah diprovisikan.</p>
                        </div>

                        {status && <p role="status" className="mb-5 rounded-xl bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{status}</p>}

                        <form onSubmit={submit} className="space-y-5" aria-busy={form.processing}>
                            <div>
                                <label htmlFor="admin-email" className="mb-2 block text-sm font-semibold">Email administrator</label>
                                <input id="admin-email" type="email" name="email" autoComplete="username" autoFocus required value={form.data.email} onChange={(event) => form.setData('email', event.target.value)} aria-invalid={Boolean(form.errors.email)} aria-describedby={form.errors.email ? 'admin-email-error' : undefined} className="block w-full rounded-xl border-stone-300 bg-white px-4 py-3 text-sm shadow-xs outline-none transition placeholder:text-stone-400 focus:border-amber-800 focus:ring-amber-800 dark:border-stone-700 dark:bg-stone-950" placeholder="nama@cafefinder.id" />
                                {form.errors.email && <p id="admin-email-error" role="alert" className="mt-2 text-sm text-rose-700 dark:text-rose-300">{form.errors.email}</p>}
                            </div>

                            <div>
                                <label htmlFor="admin-password" className="mb-2 block text-sm font-semibold">Password</label>
                                <div className="relative">
                                    <input id="admin-password" type={showPassword ? 'text' : 'password'} name="password" autoComplete="current-password" required value={form.data.password} onChange={(event) => form.setData('password', event.target.value)} aria-invalid={Boolean(form.errors.password)} aria-describedby={form.errors.password ? 'admin-password-error' : undefined} className="block w-full rounded-xl border-stone-300 bg-white px-4 py-3 pe-12 text-sm shadow-xs outline-none transition placeholder:text-stone-400 focus:border-amber-800 focus:ring-amber-800 dark:border-stone-700 dark:bg-stone-950" placeholder="Masukkan password" />
                                    <button type="button" onClick={() => setShowPassword((visible) => !visible)} aria-label={showPassword ? 'Sembunyikan password' : 'Tampilkan password'} className="absolute inset-y-0 right-0 inline-flex items-center px-4 text-stone-500 hover:text-stone-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:hover:text-stone-200">{showPassword ? <EyeOff aria-hidden="true" className="h-4 w-4" /> : <Eye aria-hidden="true" className="h-4 w-4" />}</button>
                                </div>
                                {form.errors.password && <p id="admin-password-error" role="alert" className="mt-2 text-sm text-rose-700 dark:text-rose-300">{form.errors.password}</p>}
                            </div>

                            <label className="flex items-center gap-2 text-sm text-stone-600 dark:text-stone-300">
                                <input type="checkbox" checked={form.data.remember} onChange={(event) => form.setData('remember', event.target.checked)} className="rounded border-stone-300 text-amber-900 focus:ring-amber-800 dark:border-stone-700" />
                                Ingat sesi pada perangkat ini
                            </label>

                            <button type="submit" disabled={form.processing} className="group inline-flex w-full items-center justify-center gap-2 rounded-xl bg-[#56311F] px-4 py-3.5 text-sm font-bold text-white shadow-sm transition hover:bg-[#432516] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-amber-800 disabled:cursor-wait disabled:opacity-60">
                                {form.processing ? 'Memverifikasi…' : 'Masuk ke dashboard'}
                                {!form.processing && <ArrowRight aria-hidden="true" className="h-4 w-4 transition-transform group-hover:translate-x-0.5" />}
                            </button>
                        </form>

                        <p className="mt-7 border-t border-stone-200 pt-5 text-xs leading-5 text-stone-500 dark:border-stone-800 dark:text-stone-400">Akun admin yang belum memverifikasi email akan diarahkan ke proses verifikasi. Akun owner, kasir, dan visitor tidak dapat menggunakan portal ini.</p>
                    </div>
                </section>
            </div>
        </main>
    );
}
