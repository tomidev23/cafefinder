import { Head, Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { ShieldCheck } from 'lucide-react';

export default function Challenge() {
    const [usingRecovery, setUsingRecovery] = useState(false);
    const form = useForm({ authenticator_code: '', recovery_code: '' });
    const submit = (event) => {
        event.preventDefault();
        form.post(route('admin.two-factor.verify'), { onSuccess: () => form.reset() });
    };

    return (
        <main className="cf-auth-shell flex min-h-screen items-center justify-center px-4 py-10">
            <Head title="Verifikasi administrator" />
            <section className="cf-card-surface w-full max-w-md p-7 sm:p-9">
                <div className="mb-5 inline-flex rounded-2xl bg-amber-50 p-3 text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300"><ShieldCheck aria-hidden="true" className="h-6 w-6" /></div>
                <p className="text-xs font-bold uppercase tracking-[0.18em] text-amber-900 dark:text-amber-400">CafeFinder · Super Admin</p>
                <h1 className="mt-2 text-2xl font-extrabold">Verifikasi dua faktor</h1>
                <p className="mt-2 text-sm leading-6 text-stone-600 dark:text-stone-300">Masukkan kode dari aplikasi authenticator untuk melanjutkan.</p>
                <form onSubmit={submit} className="mt-7 space-y-4" aria-busy={form.processing}>
                    {usingRecovery ? <div><label htmlFor="recovery-code" className="mb-2 block text-sm font-semibold">Recovery code</label><input id="recovery-code" autoComplete="one-time-code" required value={form.data.recovery_code} onChange={(event) => form.setData('recovery_code', event.target.value)} aria-invalid={Boolean(form.errors.recovery_code)} aria-describedby={form.errors.recovery_code ? 'recovery-code-error' : undefined} className="w-full rounded-xl border-stone-300 bg-white px-4 py-3 font-mono text-sm focus:border-amber-800 focus:ring-amber-800 dark:border-stone-700 dark:bg-stone-950" />{form.errors.recovery_code && <p id="recovery-code-error" role="alert" className="mt-2 text-sm text-rose-700">{form.errors.recovery_code}</p>}</div> : <div><label htmlFor="authenticator-code" className="mb-2 block text-sm font-semibold">Kode authenticator</label><input id="authenticator-code" inputMode="numeric" autoComplete="one-time-code" pattern="[0-9]{6}" maxLength={6} required value={form.data.authenticator_code} onChange={(event) => form.setData('authenticator_code', event.target.value.replace(/\D/g, '').slice(0, 6))} aria-invalid={Boolean(form.errors.authenticator_code)} aria-describedby={form.errors.authenticator_code ? 'authenticator-code-error' : undefined} className="w-full rounded-xl border-stone-300 bg-white px-4 py-3 text-center font-mono text-xl tracking-[0.5em] focus:border-amber-800 focus:ring-amber-800 dark:border-stone-700 dark:bg-stone-950" />{form.errors.authenticator_code && <p id="authenticator-code-error" role="alert" className="mt-2 text-sm text-rose-700">{form.errors.authenticator_code}</p>}</div>}
                    <button disabled={form.processing} className="cf-action-primary cf-focus-visible min-h-11 w-full px-4 py-3 font-bold disabled:opacity-60">{form.processing ? 'Memverifikasi…' : 'Verifikasi dan lanjutkan'}</button>
                </form>
                <button type="button" aria-pressed={usingRecovery} onClick={() => { setUsingRecovery((value) => !value); form.reset(); form.clearErrors(); }} className="mt-4 w-full rounded-lg px-3 py-2 text-sm font-semibold text-amber-900 underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:text-amber-300">{usingRecovery ? 'Gunakan kode authenticator' : 'Gunakan recovery code'}</button>
                <p className="mt-5 text-center text-xs text-stone-500">Bukan Anda? <Link href={route('admin.logout')} method="post" as="button" className="font-semibold text-amber-900 underline dark:text-amber-300">Keluar</Link></p>
            </section>
        </main>
    );
}
