import { ShieldCheck } from 'lucide-react';

export default function AdminDashboard() {
    return (
        <section className="rounded-3xl border border-stone-200 bg-white p-6 shadow-sm dark:border-stone-800 dark:bg-stone-900 sm:p-8">
            <div className="flex items-start gap-4">
                <span className="rounded-2xl bg-amber-50 p-3 text-amber-900 dark:bg-amber-950 dark:text-amber-300">
                    <ShieldCheck aria-hidden="true" className="h-6 w-6" />
                </span>
                <div>
                    <h3 className="text-xl font-bold text-stone-950 dark:text-stone-100">Akses pengelola platform</h3>
                    <p className="mt-2 max-w-2xl text-sm leading-6 text-stone-600 dark:text-stone-300">
                        Statistik dan aktivitas platform akan tersedia setelah dashboard terhubung ke data aktual.
                        Halaman ini tidak menampilkan angka simulasi.
                    </p>
                </div>
            </div>
        </section>
    );
}
