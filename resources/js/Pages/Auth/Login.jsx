import { useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowRight, Eye, EyeOff, Home, LockKeyhole, Monitor, ShieldCheck, UserRound } from 'lucide-react';
import ThemeSwitcher from '@/Components/ThemeSwitcher';

export default function Login({ status }) {
    const [showPassword, setShowPassword] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({
        email: '',
        password: '',
        remember: false,
    });

    const submit = (event) => {
        event.preventDefault();
        post(route('login'), { onFinish: () => reset('password') });
    };

    return (
        <div className="auth-page cf-auth-shell flex min-h-screen flex-col antialiased" style={{ fontFamily: "'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif" }}>
            <Head title="Masuk ke CafeFinder" />
            <header className="flex items-center justify-between border-b border-stone-200/80 bg-white/95 px-4 py-3 sm:px-6 lg:px-10 dark:border-stone-800 dark:bg-stone-900/95">
                <Link href="/" className="flex items-center gap-2.5 rounded-lg focus:outline-none focus-visible:ring-2 focus-visible:ring-[#8D4B00]">
                    <img src="/img/logo/logoamber.svg" alt="CafeFinder" className="h-9 w-9" />
                    <span className="cf-brand-text text-xl font-bold tracking-tight dark:text-amber-300">CafeFinder</span>
                </Link>
                <div className="flex items-center gap-3">
                    <ThemeSwitcher />
                    <Link href="/" aria-label="Kembali ke beranda CafeFinder" className="inline-flex min-h-10 items-center gap-1.5 rounded-xl border border-stone-200 px-3 text-xs text-stone-700 focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:border-stone-700 dark:text-stone-200">
                        <Home aria-hidden="true" className="h-4 w-4" /><span className="hidden sm:inline">Beranda</span>
                    </Link>
                </div>
            </header>
            <main className="mx-auto grid w-full max-w-5xl flex-1 items-center gap-6 px-4 py-8 sm:px-6 lg:grid-cols-2 lg:px-10">
                <aside className="order-2 overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-xs dark:border-stone-800 dark:bg-stone-900 lg:order-1">
                    <div className="relative h-44 bg-[#56311F] sm:h-52">
                        <img src="/images/cafe-placeholder.svg" alt="Suasana kafe" className="h-full w-full object-cover opacity-80" />
                        <div className="absolute inset-0 bg-gradient-to-t from-[#2A170D]/90 to-transparent" />
                        <h2 className="absolute bottom-5 left-5 right-5 text-2xl font-bold text-white">Temukan ruang dan rasa favorit Anda.</h2>
                    </div>
                    <div className="p-6 text-sm leading-relaxed text-stone-600 dark:text-stone-300">
                        Masuk untuk menemukan kafe, mengelola gerai, atau melanjutkan aktivitas CafeFinder Anda.
                    </div>
                </aside>
                <section className="cf-card-surface order-1 p-6 sm:p-8 lg:order-2">
                    <p className="text-[10px] font-bold uppercase tracking-wider text-[#8D4B00] dark:text-amber-400">Akun CafeFinder</p>
                    <h1 className="mt-1.5 text-2xl font-bold tracking-tight text-stone-900 dark:text-stone-100">Masuk ke CafeFinder</h1>
                    <p className="mt-2 text-sm text-stone-600 dark:text-stone-400">Gunakan email dan kata sandi akun Anda.</p>
                    {status && <p role="status" className="mt-4 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{status}</p>}
                    <form onSubmit={submit} className="mt-6 space-y-4">
                        <label htmlFor="email" className="block text-sm font-semibold text-stone-700 dark:text-stone-300">Alamat email
                            <span className="mt-1.5 flex h-12 items-center gap-2.5 rounded-xl border border-stone-200 bg-stone-50/50 px-3.5 focus-within:border-[#8D4B00] focus-within:ring-2 focus-within:ring-[#8D4B00]/20 dark:border-stone-700 dark:bg-stone-950">
                                <UserRound aria-hidden="true" className="h-4 w-4 text-stone-500" />
                                <input id="email" type="email" name="email" value={data.email} onChange={(event) => setData('email', event.target.value)} autoComplete="username" autoFocus aria-invalid={Boolean(errors.email)} aria-describedby={errors.email ? 'login-email-error' : undefined} className="h-full w-full border-0 bg-transparent p-0 text-sm text-stone-900 focus:ring-0 dark:text-stone-100" />
                            </span>
                            {errors.email && <span id="login-email-error" role="alert" className="mt-1.5 block text-sm text-rose-700 dark:text-rose-400">{errors.email}</span>}
                        </label>
                        <label htmlFor="password" className="block text-sm font-semibold text-stone-700 dark:text-stone-300">Kata sandi
                            <span className="mt-1.5 flex h-12 items-center gap-2.5 rounded-xl border border-stone-200 bg-stone-50/50 px-3.5 focus-within:border-[#8D4B00] focus-within:ring-2 focus-within:ring-[#8D4B00]/20 dark:border-stone-700 dark:bg-stone-950">
                                <LockKeyhole aria-hidden="true" className="h-4 w-4 text-stone-500" />
                                <input id="password" type={showPassword ? 'text' : 'password'} name="password" value={data.password} onChange={(event) => setData('password', event.target.value)} autoComplete="current-password" aria-invalid={Boolean(errors.password)} aria-describedby={errors.password ? 'login-password-error' : undefined} className="h-full w-full border-0 bg-transparent p-0 text-sm text-stone-900 focus:ring-0 dark:text-stone-100" />
                                <button type="button" aria-label={showPassword ? 'Sembunyikan kata sandi' : 'Tampilkan kata sandi'} aria-pressed={showPassword} onClick={() => setShowPassword((visible) => !visible)} className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-stone-600 focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:text-stone-300">
                                    {showPassword ? <EyeOff aria-hidden="true" className="h-4 w-4" /> : <Eye aria-hidden="true" className="h-4 w-4" />}
                                </button>
                            </span>
                            {errors.password && <span id="login-password-error" role="alert" className="mt-1.5 block text-sm text-rose-700 dark:text-rose-400">{errors.password}</span>}
                        </label>
                        <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                            <label className="flex items-center gap-2 text-stone-600 dark:text-stone-400"><input type="checkbox" checked={data.remember} onChange={(event) => setData('remember', event.target.checked)} className="h-4 w-4 rounded border-stone-400 text-[#8D4B00] focus:ring-[#8D4B00]" />Ingat saya</label>
                            <Link href={route('password.request')} className="font-semibold text-[#8D4B00] focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:text-amber-400">Lupa kata sandi?</Link>
                        </div>
                        <button type="submit" disabled={processing} className="cf-action-primary cf-focus-visible inline-flex h-12 w-full items-center justify-center gap-2 px-4 text-sm font-bold disabled:opacity-50">
                            {processing ? 'Memproses…' : 'Masuk'} <ArrowRight aria-hidden="true" className="h-4 w-4" />
                        </button>
                    </form>
                    <div className="mt-5 flex flex-wrap justify-between gap-3 border-t border-stone-200 pt-4 text-sm dark:border-stone-800">
                        <Link href={route('register')} className="font-semibold text-[#8D4B00] focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:text-amber-400">Buat akun</Link>
                        <Link href={route('login.cashier.create')} className="inline-flex items-center gap-1.5 text-stone-600 focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:text-stone-300"><Monitor aria-hidden="true" className="h-4 w-4" />Masuk sebagai kasir</Link>
                    </div>
                </section>
            </main>
            <footer className="border-t border-stone-200/80 px-4 py-4 text-center text-xs text-stone-600 dark:border-stone-800 dark:text-stone-400"><ShieldCheck aria-hidden="true" className="mr-1 inline h-4 w-4 text-emerald-700" />Jaga kerahasiaan kata sandi Anda.</footer>
        </div>
    );
}
