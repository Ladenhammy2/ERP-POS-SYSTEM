import React, { createContext, useContext, useEffect, useRef, useState } from 'react';
import { useCompanySettings } from './CompanySettingsProvider';

/**
 * Company-scoped live refresh.
 *
 * Reads `page_live_refresh_seconds` from the current company (0/null = off)
 * and ticks on that cadence. Each tick:
 *   - bumps the LiveRefreshContext value (consumed by useLiveRefresh /
 *     useLiveRefreshTick), and
 *   - dispatches a window 'app:live-refresh' event for non-hook consumers.
 *
 * useServerTable subscribes internally, so every DataTable page refetches
 * silently in place — pages, filters, search and sort are preserved and
 * form input is never touched. Ticks are skipped while the tab is hidden.
 *
 * Mounted inside CompanySettingsProvider in app.jsx, wrapping both the
 * Dashboard and the EmployeePortal shells.
 */
const LiveRefreshContext = createContext(0);

export function LiveRefreshProvider({ children }) {
    const { liveRefreshSeconds } = useCompanySettings();
    const [tick, setTick] = useState(0);

    useEffect(() => {
        const seconds = Number(liveRefreshSeconds) || 0;
        if (seconds <= 0) return undefined;

        const id = setInterval(() => {
            if (document.hidden) return;
            setTick((t) => t + 1);
            window.dispatchEvent(new CustomEvent('app:live-refresh'));
        }, seconds * 1000);

        return () => clearInterval(id);
    }, [liveRefreshSeconds]);

    return (
        <LiveRefreshContext.Provider value={tick}>
            {children}
        </LiveRefreshContext.Provider>
    );
}

/** Current tick counter — 0 when refresh is off or no provider is mounted. */
export function useLiveRefreshTick() {
    return useContext(LiveRefreshContext);
}

/**
 * Run `callback` on every live-refresh tick. The callback is held in a ref,
 * so callers may pass a fresh closure each render without resubscribing.
 * Never fires on mount — a component's own initial fetch is its concern.
 */
export function useLiveRefresh(callback) {
    const tick = useLiveRefreshTick();
    const callbackRef = useRef(callback);
    callbackRef.current = callback;
    const lastTickRef = useRef(tick);

    useEffect(() => {
        if (tick === lastTickRef.current) return;
        lastTickRef.current = tick;
        callbackRef.current?.();
    }, [tick]);
}
