import { Link } from '@inertiajs/react';
import { Store, QrCode, ChartColumnIncreasing, BadgeCheck } from 'lucide-react';
import { div as motionDiv } from 'framer-motion/m';
import ScrollWordReveal from './ScrollWordReveal';

export default function OwnerCta() {
    return (
        <section id="mitra" className="w-full px-4 py-14 sm:px-6 lg:px-10">
            <div className="grid items-stretch gap-6 rounded-4xl border border-stone-200 bg-stone-950 p-6 text-white shadow-lg shadow-stone-900/10 lg:grid-cols-[1.25fr_0.75fr] lg:p-8">
                <div>
                    <ScrollWordReveal
                        as="h2"
                        text="Daftarkan kafe kamu, bantu pelanggan pesan lebih cepat, dan tampil lebih mudah ditemukan."
                        className="mt-4 max-w-2xl text-2xl font-semibold tracking-tight text-white sm:text-3xl"
                    />
                    <p className="mt-3 max-w-2xl text-sm leading-6 text-stone-300">
                        CafeFinder dirancang untuk discovery lokal yang nyata: listing yang rapi, tag lokasi yang berguna, dan fitur pesanan yang bisa dipakai tanpa drama UI berlebihan.
                    </p>

                    <div className="mt-6 grid gap-3 sm:grid-cols-3">
                        {[
                            { icon: Store, title: 'Listing kafe', desc: 'Area, jam buka, dan menu unggulan.' },
                            { icon: QrCode, title: 'Pesan & bayar', desc: 'Order kasir via app dan QRIS.' },
                            { icon: ChartColumnIncreasing, title: 'Data kunjungan', desc: 'Lihat spot favorit dan jam sibuk.' },
                        ].map((item) => {
                            const Icon = item.icon;
                            return (
                                <motionDiv
                                    key={item.title}
                                    whileHover={{ y: -4, scale: 1.02 }}
                                    transition={{ duration: 0.2 }}
                                    className="rounded-2xl border border-white/10 bg-white/5 p-4"
                                >
                                    <Icon className="h-5 w-5 text-amber-300" />
                                    <h3 className="mt-3 text-sm font-semibold text-white">{item.title}</h3>
                                    <p className="mt-1 text-xs leading-5 text-stone-300">{item.desc}</p>
                                </motionDiv>
                            );
                        })}
                    </div>

                    <div className="mt-6 flex flex-wrap gap-3">
                        <Link
                            href={route('pricing')}
                            className="rounded-full bg-amber-900 px-5 py-3 text-sm font-semibold text-white transition hover:bg-amber-950 focus-visible:ring-2 focus-visible:ring-amber-400 focus-visible:ring-offset-2 focus-visible:ring-offset-stone-950"
                        >
                            Lihat paket promosi
                        </Link>
                        <Link
                            href={route('login', { role: 'owner' })}
                            className="rounded-full border border-white/15 bg-white/5 px-5 py-3 text-sm font-semibold text-white transition hover:bg-white/10 focus-visible:ring-2 focus-visible:ring-amber-400 focus-visible:ring-offset-2 focus-visible:ring-offset-stone-950"
                        >
                            Lihat portal pemilik
                        </Link>
                    </div>
                </div>

                <figure className="flex h-full flex-col justify-between rounded-3xl border border-white/10 bg-white/5 p-5">
                    <div>
                        <div className="flex items-center gap-3">
                            <img src="/img/logo/logocfwhite.svg" alt="logo CafeFinder" className="h-10 w-10 " />
                            <figcaption className="text-xs text-stone-300">
                                <p className="font-semibold text-white">Testimoni Mitra Kafe</p>
                                <p>Pengalaman mitra komunitas CafeFinder</p>
                            </figcaption>
                        </div>
                        <blockquote className="mt-4 text-sm leading-6 text-stone-200">
                            “Listing yang terstruktur membantu pengunjung baru cepat tahu info WiFi, kapasitas colokan, dan menu andalan sebelum datang ke lokasi.”
                        </blockquote>
                    </div>

                    <div className="mt-6 rounded-2xl border border-white/10 bg-stone-900 p-4 text-sm text-stone-200">
                        <p className="flex items-center gap-2 font-semibold text-white">
                            <BadgeCheck className="h-4 w-4 text-emerald-400" /> Cocok untuk kafe lokal yang ingin berkembang
                        </p>
                        <p className="mt-2 text-xs leading-5 text-stone-300">
                            Tampilkan area, harga, fasilitas kerja, dan menu tanpa perlu setup website rumit.
                        </p>
                    </div>
                </figure>
            </div>
        </section>
    );
}
