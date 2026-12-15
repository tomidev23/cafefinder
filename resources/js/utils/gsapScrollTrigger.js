let scrollTriggerRuntime;

export function loadGsapScrollTrigger() {
    if (!scrollTriggerRuntime) {
        scrollTriggerRuntime = Promise.all([
            import('gsap'),
            import('gsap/ScrollTrigger'),
        ])
            .then(([gsapModule, scrollTriggerModule]) => {
                const gsap = gsapModule.gsap || gsapModule.default;
                const ScrollTrigger = scrollTriggerModule.ScrollTrigger || scrollTriggerModule.default;

                gsap.registerPlugin(ScrollTrigger);

                return { gsap, ScrollTrigger };
            })
            .catch((error) => {
                scrollTriggerRuntime = null;
                throw error;
            });
    }

    return scrollTriggerRuntime;
}
