import React, { useState, useEffect, useLayoutEffect, useRef, useCallback } from 'react';
import axios from 'axios';
import { Search, X, ChevronDown } from 'lucide-react';
import { useMediaQuery } from './useMediaQuery';
import { useT } from './LocaleProvider';

const inputClass = 'w-full px-3 py-1.5 sm:py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-[13px] sm:text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

// ─── Shared request cache (keyed by endpoint) ────────────────────────
// Each endpoint gets its own cache map, so customers/suppliers/users
// don't collide. Multiple AsyncSelect instances using the same endpoint
// share results — only one API call per search term.
const endpointCaches = new Map(); // endpoint → { cache: Map, pending: Map }
const CACHE_TTL = 30_000;

function getEndpointCache(endpoint) {
    if (!endpointCaches.has(endpoint)) {
        endpointCaches.set(endpoint, { cache: new Map(), pending: new Map() });
    }
    return endpointCaches.get(endpoint);
}

function invalidateCache(endpoint) {
    const ec = endpointCaches.get(endpoint);
    if (ec) ec.cache.clear();
}

async function fetchItems(endpoint, search, extraParams) {
    const ec = getEndpointCache(endpoint);
    const key = search || '';
    const cached = ec.cache.get(key);
    if (cached && Date.now() - cached.ts < CACHE_TTL) {
        return cached.data;
    }
    if (ec.pending.has(key)) {
        return ec.pending.get(key);
    }
    const promise = axios.get(endpoint, {
        params: { search: key || undefined, ...extraParams },
    }).then((res) => {
        const data = res.data.data || [];
        ec.cache.set(key, { data, ts: Date.now() });
        ec.pending.delete(key);
        return data;
    }).catch(() => {
        ec.pending.delete(key);
        return [];
    });
    ec.pending.set(key, promise);
    return promise;
}

// ─── Virtualized list ─────────────────────────────────────────────────
const ITEM_HEIGHT = 44;
const ITEM_HEIGHT_MOBILE = 34;
const MAX_VISIBLE = 8;
const MAX_DROPDOWN_HEIGHT = ITEM_HEIGHT * MAX_VISIBLE;

function VirtualizedList({ items, highlightIndex, onSelect, onHover, icon: Icon, itemLabel, itemSublabel, itemHeight = ITEM_HEIGHT }) {
    const [scrollTop, setScrollTop] = useState(0);
    const containerRef = useRef(null);
    const dropdownHeight = itemHeight * MAX_VISIBLE;

    const totalHeight = items.length * itemHeight;
    const startIndex = Math.max(0, Math.floor(scrollTop / itemHeight) - 2);
    const endIndex = Math.min(items.length, startIndex + Math.ceil(dropdownHeight / itemHeight) + 4);
    const visibleItems = items.slice(startIndex, endIndex);
    const offsetY = startIndex * itemHeight;

    useEffect(() => {
        if (highlightIndex < 0 || !containerRef.current) return;
        const targetTop = highlightIndex * itemHeight;
        const currentScroll = containerRef.current.scrollTop;
        if (targetTop < currentScroll) {
            containerRef.current.scrollTop = targetTop;
        } else if (targetTop + itemHeight > currentScroll + dropdownHeight) {
            containerRef.current.scrollTop = targetTop + itemHeight - dropdownHeight;
        }
    }, [highlightIndex]);

    return (
        <div
            ref={containerRef}
            onScroll={(e) => setScrollTop(e.currentTarget.scrollTop)}
            style={{ maxHeight: dropdownHeight, overflowY: 'auto' }}
        >
            <div style={{ height: totalHeight, position: 'relative' }}>
                <div style={{ transform: `translateY(${offsetY}px)` }}>
                    {visibleItems.map((item, i) => {
                        const realIndex = startIndex + i;
                        const label = itemLabel(item);
                        const sublabel = itemSublabel ? itemSublabel(item) : null;
                        return (
                            <button
                                key={item.id}
                                type="button"
                                onClick={() => onSelect(item)}
                                onMouseEnter={() => onHover(realIndex)}
                                style={{ height: itemHeight }}
                                className={`w-full flex items-center gap-1.5 sm:gap-2 px-2.5 sm:px-3 text-start text-xs sm:text-sm transition ${
                                    highlightIndex === realIndex
                                        ? 'bg-indigo-50 dark:bg-indigo-900/30 text-indigo-700 dark:text-indigo-300'
                                        : 'text-gray-700 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800'
                                }`}
                            >
                                {Icon && <Icon className="w-3.5 h-3.5 sm:w-4 sm:h-4 text-gray-400 flex-shrink-0" />}
                                <div className="flex-1 min-w-0">
                                    <div className="font-medium truncate">{label}</div>
                                    {sublabel && (
                                        <div className="text-[10px] sm:text-xs text-gray-400 dark:text-slate-500 truncate">{sublabel}</div>
                                    )}
                                </div>
                            </button>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}

// ─── Main AsyncSelect component ───────────────────────────────────────
/**
 * Generic async search-select with shared cache, virtualized dropdown,
 * and optional quick-add. Used for customers, suppliers, users, etc.
 *
 * Props:
 *   value           — current value (id string or name string, per valueKey)
 *   onChange        — (value, item?) => void
 *   endpoint        — search API URL (e.g. 'api/customers/search')
 *   resolveEndpoint — (value) => string  — URL to fetch a single item by id
 *                     for label resolution when valueKey='id' (e.g. v => `api/customers/${v}`)
 *   valueKey        — 'id' (default) or 'name' — what onChange returns
 *   itemLabel       — (item) => string  — primary label in dropdown
 *   itemSublabel    — (item) => string  — secondary text (optional)
 *   icon            — Lucide icon component for display
 *   placeholder     — input placeholder
 *   className       — wrapper class
 *   inputClassName  — extra classes merged into the field/input styling
 *                     (use !important utilities to override defaults)
 *   showSearchIcon  — show the leading search icon in the input (default true)
 *   disabled        — boolean
 *   allowAdd        — show "Add" link (default: false)
 *   addLabel        — text for the add button (default: 'Add new')
 *   onAdd           — callback when add is clicked; receives current search term
 *   searchParams    — extra query params for the search request (e.g. { limit: 30 })
 *   cacheKey        — optional override for cache key (defaults to endpoint)
 *   options         — static item array; when provided, no endpoint fetch is
 *                     made and the search box filters the list client-side
 *   dropdownFixed   — render the dropdown with position:fixed anchored to the
 *                     input, so it isn't clipped by overflow:auto ancestors
 *                     (e.g. inside scrollable panels); flips upward when there
 *                     isn't room below
 *   required        — render a visually-hidden required input bound to the
 *                     selected value so native form validation blocks submit
 *                     when nothing is picked (custom dropdowns can't carry
 *                     the required attribute themselves)
 */
export default function AsyncSelect({
    value,
    onChange,
    endpoint,
    resolveEndpoint,
    valueKey = 'id',
    itemLabel = (item) => item.name || item.label || `#${item.id}`,
    itemSublabel = null,
    icon: Icon,
    placeholder = 'Search...',
    className = '',
    inputClassName = '',
    showSearchIcon = true,
    disabled = false,
    allowAdd = false,
    addLabel = 'Add new',
    onAdd,
    searchParams = { limit: 30 },
    cacheKey,
    options = null,
    dropdownFixed = false,
    required = false,
}) {
    const t = useT();
    const isMobile = useMediaQuery('(max-width: 767px)');
    const itemHeight = isMobile ? ITEM_HEIGHT_MOBILE : ITEM_HEIGHT;
    const dropdownHeight = itemHeight * MAX_VISIBLE;
    const [items, setItems] = useState([]);
    const [loading, setLoading] = useState(false);
    const [search, setSearch] = useState('');
    const [open, setOpen] = useState(false);
    const [highlightIndex, setHighlightIndex] = useState(-1);
    const [selectedLabel, setSelectedLabel] = useState('');
    const containerRef = useRef(null);
    const inputRef = useRef(null);
    const debounceRef = useRef(null);

    const cacheEndpoint = cacheKey || endpoint;
    const useStatic = Array.isArray(options);

    // Resolve id → label for display when closed
    useEffect(() => {
        if (valueKey === 'id' && value) {
            const found = (useStatic ? options : items).find((it) => String(it.id) === String(value));
            if (found) {
                setSelectedLabel(itemLabel(found));
            } else if (!useStatic && resolveEndpoint) {
                axios.get(resolveEndpoint(value)).then((res) => {
                    setSelectedLabel(itemLabel(res.data.data) || `#${value}`);
                }).catch(() => setSelectedLabel(`#${value}`));
            } else {
                setSelectedLabel(`#${value}`);
            }
        } else if (valueKey === 'name') {
            setSelectedLabel(value || '');
        } else if (value) {
            const found = (useStatic ? options : items).find((it) => String(it[valueKey]) === String(value));
            if (found) {
                setSelectedLabel(itemLabel(found));
            } else if (!useStatic && resolveEndpoint) {
                axios.get(resolveEndpoint(value)).then((res) => {
                    setSelectedLabel(itemLabel(res.data.data) || String(value));
                }).catch(() => setSelectedLabel(String(value)));
            } else {
                setSelectedLabel(String(value));
            }
        }
    }, [value, valueKey, items, resolveEndpoint, itemLabel, useStatic, options]);

    // Debounced server search (endpoint mode) or client-side filter (static options)
    const doSearch = useCallback((term) => {
        if (useStatic) {
            const q = (term || '').toLowerCase();
            setItems(options.filter((it) =>
                String(itemLabel(it)).toLowerCase().includes(q)
                || (itemSublabel && String(itemSublabel(it) || '').toLowerCase().includes(q))
            ));
            setHighlightIndex(-1);
            return;
        }
        if (debounceRef.current) clearTimeout(debounceRef.current);
        debounceRef.current = setTimeout(async () => {
            setLoading(true);
            try {
                const data = await fetchItems(cacheEndpoint, term, searchParams);
                setItems(data);
                setHighlightIndex(-1);
            } finally {
                setLoading(false);
            }
        }, 250);
    }, [cacheEndpoint, searchParams, useStatic, options, itemLabel, itemSublabel]);

    // Load initial results when dropdown opens
    const handleOpen = useCallback(() => {
        setOpen(true);
        if (useStatic) {
            setItems(options);
            setHighlightIndex(-1);
            return;
        }
        setLoading(true);
        fetchItems(cacheEndpoint, '', searchParams).then((data) => {
            setItems(data);
            setHighlightIndex(-1);
            setLoading(false);
        });
    }, [cacheEndpoint, searchParams, useStatic, options]);

    // Close on outside click
    useEffect(() => {
        if (!open) return;
        const handleDown = (e) => {
            if (containerRef.current && !containerRef.current.contains(e.target)) {
                setOpen(false);
                setSearch('');
                setHighlightIndex(-1);
            }
        };
        document.addEventListener('mousedown', handleDown);
        return () => document.removeEventListener('mousedown', handleDown);
    }, [open]);

    // Fixed-position dropdown: anchor to the input's viewport rect so the list
    // isn't clipped by overflow ancestors. Re-anchor on any scroll/resize.
    const [dropPos, setDropPos] = useState(null);
    const updateDropPos = useCallback(() => {
        if (!containerRef.current) return;
        const r = containerRef.current.getBoundingClientRect();
        const spaceBelow = window.innerHeight - r.bottom;
        const openUp = spaceBelow < dropdownHeight + 60 && r.top > spaceBelow;
        setDropPos({
            left: r.left,
            width: r.width,
            top: openUp ? undefined : r.bottom + 4,
            bottom: openUp ? window.innerHeight - r.top + 4 : undefined,
        });
    }, [dropdownHeight]);

    useLayoutEffect(() => {
        if (!open || !dropdownFixed) return;
        updateDropPos();
        window.addEventListener('resize', updateDropPos);
        window.addEventListener('scroll', updateDropPos, true);
        return () => {
            window.removeEventListener('resize', updateDropPos);
            window.removeEventListener('scroll', updateDropPos, true);
        };
    }, [open, dropdownFixed, updateDropPos]);

    // Cleanup debounce on unmount
    useEffect(() => {
        return () => { if (debounceRef.current) clearTimeout(debounceRef.current); };
    }, []);

    const handleSearchChange = (e) => {
        const val = e.target.value;
        setSearch(val);
        doSearch(val);
    };

    const handleSelect = (item) => {
        const val = valueKey === 'id' ? String(item.id) : (item[valueKey] !== undefined ? String(item[valueKey]) : itemLabel(item));
        setSelectedLabel(itemLabel(item));
        onChange?.(val, item);
        setOpen(false);
        setSearch('');
        setHighlightIndex(-1);
    };

    const handleClear = () => {
        onChange?.('');
        setSelectedLabel('');
        setSearch('');
        inputRef.current?.focus();
    };

    const handleKeyDown = (e) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            setHighlightIndex((prev) => Math.min(prev + 1, items.length - 1));
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            setHighlightIndex((prev) => Math.max(prev - 1, 0));
        } else if (e.key === 'Enter' && highlightIndex >= 0 && items[highlightIndex]) {
            e.preventDefault();
            handleSelect(items[highlightIndex]);
        } else if (e.key === 'Escape') {
            setOpen(false);
            setSearch('');
            setHighlightIndex(-1);
        }
    };

    const entityLabel = t(placeholder.replace(/^Search\s+/i, '').replace(/\.\.\.$/, '').toLowerCase());

    return (
        <div ref={containerRef} className={`relative ${className}`}>
            {/* Native required-validation hook: a real (visually hidden)
                text input carrying the selected value. Empty + required =
                browser blocks the form submit like any other required
                field. Not type=hidden/disabled/readOnly — those are
                excluded from constraint validation. */}
            {required && !disabled && (
                <input
                    type="text"
                    required
                    value={value ? String(value) : ''}
                    onChange={() => {}}
                    tabIndex={-1}
                    aria-hidden="true"
                    className="absolute left-0 top-full h-0 w-full opacity-0 pointer-events-none"
                />
            )}
            {/* Selected value display or search input — clicking the field
                switches straight into search mode so a new item can be
                typed/picked without clearing first. The X still clears. */}
            {!open && (value || selectedLabel) ? (
                <div
                    role={disabled ? undefined : 'button'}
                    tabIndex={disabled ? undefined : 0}
                    onClick={() => { if (!disabled) handleOpen(); }}
                    onKeyDown={(e) => {
                        if (!disabled && (e.key === 'Enter' || e.key === ' ')) {
                            e.preventDefault();
                            handleOpen();
                        }
                    }}
                    className={`${inputClass} ${inputClassName} flex items-center justify-between ${!disabled ? 'cursor-pointer' : ''}`}
                >
                    <span className="flex items-center gap-2 truncate">
                        {Icon && <Icon className="w-3.5 h-3.5 sm:w-4 sm:h-4 text-gray-400 flex-shrink-0" />}
                        <span className="truncate">{selectedLabel || value}</span>
                    </span>
                    {!disabled && (
                        <button
                            type="button"
                            onClick={(e) => { e.stopPropagation(); handleClear(); }}
                            className="p-0.5 text-gray-400 hover:text-gray-600 dark:hover:text-slate-200 flex-shrink-0"
                        >
                            <X className="w-3.5 h-3.5 sm:w-4 sm:h-4" />
                        </button>
                    )}
                </div>
            ) : (
                <div className="relative">
                    {showSearchIcon && (
                        <Search className="absolute start-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 sm:w-4 sm:h-4 text-gray-400 dark:text-slate-500 pointer-events-none" />
                    )}
                    <input
                        ref={inputRef}
                        type="text"
                        value={search}
                        onChange={handleSearchChange}
                        onFocus={() => { if (!open) handleOpen(); }}
                        onKeyDown={handleKeyDown}
                        placeholder={selectedLabel || value || t(placeholder)}
                        disabled={disabled}
                        className={`${inputClass} ${inputClassName} ${showSearchIcon ? 'ps-9' : ''} pe-9`}
                        autoFocus={open}
                    />
                    {loading && (
                        <div className="absolute end-8 top-1/2 -translate-y-1/2">
                            <div className="w-4 h-4 border-2 border-indigo-500 border-t-transparent rounded-full animate-spin" />
                        </div>
                    )}
                    <ChevronDown className="absolute end-3 top-1/2 -translate-y-1/2 w-3.5 h-3.5 sm:w-4 sm:h-4 text-gray-400 dark:text-slate-500 pointer-events-none" />
                </div>
            )}

            {/* Dropdown */}
            {open && (
                <div
                    className={`${dropdownFixed ? 'fixed z-[300]' : 'absolute z-40 left-0 right-0 mt-1'} bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-700 rounded-lg shadow-lg`}
                    style={dropdownFixed && dropPos ? {
                        left: dropPos.left,
                        width: dropPos.width,
                        top: dropPos.top,
                        bottom: dropPos.bottom,
                    } : undefined}
                >
                    {loading && items.length === 0 ? (
                        <div className="px-3 py-3 text-xs sm:text-sm text-gray-400 dark:text-slate-500 text-center">{t('Loading...')}</div>
                    ) : items.length === 0 ? (
                        <div className="px-3 py-3 sm:py-4 text-center">
                            <p className="text-xs sm:text-sm text-gray-400 dark:text-slate-500 mb-2 sm:mb-3">
                                {search ? (
                                    <>{t('No {entity}s found for', { entity: entityLabel })} <span className="font-medium text-gray-600 dark:text-slate-300">"{search}"</span></>
                                ) : (
                                    t('No {entity}s available.', { entity: entityLabel })
                                )}
                            </p>
                            {allowAdd && onAdd && (
                                <button
                                    type="button"
                                    onClick={() => onAdd(search)}
                                    className="inline-flex items-center gap-2 px-3 py-1.5 text-xs sm:text-sm font-medium text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/20 hover:bg-indigo-100 dark:hover:bg-indigo-900/30 rounded-lg transition"
                                >
                                    {t(addLabel)}{search ? ` "${search}"` : ''}
                                </button>
                            )}
                        </div>
                    ) : (
                        <>
                            <VirtualizedList
                                items={items}
                                highlightIndex={highlightIndex}
                                onSelect={handleSelect}
                                onHover={setHighlightIndex}
                                icon={Icon}
                                itemLabel={itemLabel}
                                itemSublabel={itemSublabel}
                                itemHeight={itemHeight}
                            />
                            {allowAdd && onAdd && (
                                <button
                                    type="button"
                                    onClick={() => onAdd(search)}
                                    className="w-full flex items-center gap-2 px-3 py-1.5 sm:py-2 text-xs sm:text-sm font-medium text-indigo-600 dark:text-indigo-400 border-t border-gray-100 dark:border-slate-800 hover:bg-indigo-50 dark:hover:bg-indigo-900/20 transition"
                                >
                                    {t(addLabel)}{search ? ` "${search}"` : ''}
                                </button>
                            )}
                            <div className="px-3 py-1 sm:py-1.5 border-t border-gray-100 dark:border-slate-800 text-[10px] sm:text-[11px] text-gray-400 dark:text-slate-500">
                                {search
                                    ? t('{n} results for "{q}"', { n: items.length, q: search })
                                    : t('{n} results', { n: items.length })}
                            </div>
                        </>
                    )}
                </div>
            )}
        </div>
    );
}

// Export cache invalidation helper for use by wrapper components
export { invalidateCache };
