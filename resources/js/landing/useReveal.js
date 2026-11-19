import { useEffect, useRef } from 'react';

/**
 * Scroll-reveal for the landing page — fail-safe by construction.
 *
 * `.reveal` elements are VISIBLE without JS. The observer "arms" only
 * elements below the fold (`reveal-armed` → hidden via CSS), then adds
 * `reveal-in` on intersection. A passive scroll listener performs the
 * same viewport check, so even if IntersectionObserver silently drops
 * an element, scrolling still reveals it — content can never be
 * stranded invisible on screen.
 *
 * A MutationObserver re-runs attach() so async content (pricing cards
 * arriving after fetch) animates too. Stagger via inline
 * `style={{ '--reveal-delay': '120ms' }}`.
 */
export function useRevealGroup() {
    const root = useRef(null);

    useEffect(() => {
        const el = root.current;
        if (!el || !('IntersectionObserver' in window)) return undefined;

        const io = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.isIntersecting) {
                    entry.target.classList.add('reveal-in');
                    io.unobserve(entry.target);
                }
            });
        }, { threshold: 0.15, rootMargin: '0px 0px -40px 0px' });

        const inView = (node) => {
            const r = node.getBoundingClientRect();
            return r.top < window.innerHeight - 40 && r.bottom > 0;
        };

        const show = (node) => {
            node.classList.add('reveal-in');
            io.unobserve(node);
        };

        const attach = () => {
            el.querySelectorAll('.reveal:not(.reveal-in):not(.reveal-armed)').forEach((node) => {
                if (inView(node)) show(node);
                else {
                    node.classList.add('reveal-armed');
                    io.observe(node);
                }
            });
        };
        attach();

        // IO-independent fallback — a scroll pass reveals whatever is
        // armed and now on screen. Capture phase: scroll doesn't bubble,
        // so a plain window listener misses inner scroll containers like
        // the feature-detail overlay's own overflow-y-auto scroller.
        const sweep = () => {
            el.querySelectorAll('.reveal-armed:not(.reveal-in)').forEach((node) => {
                if (inView(node)) show(node);
            });
        };
        window.addEventListener('scroll', sweep, { passive: true, capture: true });
        window.addEventListener('resize', sweep, { passive: true });

        const mo = new MutationObserver(attach);
        mo.observe(el, { childList: true, subtree: true });

        return () => {
            io.disconnect();
            mo.disconnect();
            window.removeEventListener('scroll', sweep, { capture: true });
            window.removeEventListener('resize', sweep);
        };
    }, []);

    return root;
}
