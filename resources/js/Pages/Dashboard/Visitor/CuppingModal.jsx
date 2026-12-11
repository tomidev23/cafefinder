import { Calendar, X } from 'lucide-react';

export default function CuppingModal({ isOpen, onClose }) {
    if (!isOpen) return null;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="presentation">
            <section role="dialog" aria-modal="true" aria-labelledby="cupping-title" className="w-full max-w-md overflow-hidden rounded-3xl border border-stone-200 bg-white shadow-2xl">
                <header className="flex items-center justify-between border-b bg-[#FAF8F5] px-6 py-4">
                    <h2 id="cupping-title" className="flex items-center gap-2 font-bold text-stone-900"><Calendar className="h-5 w-5 text-amber-900" />Kegiatan cupping</h2>
                    <button type="button" onClick={onClose} aria-label="Tutup kegiatan cupping" className="rounded-full p-2 hover:bg-stone-200"><X className="h-5 w-5" /></button>
                </header>
                <p className="p-6 text-sm leading-relaxed text-stone-600">Daftar kegiatan dan pendaftaran cupping belum terhubung ke data server. Belum ada pendaftaran yang dibuat.</p>
            </section>
        </div>
    );
}
