import { useState } from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import { ArrowLeft, Delete, Eye, EyeOff, Home, LockKeyhole, Store } from 'lucide-react';
import ThemeSwitcher from '@/Components/ThemeSwitcher';

export default function CashierLogin({ status }) {
    const savedStoreCode = typeof window === 'undefined' ? '' : window.localStorage.getItem('cafefinder.pos.store_code') ?? '';
    const [rememberStore, setRememberStore] = useState(Boolean(savedStoreCode));
    const [showPin, setShowPin] = useState(false);
    const { data, setData, post, processing, errors, reset } = useForm({ store_code: savedStoreCode, staff: '', pin: '' });
    const cashierReady = data.store_code.trim().length > 0 && data.staff.trim().length > 0 && data.pin.length === 6;

    const updatePin = (pin) => setData('pin', pin.slice(0, 6));

    const submit = (event) => {
        event.preventDefault();
        if (rememberStore) {
            window.localStorage.setItem('cafefinder.pos.store_code', data.store_code.trim().toUpperCase());
        } else {
            window.localStorage.removeItem('cafefinder.pos.store_code');
        }
        post(route('login.cashier'), { onFinish: () => reset('pin') });
    };

    return (
        <div className="auth-page cf-auth-shell flex min-h-screen flex-col antialiased" style={{ fontFamily: "'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif" }}>
            <Head title="Masuk Kasir — CafeFinder" />
            <header className="flex items-center justify-between border-b border-stone-200/80 bg-white/95 px-4 py-3 sm:px-6 lg:px-10 dark:border-stone-800 dark:bg-stone-900/95">
                <Link href="/" className="flex items-center gap-2.5 rounded-lg focus-visible:ring-2 focus-visible:ring-[#8D4B00]"><img src="/img/logo/logoamber.svg" alt="CafeFinder" className="h-9 w-9" /><span className="cf-brand-text text-xl font-bold dark:text-amber-300">CafeFinder</span></Link>
                <div className="flex items-center gap-2 sm:gap-3"><ThemeSwitcher /><Link href="/" aria-label="Kembali ke beranda CafeFinder" className="inline-flex min-h-10 items-center gap-1.5 rounded-xl border border-stone-200 px-3 text-xs focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:border-stone-700"><Home aria-hidden="true" className="h-4 w-4" /><span className="hidden sm:inline">Beranda</span></Link></div>
            </header>
            <main className="mx-auto grid w-full max-w-5xl flex-1 grid-cols-1 items-center gap-6 px-4 py-8 sm:px-6 lg:grid-cols-2 lg:px-10">
                <aside className="order-2 rounded-2xl border border-stone-200 bg-white p-6 shadow-xs dark:border-stone-800 dark:bg-stone-900 lg:order-1"><div className="flex items-center gap-3"><span className="inline-flex h-12 w-12 items-center justify-center rounded-xl bg-[#56311F] text-white"><Store aria-hidden="true" className="h-6 w-6" /></span><div><p className="text-xs font-bold uppercase tracking-wide text-[#8D4B00] dark:text-amber-400">Akses staf</p><h2 className="text-xl font-bold text-stone-900 dark:text-stone-100">Terminal kasir CafeFinder</h2></div></div><p className="mt-4 text-sm leading-relaxed text-stone-600 dark:text-stone-300">Gunakan kode gerai, kode staf, dan PIN yang diberikan oleh pemilik kafe Anda.</p></aside>
                <section className="cf-card-surface order-1 p-6 sm:p-8 lg:order-2"><p className="text-[10px] font-bold uppercase tracking-wider text-[#8D4B00] dark:text-amber-400">Login kasir</p><h1 className="mt-1.5 text-2xl font-bold text-stone-900 dark:text-stone-100">Masuk ke terminal</h1>
                    {status && <p role="status" className="mt-4 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{status}</p>}
                    <form onSubmit={submit} className="mt-6 space-y-4">
                        <label htmlFor="store_code" className="block text-sm font-semibold text-stone-700 dark:text-stone-300">Kode gerai<input id="store_code" name="store_code" type="text" autoComplete="organization" value={data.store_code} onChange={(event) => setData('store_code', event.target.value.toUpperCase())} aria-invalid={Boolean(errors.store_code)} aria-describedby={errors.store_code ? 'store-code-error' : undefined} className="mt-1.5 block h-12 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm text-stone-900 focus:border-[#8D4B00] focus:ring-2 focus:ring-[#8D4B00]/20 dark:border-stone-700 dark:bg-stone-950 dark:text-stone-100" />{errors.store_code && <span id="store-code-error" role="alert" className="mt-1 block text-sm text-rose-700 dark:text-rose-400">{errors.store_code}</span>}</label>
                        <label htmlFor="staff" className="block text-sm font-semibold text-stone-700 dark:text-stone-300">Kode staf<input id="staff" name="staff" type="text" autoComplete="username" value={data.staff} onChange={(event) => setData('staff', event.target.value)} aria-invalid={Boolean(errors.staff)} aria-describedby={errors.staff ? 'staff-code-error' : undefined} className="mt-1.5 block h-12 w-full rounded-xl border border-stone-300 bg-white px-3 text-sm text-stone-900 focus:border-[#8D4B00] focus:ring-2 focus:ring-[#8D4B00]/20 dark:border-stone-700 dark:bg-stone-950 dark:text-stone-100" />{errors.staff && <span id="staff-code-error" role="alert" className="mt-1 block text-sm text-rose-700 dark:text-rose-400">{errors.staff}</span>}</label>
                        <label htmlFor="pin" className="block text-sm font-semibold text-stone-700 dark:text-stone-300">PIN kasir (6 digit)<span className="mt-1.5 flex h-12 items-center rounded-xl border border-stone-300 bg-white px-3 focus-within:border-[#8D4B00] focus-within:ring-2 focus-within:ring-[#8D4B00]/20 dark:border-stone-700 dark:bg-stone-950"><LockKeyhole aria-hidden="true" className="mr-2 h-4 w-4 text-stone-500" /><input id="pin" name="pin" type={showPin ? 'text' : 'password'} inputMode="numeric" pattern="[0-9]*" maxLength={6} autoComplete="current-password" value={data.pin} onChange={(event) => updatePin(event.target.value.replace(/\D/g, ''))} aria-invalid={Boolean(errors.pin)} aria-describedby={errors.pin ? 'pin-status pin-error' : 'pin-status'} className="h-full min-w-0 flex-1 border-0 bg-transparent p-0 text-sm tracking-[0.3em] text-stone-900 focus:ring-0 dark:text-stone-100" /><button type="button" aria-label={showPin ? 'Sembunyikan PIN' : 'Tampilkan PIN'} aria-pressed={showPin} onClick={() => setShowPin((visible) => !visible)} className="inline-flex h-9 w-9 items-center justify-center rounded-lg text-stone-600 focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:text-stone-300">{showPin ? <EyeOff aria-hidden="true" className="h-4 w-4" /> : <Eye aria-hidden="true" className="h-4 w-4" />}</button></span>
                            <span id="pin-status" role="status" aria-live="polite" className="mt-1 block text-xs text-stone-600 dark:text-stone-400">{data.pin.length} dari 6 digit PIN terisi</span>
                            {errors.pin && <span id="pin-error" role="alert" className="mt-1 block text-sm text-rose-700 dark:text-rose-400">{errors.pin}</span>}
                            <span className="mx-auto mt-3 grid max-w-xs grid-cols-3 gap-2">
                                {['1', '2', '3', '4', '5', '6', '7', '8', '9', 'clear', '0', 'back'].map((key) => (
                                    <button key={key} type="button" aria-label={key === 'clear' ? 'Hapus seluruh PIN' : key === 'back' ? 'Hapus digit terakhir' : `Angka ${key}`} onClick={() => updatePin(key === 'clear' ? '' : key === 'back' ? data.pin.slice(0, -1) : `${data.pin}${key}`)} className="inline-flex h-11 items-center justify-center rounded-xl border border-stone-300 bg-white text-sm font-bold text-stone-800 focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:border-stone-700 dark:bg-stone-900 dark:text-stone-100">
                                        {key === 'back' ? <Delete aria-hidden="true" className="h-4 w-4" /> : key === 'clear' ? 'C' : key}
                                    </button>
                                ))}
                            </span>
                        </label>
                        <label className="flex items-center gap-2 text-sm text-stone-600 dark:text-stone-400"><input type="checkbox" checked={rememberStore} onChange={(event) => setRememberStore(event.target.checked)} className="h-4 w-4 rounded border-stone-400 text-[#8D4B00] focus:ring-[#8D4B00]" />Ingat kode gerai di perangkat ini</label>
                        <button type="submit" disabled={!cashierReady || processing} className="cf-action-primary cf-focus-visible inline-flex h-12 w-full items-center justify-center gap-2 px-4 text-sm font-bold disabled:opacity-50">{processing ? 'Memproses…' : 'Masuk ke terminal'}<ArrowLeft aria-hidden="true" className="h-4 w-4 rotate-180" /></button>
                    </form>
                    <p className="mt-5 border-t border-stone-200 pt-4 text-sm dark:border-stone-800"><Link href={route('login')} className="font-semibold text-[#8D4B00] focus-visible:ring-2 focus-visible:ring-[#8D4B00] dark:text-amber-400">Kembali ke login CafeFinder</Link></p>
                </section>
            </main>
        </div>
    );
}
