import { useEffect } from 'react';
import { loadGsapScrollTrigger } from '@/utils/gsapScrollTrigger';

export default function SmoothScroll({ children }) {
    useEffect(() => {
        if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return undefined;
        }

        let cancelled = false;
        let lenis = null;
        let gsap = null;
        let tickerCallback = null;
        let idleCallback = null;
        let fallbackTimeout = null;

        const initialize = async () => {
            try {
                const [lenisModule, scrollRuntime] = await Promise.all([
                    import('lenis'),
                    loadGsapScrollTrigger(),
                ]);

                if (cancelled) {
                    return;
                }

                const Lenis = lenisModule.default;
                gsap = scrollRuntime.gsap;
                lenis = new Lenis({
                    duration: 1.2,
                    easing: (time) => Math.min(1, 1.001 - Math.pow(2, -10 * time)),
                    orientation: 'vertical',
                    gestureOrientation: 'vertical',
                    smoothWheel: true,
                    touchMultiplier: 1.5,
                });

                lenis.on('scroll', scrollRuntime.ScrollTrigger.update);
                tickerCallback = (time) => lenis?.raf(time * 1000);
                gsap.ticker.add(tickerCallback);
                gsap.ticker.lagSmoothing(0);
            } catch {
                // Native scrolling remains available if a noncritical animation chunk fails.
            }
        };

        if (typeof window.requestIdleCallback === 'function') {
            idleCallback = window.requestIdleCallback(initialize, { timeout: 1500 });
        } else {
            fallbackTimeout = window.setTimeout(initialize, 250);
        }

        return () => {
            cancelled = true;

            if (idleCallback !== null && typeof window.cancelIdleCallback === 'function') {
                window.cancelIdleCallback(idleCallback);
            }

            if (fallbackTimeout !== null) {
                window.clearTimeout(fallbackTimeout);
            }

            if (tickerCallback && gsap) {
                gsap.ticker.remove(tickerCallback);
            }

            lenis?.destroy();
        };
    }, []);

    return children;
}
