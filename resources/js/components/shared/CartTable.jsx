import React, { useState, useRef, useCallback, useEffect } from 'react';
import axios from 'axios';
import { Search, Plus, Trash2, X, Package, Ban } from 'lucide-react';
import DeleteConfirmation from './DeleteConfirmation';
import { useT } from './LocaleProvider';

const defaultInputCls = 'w-full px-2.5 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';

// ─── Shared request cache ─────────────────────────────────────────────
// Multiple CartTable instances on the same page share the same
// search results, so only one API call is made per search term.
const searchCache = new Map();   // key: search term → { data, ts }
const CACHE_TTL = 30_000;        // 30 seconds
const pendingRequests = new Map();

function invalidateProductCache() {
    searchCache.clear();
}

async function fetchProducts(search, endpoint, extraParams) {
    // Include extraParams (e.g. branch_id) in the cache key — stock and batch
    // data differ per branch, so a branch change must not reuse stale rows.
    const paramsKey = Object.keys(extraParams || {})
        .filter((k) => extraParams[k] !== undefined && extraParams[k] !== null && extraParams[k] !== '')
        .sort()
        .map((k) => `${k}=${extraParams[k]}`)
        .join('&');
    const key = `${endpoint}:${search || ''}:${paramsKey}`;
    const cached = searchCache.get(key);
    if (cached && Date.now() - cached.ts < CACHE_TTL) {
        return cached.data;
    }
    if (pendingRequests.has(key)) {
        return pendingRequests.get(key);
    }
    const promise = axios.get(endpoint, {
        params: { search: search || undefined, ...extraParams },
    }).then((res) => {
        const data = res.data.data || res.data || [];
        const results = Array.isArray(data) ? data : [];
        searchCache.set(key, { data: results, ts: Date.now() });
        pendingRequests.delete(key);
        return results;
    }).catch(() => {
        pendingRequests.delete(key);
        return [];
    });
    pendingRequests.set(key, promise);
    return promise;
}

// ─── Virtualized list ─────────────────────────────────────────────────
const ITEM_HEIGHT = 44;
const MAX_VISIBLE = 7;
const DROPDOWN_HEIGHT = ITEM_HEIGHT * MAX_VISIBLE;

function VirtualizedProductList({ items, onSelect, resultLabel, resultSublabel, isItemDisabled }) {
    const [scrollTop, setScrollTop] = useState(0);
    const [highlightIndex, setHighlightIndex] = useState(-1);
    const containerRef = useRef(null);

    const totalHeight = items.length * ITEM_HEIGHT;
    const startIndex = Math.max(0, Math.floor(scrollTop / ITEM_HEIGHT) - 2);
    const endIndex = Math.min(items.length, startIndex + Math.ceil(DROPDOWN_HEIGHT / ITEM_HEIGHT) + 4);
    const visibleItems = items.slice(startIndex, endIndex);
    const offsetY = startIndex * ITEM_HEIGHT;

    const disabledSet = useRef(new Set());
    disabledSet.current = new Set(
        items.map((item, idx) => isItemDisabled?.(item) ? idx : -1).filter((i) => i >= 0)
    );

    const isDisabled = useCallback((idx) => disabledSet.current.has(idx), []);

    // Keyboard navigation — skip disabled items
    useEffect(() => {
        const handleKey = (e) => {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                setHighlightIndex((prev) => {
                    let next = prev + 1;
                    while (next < items.length && isDisabled(next)) next++;
                    return Math.min(next, items.length - 1);
                });
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                setHighlightIndex((prev) => {
                    let next = prev - 1;
                    while (next >= 0 && isDisabled(next)) next--;
                    return Math.max(next, 0);
                });
            } else if (e.key === 'Enter' && highlightIndex >= 0 && items[highlightIndex] && !isDisabled(highlightIndex)) {
                e.preventDefault();
                onSelect(items[highlightIndex]);
            }
        };
        return () => {};
    }, [items, highlightIndex, onSelect, isDisabled]);

    // Scroll highlighted item into view
    useEffect(() => {
        if (highlightIndex < 0 || !containerRef.current) return;
        const targetTop = highlightIndex * ITEM_HEIGHT;
        const currentScroll = containerRef.current.scrollTop;
        if (targetTop < currentScroll) {
            containerRef.current.scrollTop = targetTop;
        } else if (targetTop + ITEM_HEIGHT > currentScroll + DROPDOWN_HEIGHT) {
            containerRef.current.scrollTop = targetTop + ITEM_HEIGHT - DROPDOWN_HEIGHT;
        }
    }, [highlightIndex]);

    return (
        <div
            ref={containerRef}
            onScroll={(e) => setScrollTop(e.currentTarget.scrollTop)}
            onMouseLeave={() => setHighlightIndex(-1)}
            style={{ maxHeight: DROPDOWN_HEIGHT, overflowY: 'auto' }}
        >
            <div style={{ height: totalHeight, position: 'relative' }}>
                <div style={{ transform: `translateY(${offsetY}px)` }}>
                    {visibleItems.map((product, i) => {
                        const realIndex = startIndex + i;
                        const disabled = isDisabled(realIndex);
                        return (
                            <button
                                key={product.id}
                                type="button"
                                disabled={disabled}
                                onClick={() => !disabled && onSelect(product)}
                                onMouseEnter={() => !disabled && setHighlightIndex(realIndex)}
                                style={{ height: ITEM_HEIGHT }}
                                className={`w-full text-left px-4 flex items-center justify-between gap-2 text-sm transition ${
                                    disabled
                                        ? 'text-slate-400 dark:text-slate-600 cursor-not-allowed bg-slate-50/50 dark:bg-slate-800/30'
                                        : highlightIndex === realIndex
                                            ? 'bg-indigo-50 dark:bg-indigo-900/30 text-indigo-700 dark:text-indigo-300'
                                            : 'text-slate-700 dark:text-slate-200 hover:bg-slate-50 dark:hover:bg-slate-700/50'
                                }`}
                            >
                                <div className="flex items-center gap-2 min-w-0 flex-1">
                                    <Package className={`w-4 h-4 flex-shrink-0 ${disabled ? 'text-slate-300 dark:text-slate-700' : 'text-slate-400'}`} />
                                    <div className="flex flex-col min-w-0">
                                        <span className={`font-medium truncate ${disabled ? 'line-through opacity-60' : ''}`}>
                                            {resultLabel(product)}
                                        </span>
                                        {resultSublabel(product) && (
                                            <span className="text-xs text-slate-400 truncate">{resultSublabel(product)}</span>
                                        )}
                                    </div>
                                </div>
                                {disabled ? (
                                    <span className="inline-flex items-center gap-1 text-xs font-medium text-red-400 dark:text-red-600 flex-shrink-0">
                                        <Ban className="w-3.5 h-3.5" />
                                        Out of stock
                                    </span>
                                ) : (
                                    <Plus className="w-4 h-4 text-indigo-500 flex-shrink-0" />
                                )}
                            </button>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}

// ─── Main CartTable component ─────────────────────────────────────────
/**
 * Reusable CartTable component — search products, select to insert into a cart table.
 *
 * Props:
 *  - columns: Array of { key, label, className?, render?(row, updateRow, idx), width? }
 *  - rows: Array of row objects (controlled state)
 *  - onRowsChange: (newRows) => void
 *  - searchEndpoint: API URL for searching products (default: 'api/products/search')
 *  - searchParams: Extra query params for search (default: { limit: 30 })
 *  - searchPlaceholder: string
 *  - resultLabel: (product) => string  — main label in dropdown
 *  - resultSublabel: (product) => string — secondary text in dropdown
 *  - onProductSelect: (product) => newRowObject  — called when a product is clicked; must return a row object
 *  - allowDuplicates: boolean (default: true)
 *  - minRows: number (default: 1) — prevent removing below this count
 *  - inputCls: string — override the default input class
 *  - title: string — optional fieldset legend
 *  - titleIcon: Lucide icon component
 *  - isItemDisabled: (product) => boolean — when true, item is shown but
 *        rendered inactive and cannot be selected (e.g. out-of-stock items
 *        on the sales page). Quotations should omit this prop (or have it
 *        always return false) to allow all products.
 */
export default function CartTable({
    columns = [],
    rows = [],
    onRowsChange,
    searchEndpoint = 'api/products/search',
    searchParams = { limit: 30 },
    searchPlaceholder = 'Search product by name, SKU, or barcode...',
    resultLabel = (p) => p.name || p.label || `#${p.id}`,
    resultSublabel = (p) => p.sku || p.code || '',
    onProductSelect,
    allowDuplicates = true,
    mergeDuplicates = true,
    quantityField = 'quantity',
    minRows = 1,
    inputCls = defaultInputCls,
    title,
    titleIcon: TitleIcon,
    hideSearch = false,
    hideRemove = false,
    isItemDisabled,
}) {
    const t = useT();
    const [searchQuery, setSearchQuery] = useState('');
    const [searchResults, setSearchResults] = useState([]);
    const [searching, setSearching] = useState(false);
    const [showResults, setShowResults] = useState(false);
    const [selecting, setSelecting] = useState(false);
    const [pendingRemoveIndex, setPendingRemoveIndex] = useState(null);
    const searchTimeoutRef = useRef(null);
    const containerRef = useRef(null);

    const updateRow = useCallback((idx, field, value) => {
        onRowsChange((prev) => prev.map((r, i) => {
            if (i !== idx) return r;
            return { ...r, [field]: value };
        }));
    }, [onRowsChange]);

    const requestRemoveRow = useCallback((idx) => {
        if (rows.length <= minRows) return;
        setPendingRemoveIndex(idx);
    }, [rows.length, minRows]);

    const cancelRemoveRow = useCallback(() => {
        setPendingRemoveIndex(null);
    }, []);

    const confirmRemoveRow = useCallback(() => {
        if (pendingRemoveIndex === null) return;
        onRowsChange((prev) => prev.length > minRows ? prev.filter((_, i) => i !== pendingRemoveIndex) : prev);
        setPendingRemoveIndex(null);
    }, [onRowsChange, pendingRemoveIndex, minRows]);

    const handleSelectProduct = useCallback(async (product) => {
        const existingIdx = rows.findIndex((r) => r.product_id === product.id);
        if (existingIdx !== -1) {
            if (!allowDuplicates) return;
            if (mergeDuplicates) {
                onRowsChange((prev) => prev.map((r, i) => {
                    if (i !== existingIdx) return r;
                    const currentQty = parseFloat(r[quantityField]) || 0;
                    return { ...r, [quantityField]: String(currentQty + 1) };
                }));
                setSearchQuery('');
                setSearchResults([]);
                setShowResults(false);
                return;
            }
        }
        setSelecting(true);
        try {
            const newRow = onProductSelect ? await onProductSelect(product) : { ...product };
            if (newRow) {
                onRowsChange((prev) => [...prev, newRow]);
            }
        } finally {
            setSelecting(false);
            setSearchQuery('');
            setSearchResults([]);
            setShowResults(false);
        }
    }, [allowDuplicates, mergeDuplicates, quantityField, rows, onProductSelect, onRowsChange]);

    // Keep a ref to the latest select handler so the search callback
    // can auto-select without stale closure issues.
    const selectProductRef = useRef(handleSelectProduct);
    useEffect(() => { selectProductRef.current = handleSelectProduct; }, [handleSelectProduct]);

    // Debounced server search with shared cache
    const handleSearch = useCallback((query) => {
        if (searchTimeoutRef.current) clearTimeout(searchTimeoutRef.current);
        if (!query) {
            // Empty search — load initial results
            searchTimeoutRef.current = setTimeout(async () => {
                setSearching(true);
                try {
                    const data = await fetchProducts('', searchEndpoint, searchParams);
                    setSearchResults(data);
                    setShowResults(true);
                } finally {
                    setSearching(false);
                }
            }, 200);
            return;
        }
        searchTimeoutRef.current = setTimeout(async () => {
            setSearching(true);
            try {
                const data = await fetchProducts(query, searchEndpoint, searchParams);
                // Auto-add to cart when exactly one product matches AND it is not disabled.
                if (data.length === 1 && !isItemDisabled?.(data[0])) {
                    selectProductRef.current(data[0]);
                    return;
                }
                setSearchResults(data);
                setShowResults(true);
            } finally {
                setSearching(false);
            }
        }, 250);
    }, [searchEndpoint, searchParams, isItemDisabled]);

    // Load initial results when search is focused
    const handleFocus = useCallback(() => {
        if (searchResults.length > 0 && !searchQuery) {
            setShowResults(true);
            return;
        }
        if (!searchQuery) {
            setSearching(true);
            fetchProducts('', searchEndpoint, searchParams).then((data) => {
                setSearchResults(data);
                setShowResults(true);
                setSearching(false);
            });
        } else {
            setShowResults(true);
        }
    }, [searchQuery, searchResults, searchEndpoint, searchParams]);

    // Drop stale results when the search params change (e.g. a different
    // branch → different stock/batch data), so reopening the dropdown
    // fetches fresh rows instead of showing the old branch's data.
    const searchParamsKey = JSON.stringify(searchParams);
    useEffect(() => {
        setSearchResults([]);
        setShowResults(false);
    }, [searchParamsKey]);

    // Close dropdown on outside click
    useEffect(() => {
        const handleClickOutside = (e) => {
            if (containerRef.current && !containerRef.current.contains(e.target)) {
                setShowResults(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    // Cleanup debounce on unmount
    useEffect(() => {
        return () => { if (searchTimeoutRef.current) clearTimeout(searchTimeoutRef.current); };
    }, []);

    useEffect(() => {
        if (pendingRemoveIndex !== null && pendingRemoveIndex >= rows.length) {
            setPendingRemoveIndex(null);
        }
    }, [pendingRemoveIndex, rows.length]);

    const pendingRemoveRow = pendingRemoveIndex !== null ? rows[pendingRemoveIndex] : null;
    const pendingRemoveLabel = pendingRemoveRow?.product_name
        || pendingRemoveRow?.product?.name
        || pendingRemoveRow?.name
        || pendingRemoveRow?.product_sku
        || pendingRemoveRow?.sku
        || (pendingRemoveIndex !== null ? `line ${pendingRemoveIndex + 1}` : 'this line item');

    return (
        <>
        <fieldset className="border border-slate-300 dark:border-slate-700 rounded-lg p-4 bg-slate-50/50 dark:bg-slate-800/30">
            {title && (
                <legend className="px-2 text-sm font-semibold text-indigo-600 dark:text-indigo-400 flex items-center gap-1.5">
                    {TitleIcon && <TitleIcon className="w-4 h-4" />}
                    {title}
                </legend>
            )}

            {/* Search Bar */}
            {!hideSearch && (
            <div className="relative mt-2 mb-3" ref={containerRef}>
                <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                <input
                    type="text"
                    value={searchQuery}
                    onChange={(e) => {
                        setSearchQuery(e.target.value);
                        handleSearch(e.target.value);
                    }}
                    onFocus={handleFocus}
                    placeholder={t(searchPlaceholder)}
                    className="w-full pl-9 pr-9 py-2.5 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                />
                {searching || selecting ? (
                    <div className="absolute right-3 top-1/2 -translate-y-1/2">
                        <div className="w-4 h-4 border-2 border-indigo-500 border-t-transparent rounded-full animate-spin" />
                    </div>
                ) : searchQuery ? (
                    <button
                        type="button"
                        onClick={() => { setSearchQuery(''); setSearchResults([]); setShowResults(false); }}
                        className="absolute right-3 top-1/2 -translate-y-1/2 text-slate-400 hover:text-slate-600"
                    >
                        <X className="w-4 h-4" />
                    </button>
                ) : null}
                {showResults && searchResults.length > 0 && (
                    <div className="absolute z-30 left-0 right-0 mt-1 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg shadow-xl">
                        <VirtualizedProductList
                            items={searchResults}
                            onSelect={handleSelectProduct}
                            resultLabel={resultLabel}
                            resultSublabel={resultSublabel}
                            isItemDisabled={isItemDisabled}
                        />
                        <div className="px-3 py-1.5 border-t border-slate-100 dark:border-slate-700 text-[11px] text-slate-400">
                            {searchResults.length} result{searchResults.length !== 1 ? 's' : ''}{searchQuery ? ` for "${searchQuery}"` : ''}
                        </div>
                    </div>
                )}
                {showResults && !searching && searchResults.length === 0 && (
                    <div className="absolute z-30 left-0 right-0 mt-1 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg shadow-xl py-6 text-center">
                        <span className="text-sm text-slate-400">
                            {searchQuery ? t('No products found for "{query}"', { query: searchQuery }) : t('No products available.')}
                        </span>
                    </div>
                )}
            </div>
            )}

            {/* Cart — mobile card list (below md): each row is a card,
                fields render as labeled full-width controls. */}
            {rows.length === 0 ? (
                <div className="px-4 py-8 text-center text-slate-400 text-sm md:hidden">
                    {t('No items in cart. Search and select a product above to add it.')}
                </div>
            ) : (
                <div className="space-y-3 md:hidden">
                    {rows.map((row, idx) => {
                        const [headerCol, ...fieldCols] = columns;
                        return (
                            <div key={idx} className="rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-900 p-3">
                                <div className="flex items-start justify-between gap-2">
                                    <div className="min-w-0 flex-1">
                                        {headerCol && (headerCol.render
                                            ? headerCol.render(row, (field, value) => updateRow(idx, field, value), idx, inputCls)
                                            : row[headerCol.key])}
                                    </div>
                                    {!hideRemove && (
                                        <button
                                            type="button"
                                            onClick={() => requestRemoveRow(idx)}
                                            disabled={rows.length <= minRows}
                                            className="p-1.5 -m-1 text-red-400 hover:text-red-600 disabled:opacity-30 disabled:cursor-not-allowed flex-shrink-0"
                                        >
                                            <Trash2 className="w-4 h-4" />
                                        </button>
                                    )}
                                </div>
                                <div className="mt-3 grid grid-cols-2 gap-x-2 gap-y-3">
                                    {fieldCols.map((col) => (
                                        <div key={col.key} className={col.mobileSpan === 2 || parseInt(col.width) >= 120 ? 'col-span-2' : ''}>
                                            <span className="block text-[10px] font-medium uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-1">
                                                {t(col.label)}
                                            </span>
                                            <div className="[&_input]:!w-full [&_select]:!w-full">
                                                {col.render
                                                    ? col.render(row, (field, value) => updateRow(idx, field, value), idx, inputCls)
                                                    : row[col.key]}
                                            </div>
                                        </div>
                                    ))}
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}

            {/* Cart Table — desktop */}
            <div className="hidden md:block overflow-x-auto">
                <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                    <thead className="bg-slate-50 dark:bg-slate-800/50">
                        <tr>
                            <th className="px-2 py-2 text-center font-medium text-slate-500 dark:text-slate-400 w-8">#</th>
                            {columns.map((col) => (
                                <th
                                    key={col.key}
                                    className={`px-2 py-2 font-medium text-slate-500 dark:text-slate-400 ${col.className || ''}`}
                                    style={col.width ? { width: col.width } : undefined}
                                >
                                    {t(col.label)}
                                </th>
                            ))}
                            {!hideRemove && <th className="px-2 py-2 text-center font-medium text-slate-500 dark:text-slate-400 w-10"></th>}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                        {rows.length === 0 ? (
                            <tr>
                                <td colSpan={columns.length + 2} className="px-4 py-8 text-center text-slate-400 text-sm">
                                    {t('No items in cart. Search and select a product above to add it.')}
                                </td>
                            </tr>
                        ) : (
                            rows.map((row, idx) => (
                                <tr key={idx} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                    <td className="px-2 py-2 text-center text-slate-400 text-xs">{idx + 1}</td>
                                    {columns.map((col) => (
                                        <td key={col.key} className={`px-2 py-2 ${col.cellClassName || ''}`}>
                                            {col.render
                                                ? col.render(row, (field, value) => updateRow(idx, field, value), idx, inputCls)
                                                : row[col.key]}
                                        </td>
                                    ))}
                                    {!hideRemove && <td className="px-2 py-2 text-center">
                                        <button
                                            type="button"
                                            onClick={() => requestRemoveRow(idx)}
                                            disabled={rows.length <= minRows}
                                            className="text-red-400 hover:text-red-600 disabled:opacity-30 disabled:cursor-not-allowed"
                                        >
                                            <Trash2 className="w-4 h-4" />
                                        </button>
                                    </td>}
                                </tr>
                            ))
                        )}
                    </tbody>
                </table>
            </div>
        </fieldset>
        <DeleteConfirmation
            isOpen={pendingRemoveIndex !== null && !!pendingRemoveRow}
            title={t('Remove line item?')}
            message={t('Are you sure you want to remove {item} from the cart?', { item: pendingRemoveLabel })}
            confirmText={t('Remove')}
            cancelText={t('Cancel')}
            onConfirm={confirmRemoveRow}
            onCancel={cancelRemoveRow}
        />
        </>
    );
}
