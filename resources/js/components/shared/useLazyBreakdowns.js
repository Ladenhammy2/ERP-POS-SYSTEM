import { useEffect, useRef, useState } from 'react';
import axios from 'axios';

/**
 * Lazily fetch tabbed report breakdowns.
 *
 * Only the active tab hits the server; results are cached per tab key until
 * the filter params change (cache invalidates when buildParams identity
 * changes). Responses arriving after a filter change are discarded.
 *
 * @param {Object<string, string>} endpoints  tab key → API endpoint
 * @param {string} activeTab                  currently visible tab key
 * @param {() => Object} buildParams          useCallback returning query params
 * @param {{ error?: (msg: string) => void }} [toast]
 * @returns {{ data: Object<string, any[]>, rows: any[], loading: boolean }}
 */
export function useLazyBreakdowns(endpoints, activeTab, buildParams, toast) {
    const [data, setData] = useState({});
    const [loadingTabs, setLoadingTabs] = useState({});
    const inflight = useRef(new Set());
    const epoch = useRef(0);

    // Invalidate the cache whenever the filter params change
    useEffect(() => {
        epoch.current += 1;
        inflight.current.clear();
        setData({});
        setLoadingTabs({});
    }, [buildParams]);

    useEffect(() => {
        const e = epoch.current;
        const key = `${activeTab}:${e}`;
        if (!endpoints[activeTab] || data[activeTab] !== undefined || inflight.current.has(key)) return;

        inflight.current.add(key);
        setLoadingTabs((prev) => ({ ...prev, [activeTab]: true }));
        axios.get(endpoints[activeTab], { params: buildParams() })
            .then((res) => {
                if (epoch.current === e) {
                    setData((prev) => ({ ...prev, [activeTab]: res.data.data || [] }));
                }
            })
            .catch(() => {
                if (epoch.current === e) toast?.error?.('Failed to load breakdown data');
            })
            .finally(() => {
                inflight.current.delete(key);
                if (epoch.current === e) {
                    setLoadingTabs((prev) => ({ ...prev, [activeTab]: false }));
                }
            });
    }, [activeTab, data, endpoints, buildParams, toast]);

    return {
        data,
        rows: data[activeTab] || [],
        loading: data[activeTab] === undefined || !!loadingTabs[activeTab],
    };
}
