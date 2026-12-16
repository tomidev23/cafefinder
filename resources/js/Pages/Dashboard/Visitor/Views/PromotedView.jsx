import { Tag } from 'lucide-react';

export default function PromotedView() {
    return (
        <section className="rounded-3xl border border-dashed border-[#DFD6CB] bg-white p-8 text-center sm:p-12">
            <Tag aria-hidden="true" className="mx-auto h-9 w-9 text-[#8D4B00]" />
            <h1 className="mt-4 text-xl font-bold text-stone-900">Promosi belum tersedia di halaman pengunjung</h1>
            <p className="mx-auto mt-2 max-w-xl text-sm leading-relaxed text-stone-600">
                Belum ada feed promosi pengunjung yang terhubung pada tab ini. Penawaran, diskon, dan pembayaran QRIS tidak ditampilkan sebelum datanya tersedia dan tervalidasi.
            </p>
        </section>
    );
}
