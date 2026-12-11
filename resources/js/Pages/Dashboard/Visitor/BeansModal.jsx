import { Coffee, X } from 'lucide-react';

export default function BeansModal({ isOpen, onClose }) {
    if (!isOpen) return null;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="presentation">
            <section role="dialog" aria-modal="true" aria-labelledby="beans-title" className="w-full max-w-md overflow-hidden rounded-3xl border border-stone-200 bg-white shadow-2xl">
                <header className="flex items-center justify-between border-b bg-[#FAF8F5] px-6 py-4">
                    <h2 id="beans-title" className="flex items-center gap-2 font-bold text-stone-900"><Coffee className="h-5 w-5 text-amber-900" />Produk biji kopi</h2>
                    <button type="button" onClick={onClose} aria-label="Tutup produk" className="rounded-full p-2 hover:bg-stone-200"><X className="h-5 w-5" /></button>
                </header>
                <p className="p-6 text-sm leading-relaxed text-stone-600">Katalog dan checkout produk belum terhubung ke backend. Tidak ada produk atau harga yang ditawarkan dari data contoh.</p>
            </section>
        </div>
    );
}
