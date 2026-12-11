import { Gift, X } from 'lucide-react';

export default function VoucherModal({ isOpen, onClose, stampsCount = 0 }) {
    if (!isOpen) return null;

    return (
        <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/60 p-4" role="presentation">
            <section role="dialog" aria-modal="true" aria-labelledby="voucher-title" className="w-full max-w-md overflow-hidden rounded-3xl border border-stone-200 bg-white shadow-2xl">
                <header className="flex items-center justify-between bg-[#56311F] p-5 text-white">
                    <div className="flex items-center gap-2"><Gift className="h-5 w-5" /><h2 id="voucher-title" className="font-bold">Voucher dan loyalty</h2></div>
                    <button type="button" onClick={onClose} aria-label="Tutup voucher" className="rounded-full p-2 hover:bg-white/15"><X className="h-5 w-5" /></button>
                </header>
                <div className="space-y-3 p-6">
                    <p className="text-sm text-stone-800">Cap tersimpan: <strong>{stampsCount}</strong></p>
                    <p className="rounded-xl border border-dashed border-stone-300 bg-[#FAF8F5] p-4 text-sm leading-relaxed text-stone-600">
                        Penukaran voucher dan saldo loyalty belum tersedia. CafeFinder tidak membuat klaim reward atau saldo sebelum ada data transaksi yang mendukungnya.
                    </p>
                    <button type="button" onClick={onClose} className="rounded-xl bg-[#56311F] px-4 py-2.5 text-sm font-bold text-white">Tutup</button>
                </div>
            </section>
        </div>
    );
}
