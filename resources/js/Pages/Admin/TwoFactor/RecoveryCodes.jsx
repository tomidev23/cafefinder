import { Head, Link } from '@inertiajs/react';
import { useState } from 'react';
import { Copy, ShieldCheck } from 'lucide-react';

export default function RecoveryCodes({ codes }) {
    const [copied, setCopied] = useState(false);
    const copyCodes = async () => { await navigator.clipboard.writeText(codes.join('\n')); setCopied(true); };

    return (
        <main className="flex min-h-screen items-center justify-center bg-stone-100 px-4 py-10 text-stone-900 dark:bg-stone-950 dark:text-stone-100">
            <Head title="Simpan recovery codes" />
            <section className="w-full max-w-xl rounded-3xl border border-stone-200 bg-white p-7 shadow-xl shadow-stone-900/5 dark:border-stone-800 dark:bg-stone-900 sm:p-9">
                <div className="mb-5 inline-flex rounded-2xl bg-amber-50 p-3 text-[#56311F] dark:bg-amber-950/40 dark:text-amber-300"><ShieldCheck aria-hidden="true" className="h-6 w-6" /></div>
                <h1 className="text-2xl font-extrabold">Simpan recovery codes</h1>
                <p className="mt-2 text-sm leading-6 text-stone-600 dark:text-stone-300">Kode ini hanya ditampilkan sekali. Simpan di tempat aman, di luar perangkat ini. Setiap kode hanya dapat dipakai satu kali.</p>
                <ol aria-label="Recovery codes" className="mt-6 grid gap-2 rounded-2xl border border-stone-200 bg-stone-50 p-4 font-mono text-sm sm:grid-cols-2 dark:border-stone-700 dark:bg-stone-950">{codes.map((code) => <li key={code} className="rounded-lg bg-white px-3 py-2 dark:bg-stone-900">{code}</li>)}</ol>
                <button type="button" onClick={copyCodes} className="mt-4 inline-flex w-full items-center justify-center gap-2 rounded-xl border border-stone-300 px-4 py-3 text-sm font-bold hover:bg-stone-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-amber-800 dark:border-stone-700 dark:hover:bg-stone-800"><Copy className="h-4 w-4" />{copied ? 'Recovery codes disalin' : 'Salin semua recovery codes'}</button>
                {copied && <p role="status" className="mt-2 text-center text-xs text-emerald-700">Simpan salinan ini sebelum melanjutkan.</p>}
                <Link href={route('admin.index')} className="mt-5 block rounded-xl bg-[#56311F] px-4 py-3 text-center text-sm font-bold text-white hover:bg-[#432516]">Lanjutkan ke dashboard</Link>
            </section>
        </main>
    );
}
