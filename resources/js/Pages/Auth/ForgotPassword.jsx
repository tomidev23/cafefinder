import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowRight, Home, KeyRound, Mail, ShieldCheck } from 'lucide-react';
import ThemeSwitcher from '@/Components/ThemeSwitcher';

export default function ForgotPassword({ status }) {
    const { data, setData, post, processing, errors } = useForm({ email: '' });

    const submit = (event) => {
        event.preventDefault();
        post(route('password.email'));
    };

    return (
        <div className="auth-page cf-auth-shell flex min-h-screen flex-col antialiased" style={{ fontFamily: "'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif" }}>
            <Head title="Lupa Kata Sandi — CafeFinder" />
            <header className="flex items-center justify-between border-b border-stone-200/80 bg-white/95 px-4 py-3 sm:px-6 lg:px-10 dark:border-stone-800 dark:bg-stone-900/95">
                <Link href="/" className="flex items-center gap-2.5 rounded-lg focus-visible:ring-2 focus-visible:ring-[#8D4B00]"><img src="/img/logo/logoamber.svg" alt="CafeFinder" className="h-9 w-9" /><span className="cf-brand-text text-xl font-bold dark:text-amber-300">CafeFinder</span></Link>
                <div className="flex items-center gap-3"><ThemeSwitcher /><Link href="/" aria-label="Kembali ke beranda CafeFinder" className="inline-flex min-h-10 items-center gap-1.5 rounded-xl border border-stone-200 px-3 text-xs focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:border-stone-700"><Home aria-hidden="true" className="h-4 w-4" /><span className="hidden sm:inline">Beranda</span></Link></div>
            </header>
            <main className="mx-auto grid w-full max-w-5xl flex-1 items-center gap-6 px-4 py-8 sm:px-6 lg:grid-cols-2 lg:px-10">
                <aside className="order-2 overflow-hidden rounded-2xl border border-stone-200 bg-white shadow-xs dark:border-stone-800 dark:bg-stone-900 lg:order-1">
                    <div className="relative h-44 bg-[#56311F]"><img src="/images/cafe-placeholder.svg" alt="" className="h-full w-full object-cover opacity-80" /><div className="absolute inset-0 bg-gradient-to-t from-[#2A170D]/95 to-transparent" /><h2 className="absolute bottom-5 left-5 text-2xl font-bold text-white">Pulihkan akses akun Anda.</h2></div>
                    <div className="p-6 text-sm leading-relaxed text-stone-600 dark:text-stone-300">Masukkan alamat email akun. Jika memenuhi syarat, kami akan mengirimkan tautan untuk mengatur ulang kata sandi.</div>
                </aside>
                <section className="cf-card-surface order-1 p-6 sm:p-8 lg:order-2">
                    <div className="flex items-start justify-between gap-3"><div><p className="text-[10px] font-bold uppercase tracking-wider text-[#8D4B00] dark:text-amber-400">Pemulihan akun</p><h1 className="mt-1.5 text-2xl font-bold text-stone-900 dark:text-stone-100">Lupa kata sandi?</h1><p className="mt-2 text-sm leading-relaxed text-stone-600 dark:text-stone-400">Gunakan alamat email yang terdaftar di CafeFinder.</p></div><KeyRound aria-hidden="true" className="h-6 w-6 shrink-0 text-[#8D4B00] dark:text-amber-400" /></div>
                    {status && <p role="status" className="mt-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm text-emerald-800 dark:border-emerald-900/60 dark:bg-emerald-950/60 dark:text-emerald-300">{status}</p>}
                    <form onSubmit={submit} className="mt-6 space-y-5">
                        <label htmlFor="email" className="block text-sm font-semibold text-stone-700 dark:text-stone-300">Alamat email
                            <span className="mt-1.5 flex h-12 items-center gap-2.5 rounded-xl border border-stone-200 bg-white px-3.5 focus-within:border-[#8D4B00] focus-within:ring-2 focus-within:ring-[#8D4B00]/20 dark:border-stone-700 dark:bg-stone-950"><Mail aria-hidden="true" className="h-4 w-4 text-stone-500" /><input id="email" type="email" name="email" value={data.email} autoComplete="email" autoFocus onChange={(event) => setData('email', event.target.value)} aria-invalid={Boolean(errors.email)} aria-describedby={errors.email ? 'forgot-email-error' : undefined} className="h-full w-full border-0 bg-transparent p-0 text-sm text-stone-900 focus:ring-0 dark:text-stone-100" /></span>
                            {errors.email && <span id="forgot-email-error" role="alert" className="mt-1.5 block text-sm text-rose-700 dark:text-rose-400">{errors.email}</span>}
                        </label>
                        <div className="flex flex-col-reverse gap-3 border-t border-stone-200 pt-4 sm:flex-row sm:items-center sm:justify-between dark:border-stone-800"><Link href={route('login')} className="text-center text-sm font-semibold text-[#8D4B00] focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:text-amber-400 sm:text-left">Kembali ke halaman masuk</Link><button type="submit" disabled={processing} className="cf-action-primary cf-focus-visible inline-flex min-h-11 items-center justify-center gap-2 px-6 text-sm font-semibold disabled:opacity-50">{processing ? 'Mengirim…' : 'Kirim tautan reset'}<ArrowRight aria-hidden="true" className="h-4 w-4" /></button></div>
                    </form>
                </section>
            </main>
            <footer className="border-t border-stone-200/80 px-4 py-4 text-center text-xs text-stone-600 dark:border-stone-800 dark:text-stone-400"><ShieldCheck aria-hidden="true" className="mr-1 inline h-4 w-4 text-emerald-700" />Jaga kerahasiaan tautan pemulihan akun.</footer>
        </div>
    );
}
