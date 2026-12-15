import { useEffect, useState } from 'react';
import { Head } from '@inertiajs/react';
import { LazyMotion } from 'framer-motion';
import Navbar from '@/Components/Navbar';
import Hero from '@/Components/Hero';
import Ranking from '@/Components/Ranking';
import DeferredMapSection from '@/Components/DeferredMapSection';
import Featured from '@/Components/Featured';
import OwnerCta from '@/Components/OwnerCta';
import Footer from '@/Components/Footer';
import SmoothScroll from '@/Components/SmoothScroll';
import PromotionalPlacements from '@/Components/PromotionalPlacements';

const loadMotionFeatures = () => import('@/utils/framerMotionFeatures').catch(() => ({ renderer: undefined }));

export default function Welcome({ homeData = {} }) {
    const [selectedIntent, setSelectedIntent] = useState(null);
    const [externalSearch, setExternalSearch] = useState(() => typeof window === 'undefined'
        ? ''
        : new URLSearchParams(window.location.search).get('q') || '');
    const [externalOrigin, setExternalOrigin] = useState(null);
    const [externalSelectedId, setExternalSelectedId] = useState(null);
    const [externalSelectedCafe, setExternalSelectedCafe] = useState(null);
    const [externalFilters, setExternalFilters] = useState(() => {
        if (typeof window === 'undefined') return ['wifi', 'coworking'];
        const params = new URLSearchParams(window.location.search);
        return params.has('filters')
            ? (params.get('filters') || '').split(',').filter((filter) => ['coworking', 'wifi', 'long_table', 'mushola', 'smoking'].includes(filter))
            : ['wifi', 'coworking'];
    });

    useEffect(() => {
        const syncFromHistory = () => {
            const params = new URLSearchParams(window.location.search);
            setExternalSearch(params.get('q') || '');
            setExternalFilters(params.has('filters')
                ? (params.get('filters') || '').split(',').filter((filter) => [
                    'coworking', 'wifi', 'long_table', 'mushola', 'smoking',
                ].includes(filter))
                : ['wifi', 'coworking']);
        };

        window.addEventListener('popstate', syncFromHistory);
        return () => window.removeEventListener('popstate', syncFromHistory);
    }, []);

    const handleHeroSearch = (query) => {
        setExternalSearch(query);
        const url = new URL(window.location.href);
        if (query) url.searchParams.set('q', query);
        else url.searchParams.delete('q');
        window.history.pushState({}, '', url);
        const mapEl = document.getElementById('maps');
        if (mapEl) {
            mapEl.scrollIntoView({ behavior: 'smooth' });
        }
    };

    const handleHeroSelectCafe = (cafe) => {
        setExternalSelectedId(cafe?.id ?? null);
        setExternalSelectedCafe(cafe ?? null);
        const mapEl = document.getElementById('maps');
        if (mapEl) {
            mapEl.scrollIntoView({ behavior: 'smooth' });
        }
    };

    const handleHeroLocationFound = (loc) => {
        setExternalOrigin(loc);
        const mapEl = document.getElementById('maps');
        if (mapEl) {
            mapEl.scrollIntoView({ behavior: 'smooth' });
        }
    };

    const handleHeroFilterChange = (filters) => {
        setExternalFilters(filters);
        const url = new URL(window.location.href);
        url.searchParams.set('filters', filters.join(','));
        window.history.replaceState({}, '', url);
    };

    return (
        <LazyMotion features={loadMotionFeatures}>
            <SmoothScroll>
                <Head title="Beranda" />
                <div className="min-h-screen bg-[radial-gradient(circle_at_top,rgba(180,83,9,0.10),transparent_34%),linear-gradient(180deg,#fafaf9_0%,#ffffff_18%,#f5f5f4_100%)] font-sans text-stone-800 antialiased dark:bg-stone-950 dark:text-stone-100 dark:bg-[radial-gradient(circle_at_top,rgba(180,83,9,0.18),transparent_40%),linear-gradient(180deg,#141210_0%,#1c1917_40%,#0c0a09_100%)]">
                <Navbar />
                <main>
                    <Hero
                        externalSearch={externalSearch}
                        selectedIntent={selectedIntent}
                        onIntentChange={setSelectedIntent}
                        stats={homeData.stats}
                        onSearch={handleHeroSearch}
                        onSelectCafe={handleHeroSelectCafe}
                        onLocationFound={handleHeroLocationFound}
                        onFilterChange={handleHeroFilterChange}
                        externalFilters={externalFilters}
                    />
                    <Ranking selectedIntent={selectedIntent} cafes={homeData.cafes} />
                    <PromotionalPlacements placements={homeData.promotionalPlacements || []} />
                    <DeferredMapSection componentProps={{
                        externalSearch,
                        externalOrigin,
                        externalSelectedId,
                        externalSelectedCafe,
                        externalFilters,
                    }} />
                    <Featured
                        featured={homeData.featured}
                        cafes={homeData.featuredCafes}
                        favoriteCafeIds={homeData.favoriteCafeIds}
                        onSelectCafe={handleHeroSelectCafe}
                    />
                    <OwnerCta />
                </main>
                <Footer />
                </div>
            </SmoothScroll>
        </LazyMotion>
    );
}
