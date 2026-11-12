import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { useCompanySettings } from './CompanySettingsProvider';
import { useLiveRefresh } from './LiveRefreshProvider';

/**
 * Server-side table state: the browser holds only the current page and all
 * pagination/search/filter/sort is executed by the paginated endpoint.
 *
 * const table = useServerTable('api/sales', {
 *     baseParams: { status: 'COMPLETED' },
 *     paramMap: { payment_methods: 'payment_method' }, // filter key -> API param
 *     defaultSort: 'created_at', defaultDir: 'desc',
 * });
 *
 * Wire straight into DataTable:
 *   <DataTable {...table.tableProps} />
 * Export buttons hit table.exportUrl(format) — handled automatically via
 * tableProps.onExport (opens a server-side streamed download).
 */
export default function useServerTable(endpoint, {
    baseParams = {},
    paramMap = {},
    defaultSort = null,
    defaultDir = 'desc',
    debounceMs = 400,
    defaultPageSize = null,
} = {}) {
    const { defaultPagination, loading: settingsLoading } = useCompanySettings();
    const [rows, setRows] = useState([]);
    const [meta, setMeta] = useState({ current_page: 1, last_page: 1, per_page: defaultPageSize || defaultPagination || 25, total: 0 });
    const [extra, setExtra] = useState({}); // e.g. status_counts returned alongside the paginator
    const [loading, setLoading] = useState(() => settingsLoading && !defaultPageSize);

    const [page, setPage] = useState(1);
    const [pageSize, setPageSize] = useState(defaultPageSize || defaultPagination || 25);
    const userSizedRef = useRef(false);

    // Company default_pagination arrives asynchronously — adopt it when it
    // resolves, unless the user already picked a page size themselves.
    useEffect(() => {
        if (userSizedRef.current || defaultPageSize) return;
        setPageSize((prev) => {
            const next = defaultPagination || 25;
            return prev === next ? prev : next;
        });
    }, [defaultPagination, defaultPageSize]);
    const [sortKey, setSortKey] = useState(defaultSort);
    const [sortDir, setSortDir] = useState(defaultDir);
    const [search, setSearch] = useState('');
    const [debouncedSearch, setDebouncedSearch] = useState('');
    const [filterValues, setFilterValues] = useState({});

    const searchTimer = useRef(null);
    const requestSeq = useRef(0);

    useEffect(() => {
        clearTimeout(searchTimer.current);
        searchTimer.current = setTimeout(() => {
            setDebouncedSearch((prev) => {
                if (prev === search) return prev;
                setPage(1);
                return search;
            });
        }, debounceMs);
        return () => clearTimeout(searchTimer.current);
    }, [search, debounceMs]);

    const params = useMemo(() => {
        const p = { ...baseParams };
        Object.entries(filterValues || {}).forEach(([key, val]) => {
            if (val === undefined || val === null || val === '' || (Array.isArray(val) && val.length === 0)) return;
            const apiKey = paramMap[key] || key;
            p[apiKey] = Array.isArray(val) ? val.join(',') : val;
        });
        if (debouncedSearch) p.search = debouncedSearch;
        if (sortKey) {
            p.sort = sortKey;
            p.dir = sortDir;
        }
        return p;
    }, [baseParams, filterValues, paramMap, debouncedSearch, sortKey, sortDir]);

    // Serialize params so callers can pass fresh object literals (baseParams,
    // paramMap) without re-triggering the fetch on every render.
    const paramsKey = JSON.stringify(params);
    const paramsRef = useRef(params);
    paramsRef.current = params;

    const load = useCallback(async ({ silent = false } = {}) => {
        const seq = ++requestSeq.current;
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(endpoint, {
                params: { ...paramsRef.current, page, per_page: pageSize === 'All' ? 'all' : pageSize },
            });
            if (seq !== requestSeq.current) return; // a newer request superseded this one
            const body = res.data || {};
            const { data, ...rest } = body;
            setRows(Array.isArray(data) ? data : []);
            setMeta({
                current_page: body.current_page || 1,
                last_page: body.last_page || 1,
                per_page: body.per_page || pageSize,
                total: body.total ?? (Array.isArray(data) ? data.length : 0),
            });
            setExtra(rest); // status_counts and any other meta siblings
        } catch (err) {
            // A failed foreground fetch must not leave stale rows under the
            // new footer — clear to an honest empty state so the table
            // matches reality. A failed background live-refresh keeps the
            // rows it has; the next tick retries.
            if (seq === requestSeq.current) {
                if (!silent) {
                    setRows([]);
                    setMeta({ current_page: 1, last_page: 1, per_page: pageSize, total: 0 });
                }
                console.error('Table load failed:', err);
            }
        } finally {
            if (seq === requestSeq.current && !silent) setLoading(false);
        }
    }, [endpoint, page, pageSize]);

    // Initial + param-change fetch. Gated on company settings so the first
    // request already carries the resolved default_pagination instead of
    // fetching at the fallback size and superseding itself. Deferred one
    // macrotask so mount-time filter auto-selects (branch 'all' etc.) land
    // in the same params — the cleanup cancels the pending timer when deps
    // change first, collapsing the mount-time emit + first load into ONE
    // request instead of two sequential ones.
    useEffect(() => {
        if (settingsLoading && !defaultPageSize) return undefined;
        const id = setTimeout(() => { load(); }, 0);
        return () => clearTimeout(id);
    }, [load, paramsKey, settingsLoading, defaultPageSize]);

    // Company live-refresh: silently re-fetch the current page of every
    // server table on the configured interval. No-op when the setting is
    // off or no LiveRefreshProvider is mounted.
    useLiveRefresh(() => load({ silent: true }));

    const onFilterChange = useCallback((values) => {
        setFilterValues(values || {});
        setPage(1);
    }, []);

    const onSortChange = useCallback((key, dir) => {
        setSortKey(key);
        setSortDir(dir);
        setPage(1);
    }, []);

    const handlePageSizeChange = useCallback((size) => {
        userSizedRef.current = true;
        setPageSize(size === 'All' ? 'All' : Number(size));
        setPage(1);
    }, []);

    const exportUrl = useCallback((format) => {
        const qs = new URLSearchParams(
            Object.entries({ ...params, export: format })
                .filter(([, v]) => v !== undefined && v !== null && v !== '')
        );
        return `${endpoint}?${qs.toString()}`;
    }, [endpoint, params]);

    const onExport = useCallback((format) => {
        window.open(exportUrl(format), '_blank');
    }, [exportUrl]);

    return {
        rows, meta, extra, loading,
        page, setPage, pageSize, setPageSize: handlePageSizeChange,
        sortKey, sortDir, onSortChange,
        search, setSearch,
        filterValues, onFilterChange,
        exportUrl, onExport,
        queryParams: params,
        queryKey: paramsKey,
        refresh: load,
        tableProps: {
            serverSide: true,
            data: rows,
            loading,
            serverPage: meta.current_page,
            serverTotal: meta.total,
            onPageChange: setPage,
            onPageSizeChange: handlePageSizeChange,
            pageSize,
            onSortChange,
            sortKey,
            sortDir,
            searchValue: search,
            onSearchChange: setSearch,
            filterValues,
            onFilterChange,
            onExport,
        },
    };
}
