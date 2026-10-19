import { useEffect, useState } from 'react';

/**
 * Track a CSS media query reactively. SSR/initial-render safe (defaults to
 * false until mounted). Usage: const isMobile = useMediaQuery('(max-width: 767px)');
 */
export function useMediaQuery(query) {
    const [matches, setMatches] = useState(() => {
        if (typeof window === 'undefined' || !window.matchMedia) return false;
        return window.matchMedia(query).matches;
    });

    useEffect(() => {
        if (!window.matchMedia) return;
        const mql = window.matchMedia(query);
        const onChange = (e) => setMatches(e.matches);
        setMatches(mql.matches);
        mql.addEventListener('change', onChange);
        return () => mql.removeEventListener('change', onChange);
    }, [query]);

    return matches;
}

export default useMediaQuery;
