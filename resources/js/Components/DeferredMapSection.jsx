import { useEffect, useRef, useState } from 'react';
import LazyComponent from '@/Components/LazyComponent';

const loadMapSection = () => import('@/Components/MapSection');

function MapSectionFallback() {
    return (
        <div role="status" aria-live="polite" className="flex min-h-[64rem] items-center justify-center bg-stone-50 px-6 dark:bg-stone-950">
            <div className="w-full max-w-2xl animate-pulse rounded-3xl border border-stone-200 bg-white/80 p-8 text-center dark:border-stone-800 dark:bg-stone-900/80">
                <div className="mx-auto h-5 w-48 rounded bg-stone-200 dark:bg-stone-700" />
                <p className="mt-4 text-sm text-stone-600 dark:text-stone-300">Menyiapkan peta dan data area…</p>
            </div>
        </div>
    );
}

export default function DeferredMapSection({ componentProps = {} }) {
    const sectionRef = useRef(null);
    const [shouldLoad, setShouldLoad] = useState(false);

    useEffect(() => {
        const section = sectionRef.current;

        if (!section) {
            return undefined;
        }

        if (typeof IntersectionObserver !== 'function') {
            setShouldLoad(true);

            return undefined;
        }

        const observer = new IntersectionObserver((entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                setShouldLoad(true);
                observer.disconnect();
            }
        }, { rootMargin: '700px 0px' });

        observer.observe(section);

        return () => observer.disconnect();
    }, []);

    return (
        <div id="maps" ref={sectionRef} className="min-h-[64rem]">
            {shouldLoad ? (
                <LazyComponent
                    load={loadMapSection}
                    componentProps={componentProps}
                    loadingFallback={<MapSectionFallback />}
                    errorMessage="Peta lengkap belum dapat dimuat. Periksa koneksi lalu coba lagi."
                />
            ) : (
                <MapSectionFallback />
            )}
        </div>
    );
}
