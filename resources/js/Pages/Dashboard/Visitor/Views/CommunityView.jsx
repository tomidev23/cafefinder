import { Users } from 'lucide-react';

export default function CommunityView() {
    return (
        <section className="rounded-3xl border border-dashed border-[#DFD6CB] bg-white p-8 text-center sm:p-12">
            <Users aria-hidden="true" className="mx-auto h-9 w-9 text-[#8D4B00]" />
            <h1 className="mt-4 text-xl font-bold text-stone-900">Komunitas belum tersedia</h1>
            <p className="mx-auto mt-2 max-w-xl text-sm leading-relaxed text-stone-600">
                Feed diskusi, acara, dan pendaftaran komunitas belum terhubung ke layanan CafeFinder. Tidak ada aktivitas atau jumlah peserta simulasi yang ditampilkan.
            </p>
        </section>
    );
}
