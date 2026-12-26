import { Head, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { Copy, ShieldCheck } from 'lucide-react';

export default function Setup({ setupStarted, manualKey, qrCode }) {
    const form = useForm({ current_password: '', authenticator_code: '' });
    const [copied, setCopied] = useState(false);
    const begin = (event) => {
        event.preventDefault();
        form.post(route('admin.two-factor.setup.begin'), { onSuccess: () => form.reset() });
    };
    const confirm = (event) => {
        event.preventDefault();
        form.post(route('admin.two-factor.setup.confirm'), { onSuccess: () => form.reset() });
    };

    return (
        <main className="cf-auth-shell flex min-h-screen items-center justify-center px-4 py-10">
            <Head title="Aktifkan autentikasi dua faktor" />
            <section className="cf-card-surface w-full max-w-2xl p-6 sm:p-9">
                <div className="mb-6 inline-flex rounded-2xl bg-amber-50 p-3 text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300"><ShieldCheck aria-hidden="true" className="h-6 w-6" /></div>
                <p className="text-xs font-bold uppercase tracking-[0.18em] text-amber-900 dark:text-amber-400">CafeFinder · Super Admin</p>
                <h1 className="mt-2 text-2xl font-extrabold">Amankan akun administrator</h1>
                <p className="mt-2 text-sm leading-6 text-stone-600 dark:text-stone-300">Authenticator wajib untuk seluruh akun Super Admin. Gunakan aplikasi authenticator berbasis TOTP.</p>
                {!setupStarted ? (
                    <form onSubmit={begin} className="mt-7 space-y-4" aria-busy={form.processing}>
                        <label className="block text-sm font-semibold" htmlFor="current-password">Konfirmasi password saat ini</label>
                        <input id="current-password" type="password" autoComplete="current-password" required value={form.data.current_password} onChange={(event) => form.setData('current_password', event.target.value)} aria-invalid={Boolean(form.errors.current_password)} aria-describedby={form.errors.current_password ? 'setup-current-password-error' : undefined} className="w-full rounded-xl border-stone-300 bg-white px-4 py-3 text-sm focus:border-amber-800 focus:ring-amber-800 dark:border-stone-700 dark:bg-stone-950" />
                        {form.errors.current_password && <p id="setup-current-password-error" role="alert" className="text-sm text-rose-700">{form.errors.current_password}</p>}
                        <button disabled={form.processing} className="cf-action-primary cf-focus-visible min-h-11 w-full px-4 py-3 font-bold disabled:opacity-60">{form.processing ? 'Menyiapkan…' : 'Mulai penyiapan'}</button>
                    </form>
                ) : (
                    <form onSubmit={confirm} className="mt-7 space-y-5" aria-busy={form.processing}>
                        <div className="grid gap-5 sm:grid-cols-[220px_1fr] sm:items-center">
                            <div className="mx-auto rounded-2xl border border-stone-200 bg-white p-3 dark:border-stone-700"><img src={qrCode} alt="QR authenticator CafeFinder yang dibuat secara lokal" className="h-48 w-48" /></div>
                            <div><h2 className="font-bold">Pindai QR atau masukkan kunci</h2><p className="mt-2 text-sm leading-6 text-stone-600 dark:text-stone-300">Jangan bagikan kunci ini. QR dibuat oleh aplikasi dan tidak dikirim ke layanan luar.</p><div className="mt-3 flex items-center gap-2 rounded-xl bg-stone-100 p-3 font-mono text-sm tracking-wider dark:bg-stone-950"><code className="break-all">{manualKey}</code><button type="button" aria-label="Salin kunci setup" onClick={async () => { await navigator.clipboard.writeText(manualKey); setCopied(true); }} className="rounded-lg p-2 hover:bg-stone-200 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:hover:bg-stone-800"><Copy className="h-4 w-4" /></button></div>{copied && <p role="status" className="mt-2 text-xs text-emerald-700">Kunci disalin.</p>}</div>
                        </div>
                        <div><label htmlFor="authenticator-code" className="mb-2 block text-sm font-semibold">Kode 6 digit</label><input id="authenticator-code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" maxLength={6} required value={form.data.authenticator_code} onChange={(event) => form.setData('authenticator_code', event.target.value.replace(/\D/g, '').slice(0, 6))} aria-invalid={Boolean(form.errors.authenticator_code)} aria-describedby={form.errors.authenticator_code ? 'setup-authenticator-code-error' : undefined} className="w-full rounded-xl border-stone-300 bg-white px-4 py-3 text-center font-mono text-lg tracking-[0.5em] focus:border-amber-800 focus:ring-amber-800 dark:border-stone-700 dark:bg-stone-950" />{form.errors.authenticator_code && <p id="setup-authenticator-code-error" role="alert" className="mt-2 text-sm text-rose-700">{form.errors.authenticator_code}</p>}</div>
                        <label className="block text-sm font-semibold" htmlFor="confirm-password">Konfirmasi password saat ini</label>
                        <input id="confirm-password" type="password" autoComplete="current-password" required value={form.data.current_password} onChange={(event) => form.setData('current_password', event.target.value)} aria-invalid={Boolean(form.errors.current_password)} aria-describedby={form.errors.current_password ? 'setup-confirm-password-error' : undefined} className="w-full rounded-xl border-stone-300 bg-white px-4 py-3 text-sm focus:border-amber-800 focus:ring-amber-800 dark:border-stone-700 dark:bg-stone-950" />
                        {form.errors.current_password && <p id="setup-confirm-password-error" role="alert" className="text-sm text-rose-700">{form.errors.current_password}</p>}
                        <button disabled={form.processing} className="cf-action-primary cf-focus-visible min-h-11 w-full px-4 py-3 font-bold disabled:opacity-60">{form.processing ? 'Memverifikasi…' : 'Konfirmasi dan aktifkan 2FA'}</button>
                    </form>
                )}
                <p className="mt-6 border-t border-stone-200 pt-4 text-xs leading-5 text-stone-500 dark:border-stone-800">Sampai autentikasi dua faktor selesai, akses dashboard dan seluruh endpoint administratif tetap terkunci.</p>
            </section>
        </main>
    );
}
