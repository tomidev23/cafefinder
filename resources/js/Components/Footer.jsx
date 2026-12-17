import { Link } from '@inertiajs/react';

const spotLinks = [
    { label: 'Peringkat Kafe', href: '#peringkat' },
    { label: 'Peta Interaktif', href: '#maps' },
    { label: 'Kafe Unggulan', href: '#promosi' },
    { label: 'Pesan Online', href: '/dashboard/visitor?tab=orders' },
];

const partnerLinks = [
    { label: 'Paket promosi', href: '/pricing' },
    { label: 'Daftarkan gerai', href: '/register?role=owner' },
    { label: 'Masuk portal pemilik', href: '/login?role=owner' },
];

export default function Footer() {
    return (
        <footer id="komunitas" className="cf-public-footer mt-10 border-t">
            <div className="w-full px-4 py-12 sm:px-6 lg:px-10">
                <div className="grid gap-8 md:grid-cols-4">
                    <div>
                        <Link href="/" className="cf-focus-visible inline-flex min-h-11 items-center rounded-lg">
                            <img src="/img/logo/nobg1.svg" alt="CafeFinder" className="h-12 w-auto max-w-44" />
                        </Link>
                        <p className="mt-3 max-w-xs text-sm leading-6 text-stone-500 dark:text-stone-400">
                            Direktori kafe lokal yang fokus ke rasa, suasana, WiFi, dan keputusan datang yang lebih cepat.
                        </p>
                    </div>

                    <div>
                        <h4 className="font-semibold text-stone-950 dark:text-stone-100">Spot populer</h4>
                        <ul className="mt-3 space-y-2 text-sm text-stone-500 dark:text-stone-400">
                            {spotLinks.map((item) => (
                                <li key={item.label}>
                                    <a href={item.href} className="cf-focus-visible inline-flex min-h-11 items-center rounded px-1 transition hover:text-amber-900 dark:hover:text-amber-400">
                                        {item.label}
                                    </a>
                                </li>
                            ))}
                        </ul>
                    </div>

                    <div>
                        <h4 className="font-semibold text-stone-950 dark:text-stone-100">Untuk Mitra</h4>
                        <ul className="mt-3 space-y-2 text-sm text-stone-500 dark:text-stone-400">
                            {partnerLinks.map((item) => (
                                <li key={item.label}>
                                    <Link href={item.href} className="cf-focus-visible inline-flex min-h-11 items-center rounded px-1 transition hover:text-amber-900 dark:hover:text-amber-400">
                                        {item.label}
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </div>

                    <div>
                        <h4 className="font-semibold text-stone-950 dark:text-stone-100">Kebijakan</h4>
                        <ul className="mt-3 space-y-2 text-sm text-stone-500 dark:text-stone-400">
                            <li className="flex min-h-11 flex-col justify-center px-1">
                                <span>Kebijakan privasi</span>
                                <span className="text-xs text-stone-600 dark:text-stone-400">Dokumen belum tersedia</span>
                            </li>
                            <li className="flex min-h-11 flex-col justify-center px-1">
                                <span>Syarat dan ketentuan</span>
                                <span className="text-xs text-stone-600 dark:text-stone-400">Dokumen belum tersedia</span>
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
            <p className="border-t border-stone-200 py-5 text-center text-xs text-stone-500 dark:border-stone-800 dark:text-stone-400">
                © {new Date().getFullYear()} CafeFinder. Platform discovery kafe lokal, kopi spesialti, dan pengalaman nongkrong yang lebih jelas.
            </p>
        </footer>
    );
}
