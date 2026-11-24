import React, { useState, useRef, useEffect, useCallback } from 'react';
import axios from 'axios';
import { Funnel, X, Check, Loader2, ChevronDown } from 'lucide-react';
import AsyncSelect from './AsyncSelect';
import DateRangePicker from './DateRangePicker';
import { useT } from './LocaleProvider';

/**
 * A reusable filter dropdown for DataTable.
 *
 * @param {Array} filters - Array of filter config objects:
 *   {
 *     key: 'status',              // unique key
 *     label: 'Status',            // display label
 *     options: [                  // selectable options (static)
 *       { value: 'active', label: 'Active' },
 *       { value: 'inactive', label: 'Inactive' },
 *     ],
 *     asyncOptions: {             // OR: load options lazily on first open
 *       endpoint: 'api/branches/search',
 *       valueKey: 'id',
 *       labelKey: 'name',
 *       params: {},               // extra query params
 *       serverSearch: true,       // pass typing to the endpoint instead of
 *                                 // prefetching the whole option list
 *       resolveEndpoint: (id) => `api/products/${id}`,
 *     },
 *     multiple: false,            // allow multi-select (default: false) —
 *                                 // single-select filters render as dropdowns,
 *                                 // multi-select filters render as checkboxes
 *     allLabel: 'All Suppliers',  // placeholder for the select (default: "Search {label}...")
 *   }
 * @param {Object} values - Current filter values: { status: 'active', type: ['a','b'] }
 * @param {Function} onChange - Called with new values object when a filter changes
 * @param {Function} onClear - Called when all filters are cleared
 * @param {string} variant - 'dropdown' (funnel button + panel), 'inline' (bare
 *   strip of controls), or 'section' (collapsible card wrapping the strip)
 * @param {string} storageKey - For `section` variant: localStorage key used to
 *   persist the open/collapsed state (open by default)
 */

// ─── Shared async-options cache (keyed by endpoint+params) ───────────
const asyncCache = new Map(); // cacheKey → { data, ts }
const asyncPending = new Map(); // cacheKey → Promise
const ASYNC_CACHE_TTL = 60_000;

function asyncCacheKey(endpoint, params) {
    // Options are company-scoped — include the active company in the key so a
    // company switch can never serve stale (or empty) options from the cache.
    const companyId = typeof localStorage !== 'undefined'
        ? localStorage.getItem('current_company_id') || ''
        : '';
    return companyId + '|' + endpoint + JSON.stringify(params || {});
}

async function loadAsyncOptions(cfg) {
    const { endpoint, params } = cfg;
    const key = asyncCacheKey(endpoint, params);
    const cached = asyncCache.get(key);
    if (cached && Date.now() - cached.ts < ASYNC_CACHE_TTL) {
        return cached.data;
    }
    if (asyncPending.has(key)) {
        return asyncPending.get(key);
    }
    const promise = axios.get(endpoint, { params: params || {} })
        .then((res) => {
            const items = res.data.data || [];
            const valueKey = cfg.valueKey || 'id';
            const labelKey = cfg.labelKey || 'name';
            const subKey = cfg.subLabelKey || null;
            const result = {
                options: items.map((item) => ({
                    value: String(item[valueKey]),
                    label: item[labelKey] || `#${item[valueKey]}`,
                    subLabel: subKey ? item[subKey] : null,
                })),
                meta: {
                    hasCompanyAccess: res.data.has_company_access,
                    currentId: res.data.current_id,
                    canSwitch: res.data.can_switch,
                },
            };
            asyncCache.set(key, { data: result, ts: Date.now() });
            asyncPending.delete(key);
            return result;
        }).catch(() => {
            asyncPending.delete(key);
            return { options: [], meta: {} };
        });
    asyncPending.set(key, promise);
    return promise;
}

// Shared filter config for "who added this record" — matches row.created_by
// against users returned by api/users/search (client-side DataTable filters).
export const ADDED_BY_FILTER = {
    key: 'added_by',
    label: t('Added By'),
    asyncOptions: { endpoint: 'api/users/search', valueKey: 'id', labelKey: 'name' },
    accessor: (row) => String(row.created_by || ''),
};

// Shared filter config for branch/location — matches row.branch_id against
// branches returned by api/branches/search (already limited to the user's
// accessible branches). That endpoint also emits a pseudo-location id 0
// "<Company> (Head Office)" for unrestricted users; company-level rows
// (branch_id null) match it via the ?? '0' fallback.
// autoSelectCurrent pre-selects the session's current branch (or the user's
// only assigned branch) so the filter mirrors the sidebar branch selector;
// restrictedAllLabel replaces the placeholder for branch-restricted users.
export const BRANCH_FILTER = {
    key: 'branch_id',
    label: t('Branch'),
    asyncOptions: { endpoint: 'api/branches/search', valueKey: 'id', labelKey: 'name' },
    autoSelectCurrent: true,
    restrictedAllLabel: 'All Assigned Branches',
    accessor: (row) => String(row.branch_id ?? '0'),
};

// Shared product filter — searches the bounded product endpoint instead of
// preloading the complete catalog into report filter state.
export const PRODUCT_FILTER = {
    key: 'product_id',
    label: t('Product'),
    asyncOptions: {
        endpoint: 'api/products/search',
        valueKey: 'id',
        labelKey: 'name',
        subLabelKey: 'sku',
        serverSearch: true,
        resolveEndpoint: (id) => `api/products/${id}`,
    },
    accessor: (row) => String(row.product_id ?? ''),
};

export const CUSTOMER_FILTER = {
    key: 'customer_id',
    label: t('Customer'),
    asyncOptions: {
        endpoint: 'api/customers/search',
        valueKey: 'id',
        labelKey: 'name',
        subLabelKey: 'phone',
        serverSearch: true,
        resolveEndpoint: (id) => `api/customers/${id}`,
    },
};

export const SUPPLIER_FILTER = {
    key: 'supplier_id',
    label: t('Supplier'),
    asyncOptions: {
        endpoint: 'api/suppliers/search',
        valueKey: 'id',
        labelKey: 'name',
        subLabelKey: 'phone',
        serverSearch: true,
        resolveEndpoint: (id) => `api/suppliers/${id}`,
    },
};

export const USER_FILTER = {
    key: 'user_id',
    label: t('User'),
    asyncOptions: {
        endpoint: 'api/users/search',
        valueKey: 'id',
        labelKey: 'name',
        subLabelKey: 'email',
        serverSearch: true,
        resolveEndpoint: (id) => `api/users/${id}/lookup`,
    },
};

export const EMPLOYEE_FILTER = {
    key: 'employee_id',
    label: t('Employee'),
    asyncOptions: {
        endpoint: 'api/employees/search',
        valueKey: 'id',
        labelKey: 'name',
        subLabelKey: 'employee_number',
        serverSearch: true,
        // Filters report on history too — inactive employees stay selectable
        // (the search endpoint defaults to active-only).
        params: { include_inactive: 1 },
        resolveEndpoint: (id) => `api/employees/${id}/lookup`,
    },
};

export const DEPARTMENT_FILTER = {
    key: 'department_id',
    label: t('Department'),
    asyncOptions: {
        endpoint: 'api/departments/search',
        valueKey: 'id',
        labelKey: 'name',
        subLabelKey: 'code',
        serverSearch: true,
        // /lookup is deliberately unaudited — api/departments/{id} (show)
        // writes a 'viewed' AuditLog row on every label resolve.
        resolveEndpoint: (id) => `api/departments/${id}/lookup`,
    },
};

// Shared filter config for payment method — matches against the row's
// `payment_methods` array (appended by Sale/PurchaseOrder/Expense models)
// so multi-pay records match if ANY payment used the selected method.
export const PAYMENT_METHOD_OPTIONS = [
    { value: 'CASH', label: t('Cash') },
    { value: 'BANK_TRANSFER', label: t('Bank Transfer') },
    { value: 'CHEQUE', label: t('Cheque') },
    { value: 'MOBILE_MONEY', label: t('Mobile Money') },
    { value: 'CASH_UNLINKED', label: t('Cash (Unlinked)') },
    { value: 'STORE_CREDIT', label: t('Store Credit') },
];

export const PAYMENT_METHOD_FILTER = {
    key: 'payment_method',
    label: t('Method'),
    options: PAYMENT_METHOD_OPTIONS,
    accessor: (row) => row.payment_methods || [],
};

// ─── Company context switcher ───
// Rendered at the head of the filter strip — mirrors the sidebar's company
// selector: shows the session's current company and, for multi-company
// users, switches the whole app context on change (same endpoint as the
// sidebar, then a reload so every scoped query re-resolves).
const COMPANY_CONTEXT_OPTIONS = {
    endpoint: 'api/companies/search',
    valueKey: 'id',
    labelKey: 'name',
};

function CompanyContextSelect() {
    const t = useT();
    const [result, setResult] = useState(null); // { options, meta } | null = loading
    const [switching, setSwitching] = useState(false);

    useEffect(() => {
        let alive = true;
        loadAsyncOptions(COMPANY_CONTEXT_OPTIONS)
            .then((res) => { if (alive) setResult(res); })
            .catch(() => { if (alive) setResult({ options: [], meta: {} }); });
        return () => { alive = false; };
    }, []);

    const options = result?.options || [];
    const currentId = result?.meta?.currentId != null ? String(result.meta.currentId) : '';
    // Only admins may switch companies — everyone else sees their assigned
    // company as a read-only label, mirroring the sidebar context.
    const canSwitch = result?.meta?.canSwitch === true;

    const handleChange = (val) => {
        const next = String(val || '');
        if (!next || next === currentId) return;
        setSwitching(true);
        axios.post(`api/company/switch/${next}`)
            .then(() => window.location.reload())
            .catch(() => setSwitching(false));
    };

    // Nothing to show or switch to — hide rather than render an empty picker.
    if (result !== null && options.length === 0 && !currentId) return null;

    const currentName = options.find((o) => o.value === currentId)?.label
        || options[0]?.label
        || currentId;

    return (
        <div className="w-80">
            <p className="text-[10px] sm:text-xs font-medium text-gray-500 dark:text-slate-400 uppercase tracking-wide mb-1 sm:mb-1.5">
                {t('Company')}
            </p>
            {result === null || switching ? (
                <div className="flex items-center gap-2 px-3 py-2 text-xs sm:px-3.5 sm:py-2.5 sm:text-sm text-gray-400 dark:text-slate-500 border border-gray-300 dark:border-slate-700 rounded-lg">
                    <Loader2 className="w-3.5 h-3.5 animate-spin" />
                    {switching ? t('Switching…') : t('Loading…')}
                </div>
            ) : !canSwitch ? (
                <div className="px-3 py-2 text-xs sm:px-3.5 sm:py-2.5 sm:text-sm text-gray-600 dark:text-slate-300 bg-white dark:bg-slate-800 border border-gray-300 dark:border-slate-700 rounded-lg truncate">
                    {currentName || '—'}
                </div>
            ) : (
                <AsyncSelect
                    value={currentId}
                    onChange={handleChange}
                    placeholder={t('Select Company')}
                    options={options.map((o) => ({ id: o.value, name: o.label }))}
                    itemLabel={(it) => it.name}
                    inputClassName="!px-3 !py-2 sm:!px-3.5 sm:!py-2.5 text-xs sm:text-sm"
                    showSearchIcon={false}
                    dropdownFixed
                />
            )}
        </div>
    );
}

// ─── Branch context options ───
const BRANCH_CONTEXT_OPTIONS = {
    endpoint: 'api/branches/search',
    valueKey: 'id',
    labelKey: 'name',
};

/**
 * Context filter strip — Company + Branch (+ optional date range) controls
 * rendered in the same collapsible "Filters" card as the `section` variant,
 * for dashboard-style pages whose widgets are server-scoped. Unlike the
 * sidebar switchers these are plain FILTERS: they emit { company_id,
 * branch_id } through onChange (branch_id 'all' = accessible union,
 * undefined = session default) and the page passes them as request params —
 * no session mutation, no reload. Endpoints resolve them via
 * BranchScope::applyContext().
 *
 *   values = { company_id?: string, branch_id?: string }
 *   onChange(nextValues)
 *   dateRange = { start, end }, onDateRangeChange(start, end) — optional
 *   storageKey — persists the collapsed state like the `section` variant
 */
// `hero` — frosted-glass theme for strips rendered inside a colored banner
// (e.g. the POS dashboard mobile hero). Applies below lg only; at lg the
// card reverts to the default white styling so desktop is untouched.
export function ContextFilterStrip({ values = {}, onChange, dateRange, onDateRangeChange, storageKey = 'context', hero = false }) {
    const t = useT();
    const [companyResult, setCompanyResult] = useState(null); // { options, meta } | null = loading
    const [branchResult, setBranchResult] = useState(null);

    // Collapsible card — same persistence convention as the `section`
    // variant (collapsed by default unless the user saved it open). The
    // `filters-open:` key is v2 — the old `filters-section:` namespace
    // auto-wrote '1' on every mount, so every client already has "open"
    // saved there and the new default could never take effect.
    const sectionKey = `filters-open:${storageKey}`;
    const [sectionOpen, setSectionOpen] = useState(() => {
        try { return localStorage.getItem(sectionKey) === '1'; } catch { return false; }
    });
    useEffect(() => {
        try { localStorage.setItem(sectionKey, sectionOpen ? '1' : '0'); } catch { /* ignore */ }
    }, [sectionOpen, sectionKey]);

    useEffect(() => {
        let alive = true;
        loadAsyncOptions(COMPANY_CONTEXT_OPTIONS)
            .then((res) => { if (alive) setCompanyResult(res); })
            .catch(() => { if (alive) setCompanyResult({ options: [], meta: {} }); });
        return () => { alive = false; };
    }, []);

    const companyMeta = companyResult?.meta || {};
    const companyOptions = companyResult?.options || [];
    const sessionCompanyId = companyMeta.currentId != null ? String(companyMeta.currentId) : '';
    // Only admins may filter across companies — everyone else's company is
    // a fixed read-only label (mirrors the sidebar + company/switch rules).
    const canSwitch = companyMeta.canSwitch === true;
    const effectiveCompanyId = values.company_id ? String(values.company_id) : sessionCompanyId;

    // Branch options follow the SELECTED company, not the session one.
    useEffect(() => {
        if (!effectiveCompanyId) { setBranchResult(null); return; }
        let alive = true;
        setBranchResult(null);
        loadAsyncOptions({ ...BRANCH_CONTEXT_OPTIONS, params: { company_id: effectiveCompanyId } })
            .then((res) => { if (alive) setBranchResult(res); })
            .catch(() => { if (alive) setBranchResult({ options: [], meta: {} }); });
        return () => { alive = false; };
    }, [effectiveCompanyId]);

    const branchMeta = branchResult?.meta || {};
    const branchOptions = branchResult?.options || [];
    const restricted = branchMeta.hasCompanyAccess === false;
    const allLabel = restricted ? t('All Assigned Branches') : t('All Branches');

    // 'all' is the default — show every accessible location's data until the
    // user picks a branch (the session's pinned branch does NOT narrow the
    // view). Emit it once options load so the param actually reaches the
    // backend instead of silently falling back to the session branch.
    useEffect(() => {
        if (branchResult !== null && values.branch_id === undefined) {
            onChange?.({ ...values, branch_id: 'all' });
        }
    }, [branchResult, values.branch_id]); // eslint-disable-line react-hooks/exhaustive-deps

    const branchValue = values.branch_id !== undefined
        ? String(values.branch_id)
        : 'all';
    const companyValue = values.company_id ? String(values.company_id) : sessionCompanyId;
    const companyName = companyOptions.find((o) => o.value === companyValue)?.label || '';

    const emit = (patch) => onChange?.({ ...values, ...patch });

    const hasDateRange = !!(dateRange?.start && dateRange?.end);
    // 'all' is the unfiltered union — it must NOT count as an active filter,
    // or the auto-open below would re-expand the collapsed card on mount.
    const activeCount = (values.company_id ? 1 : 0)
        + (values.branch_id && values.branch_id !== 'all' ? 1 : 0)
        + (hasDateRange ? 1 : 0);

    // Auto-open when a filter becomes active so the selection stays visible.
    useEffect(() => {
        if (activeCount > 0) setSectionOpen(true);
    }, [activeCount]);

    const handleClear = () => {
        onChange?.({});
        onDateRangeChange?.('', '');
    };

    const loadingBox = (
        <div className={`flex items-center gap-2 px-3 py-2 text-xs sm:px-3.5 sm:py-2.5 sm:text-sm border rounded-lg ${
            hero
                ? 'text-sky-100 border-white/30 lg:text-gray-400 lg:border-gray-300 lg:dark:text-slate-500 lg:dark:border-slate-700'
                : 'text-gray-400 dark:text-slate-500 border-gray-300 dark:border-slate-700'
        }`}>
            <Loader2 className="w-3.5 h-3.5 animate-spin" />
            {t('Loading…')}
        </div>
    );

    const fieldLabelCls = hero
        ? 'text-[10px] sm:text-xs font-medium text-sky-100 lg:text-gray-500 lg:dark:text-slate-400 uppercase tracking-wide mb-1 sm:mb-1.5'
        : 'text-[10px] sm:text-xs font-medium text-gray-500 dark:text-slate-400 uppercase tracking-wide mb-1 sm:mb-1.5';

    // Inner controls (AsyncSelect inputClassName / DateRangePicker
    // buttonClassName) — frosted field on the banner below lg, plain
    // white input at lg. !-utilities beat the components' base styling;
    // the lg resets mirror each component's own default colors exactly.
    const heroSelectCls = hero
        ? ' !bg-white/10 !border-white/20 !text-white placeholder:!text-sky-200/80 hover:!bg-white/15 lg:!bg-white lg:!border-gray-300 lg:!text-gray-900 lg:placeholder:!text-gray-400 lg:dark:!bg-slate-800 lg:dark:!border-slate-700 lg:dark:!text-slate-100'
        : '';
    const heroButtonCls = hero
        ? ' !bg-white/10 !border-white/20 !text-white placeholder:!text-sky-200/80 hover:!bg-white/15 lg:!bg-white lg:!border-gray-300 lg:!text-gray-700 lg:hover:!bg-gray-50 lg:dark:!bg-slate-800 lg:dark:!border-slate-600 lg:dark:!text-slate-300 lg:dark:hover:!bg-slate-700'
        : '';

    // Below all hooks — an early return here would crash on the next render
    // (React error #300: fewer hooks than expected) when company options
    // resolve to an empty list (e.g. superadmin holds no company).
    if (companyResult !== null && companyOptions.length === 0 && !sessionCompanyId) return null;

    return (
        <div className={`rounded-xl border ${hero
            ? 'border-white/20 bg-white/10 lg:border-slate-200 lg:bg-white lg:dark:border-slate-800 lg:dark:bg-slate-900'
            : 'border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900'
        }`}><div aria-hidden="true" className={`h-1 bg-blue-500 rounded-t-xl ${hero ? 'hidden lg:block' : ''}`} />
            <button
                type="button"
                onClick={() => setSectionOpen((prev) => !prev)}
                className={`w-full flex items-center justify-between gap-2 px-3 py-1.5 text-xs sm:py-2 sm:text-sm font-medium transition ${
                    hero
                        ? 'text-sky-50 hover:text-white lg:text-gray-600 lg:hover:text-gray-800 lg:dark:text-slate-300 lg:dark:hover:text-slate-100'
                        : 'text-gray-600 dark:text-slate-300 hover:text-gray-800 dark:hover:text-slate-100'
                }`}
            >
                <span className="inline-flex items-center gap-2">
                    <Funnel className={`w-4 h-4 ${hero ? 'text-white lg:text-[#00b4a0]' : 'text-[#00b4a0]'}`} />
                    {t('Filters')}
                    {activeCount > 0 && (
                        <span className="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 text-[10px] font-bold text-white bg-[#00b4a0] rounded-full">
                            {activeCount}
                        </span>
                    )}
                </span>
                <ChevronDown className={`w-4 h-4 transition-transform ${sectionOpen ? 'rotate-180' : ''}`} />
            </button>
            {sectionOpen && (
                <div className={`border-t px-3 py-3 ${hero ? 'border-white/15 lg:border-gray-100 lg:dark:border-slate-800' : 'border-gray-100 dark:border-slate-800'}`}>
                    <div className="flex flex-wrap items-end justify-center gap-x-4 gap-y-3">
                        <div className="w-80">
                            <p className={fieldLabelCls}>
                                {t('Company')}
                            </p>
                            {companyResult === null ? loadingBox : !canSwitch ? (
                                <div className={`px-3 py-2 text-xs sm:px-3.5 sm:py-2.5 sm:text-sm border rounded-lg truncate ${
                                    hero
                                        ? 'text-white bg-white/10 border-white/20 lg:text-gray-600 lg:bg-white lg:border-gray-300 lg:dark:text-slate-300 lg:dark:bg-slate-800 lg:dark:border-slate-700'
                                        : 'text-gray-600 dark:text-slate-300 bg-white dark:bg-slate-800 border-gray-300 dark:border-slate-700'
                                }`}>
                                    {companyName || '—'}
                                </div>
                            ) : (
                                <AsyncSelect
                                    value={companyValue}
                                    onChange={(val) => {
                                        const next = String(val || '');
                                        if (!next || next === companyValue) return;
                                        // New company — reset the branch filter (its
                                        // options reload for the selected company).
                                        emit({ company_id: next, branch_id: 'all' });
                                    }}
                                    placeholder={t('Select Company')}
                                    options={companyOptions.map((o) => ({ id: o.value, name: o.label }))}
                                    itemLabel={(it) => it.name}
                                    inputClassName={`!px-3 !py-2 sm:!px-3.5 sm:!py-2.5 text-xs sm:text-sm${heroSelectCls}`}
                                    showSearchIcon={false}
                                    dropdownFixed
                                />
                            )}
                        </div>
                        <div className="w-80">
                            <p className={fieldLabelCls}>
                                {t('Branch')}
                            </p>
                            {branchResult === null ? loadingBox : (
                                <AsyncSelect
                                    value={branchValue}
                                    onChange={(val) => emit({ branch_id: String(val || 'all') })}
                                    placeholder={allLabel}
                                    options={[
                                        { id: 'all', name: allLabel },
                                        ...branchOptions.map((o) => ({ id: o.value, name: o.label })),
                                    ]}
                                    itemLabel={(it) => it.name}
                                    inputClassName={`!px-3 !py-2 sm:!px-3.5 sm:!py-2.5 text-xs sm:text-sm${heroSelectCls}`}
                                    showSearchIcon={false}
                                    dropdownFixed
                                />
                            )}
                        </div>
                        {onDateRangeChange && (
                            <div className="w-80">
                                <p className={fieldLabelCls}>
                                    {t('Date Range')}
                                </p>
                                <DateRangePicker
                                    startDate={dateRange?.start || ''}
                                    endDate={dateRange?.end || ''}
                                    onChange={onDateRangeChange}
                                    buttonClassName={`w-full justify-between !px-3 !py-2 sm:!px-3.5 sm:!py-2.5 text-xs sm:text-sm${heroButtonCls}`}
                                />
                            </div>
                        )}
                        {activeCount > 0 && (
                            <button
                                onClick={handleClear}
                                className={`inline-flex items-center gap-1.5 px-3 py-2 text-xs sm:py-2.5 sm:text-sm font-medium transition ${
                                    hero
                                        ? 'text-red-200 hover:text-white lg:text-red-500 lg:hover:text-red-600'
                                        : 'text-red-500 hover:text-red-600'
                                }`}
                            >
                                <X className="w-3.5 h-3.5" />
                                {t('Clear all')}
                            </button>
                        )}
                    </div>
                </div>
            )}
        </div>
    );
}

// ─── Inline multi-select popover (for filters with multiple: true) ───
function InlineMultiSelect({ filter, options, values, onSelect, allLabel }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const ref = useRef(null);
    const selected = Array.isArray(values[filter.key]) ? values[filter.key] : [];

    useEffect(() => {
        if (!open) return undefined;
        const handleClickOutside = (e) => {
            if (ref.current && !ref.current.contains(e.target)) setOpen(false);
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, [open]);

    return (
        <div className="relative" ref={ref}>
            <button
                onClick={() => setOpen(!open)}
                className={`w-full flex items-center justify-between gap-2 px-3 py-2 text-xs sm:px-3.5 sm:py-2.5 sm:text-sm border rounded-lg transition ${
                    selected.length
                        ? 'text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/20 border-indigo-300 dark:border-indigo-700'
                        : 'text-gray-600 dark:text-slate-300 bg-white dark:bg-slate-800 border-gray-300 dark:border-slate-700 hover:bg-gray-50 dark:hover:bg-slate-800'
                }`}
            >
                <span className="truncate">{selected.length ? t('{n} selected', { n: selected.length }) : t(allLabel || filter.allLabel || 'All')}</span>
                <ChevronDown className={`w-3.5 h-3.5 flex-shrink-0 transition-transform ${open ? 'rotate-180' : ''}`} />
            </button>
            {open && (
                <div className="absolute start-0 mt-1 w-56 max-h-64 overflow-y-auto bg-white dark:bg-slate-900 rounded-lg shadow-xl border border-gray-200 dark:border-slate-800 z-[100] py-1">
                    {options.length === 0 && (
                        <p className="px-3 py-1.5 text-xs sm:text-sm text-gray-400 dark:text-slate-500">{t('No options.')}</p>
                    )}
                    {options.map((opt) => {
                        const isSelected = selected.includes(opt.value);
                        return (
                            <button
                                key={opt.value}
                                onClick={() => onSelect(filter, opt.value)}
                                className={`w-full flex items-center gap-2 px-3 py-1.5 text-xs sm:text-sm transition ${
                                    isSelected
                                        ? 'text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/20'
                                        : 'text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800'
                                }`}
                            >
                                <span className={`w-4 h-4 flex items-center justify-center rounded border flex-shrink-0 ${
                                    isSelected
                                        ? 'bg-indigo-600 border-indigo-600 text-white'
                                        : 'border-gray-300 dark:border-slate-600'
                                }`}>
                                    {isSelected && <Check className="w-3 h-3" />}
                                </span>
                                <span className="truncate">{typeof opt.label === 'string' ? t(opt.label) : opt.label}</span>
                            </button>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

export default function FilterDropdown({ filters = [], values = {}, onChange, onClear, variant = 'dropdown', storageKey, showCompanySwitch = true }) {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [asyncOptions, setAsyncOptions] = useState({}); // filterKey → options[]
    const [asyncLoading, setAsyncLoading] = useState({}); // filterKey → bool
    const ref = useRef(null);

    // Collapsible state for the `section` variant — persisted per storageKey,
    // collapsed by default unless the user explicitly saved it open. The
    // `filters-open:` key replaces `filters-section:` — the old key held an
    // auto-written '1' on every client, so the new default needed a fresh
    // namespace.
    const sectionKey = `filters-open:${storageKey || 'default'}`;
    const [sectionOpen, setSectionOpen] = useState(() => {
        try { return localStorage.getItem(sectionKey) === '1'; } catch { return false; }
    });
    useEffect(() => {
        if (variant !== 'section') return;
        try { localStorage.setItem(sectionKey, sectionOpen ? '1' : '0'); } catch { /* ignore */ }
    }, [sectionOpen, sectionKey, variant]);

    useEffect(() => {
        const handleClickOutside = (e) => {
            if (ref.current && !ref.current.contains(e.target)) {
                setOpen(false);
            }
        };
        if (open) {
            document.addEventListener('mousedown', handleClickOutside);
        }
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, [open]);

    // Branch filters default to the union view — emit 'all' as soon as the
    // value is unset, without waiting for the lazily-loaded option list, so
    // the table's first request is already un-narrowed (and any later reset
    // to '' falls back to the union rather than the session branch).
    useEffect(() => {
        filters.forEach((filter) => {
            const current = values[filter.key];
            if (filter.key === 'branch_id' && (current === undefined || current === null || current === '')) {
                onChange?.({ ...values, [filter.key]: 'all' });
            }
        });
    }, [values]); // eslint-disable-line react-hooks/exhaustive-deps

    // Load async options lazily on open (dropdown variant) or eagerly on mount
    // (inline/section variants — the controls are always visible).
    useEffect(() => {
        if (variant === 'dropdown' && !open) return;
        filters.forEach((filter) => {
            if (filter.asyncOptions && !filter.asyncOptions.serverSearch && !asyncOptions[filter.key] && !asyncLoading[filter.key]) {
                setAsyncLoading((prev) => ({ ...prev, [filter.key]: true }));
                loadAsyncOptions(filter.asyncOptions).then((result) => {
                    setAsyncOptions((prev) => ({ ...prev, [filter.key]: result }));
                    setAsyncLoading((prev) => ({ ...prev, [filter.key]: false }));
                    maybeAutoSelect(filter, result);
                });
            }
        });
    }, [open, variant]); // eslint-disable-line react-hooks/exhaustive-deps

    // Every branch filter gets an explicit "All" leading option — value 'all'
    // selects the accessible union (backend normalizes it to no branch narrow
    // via BranchScope::ALL_BRANCHES_ATTR, bypassing the session's pinned
    // branch). Distinct from Head Office (value 0 → company-level NULL rows).
    const BRANCH_UNION_OPTION = { value: 'all', label: t('All Branches'), restrictedLabel: 'All Assigned Branches' };

    const getFilterOptions = (filter) => {
        const loaded = filter.asyncOptions
            ? (asyncOptions[filter.key]?.options || [])
            : (filter.options || []);
        const prepend = filter.prependOptions
            || (filter.key === 'branch_id' ? [BRANCH_UNION_OPTION] : null);
        if (!prepend) return loaded;
        // Synthetic leading options — branch-restricted users get the
        // narrower label when a restrictedLabel is defined.
        const restricted = asyncOptions[filter.key]?.meta?.hasCompanyAccess === false;
        return [
            ...prepend.map((o) => ({
                value: o.value,
                label: restricted && o.restrictedLabel ? o.restrictedLabel : o.label,
            })),
            ...loaded,
        ];
    };

    // A filter's union value — 'all' for branch filters. It is the DEFAULT
    // state ("show data for every accessible location unless filtered"),
    // never counted as an active filter, and never resolves to '' — clearing
    // a branch selection falls back to the union, not the session branch.
    const unionValueFor = (filter) => filter.allValue || (filter.key === 'branch_id' ? 'all' : null);

    // Branch/location filters are context controls — they pin right after the
    // company switcher, whether declared via BRANCH_FILTER or inline
    // `key: 'branch_id'` configs.
    const isContextFilter = (f) => f.pinToFront || f.key === 'branch_id';
    const orderedFilters = [
        ...filters.filter(isContextFilter),
        ...filters.filter((f) => !isContextFilter(f)),
    ];

    // Branch filters default to the union view — "All Branches" — so listings
    // show every accessible location's data until the user picks one. Other
    // autoSelectCurrent filters keep the session/single-option mirror.
    const maybeAutoSelect = (filter, result) => {
        if (!(filter.autoSelectCurrent || filter.key === 'branch_id')) return;
        const current = values[filter.key];
        if (current !== undefined && current !== null && current !== '') return;

        if (filter.key === 'branch_id') {
            onChange?.({ ...values, [filter.key]: 'all' });
            return;
        }

        const opts = result?.options || [];
        const meta = result?.meta || {};
        let target = null;
        if (meta.currentId != null && opts.some((o) => o.value === String(meta.currentId))) {
            target = String(meta.currentId);
        } else if (meta.hasCompanyAccess === false && opts.length === 1) {
            target = opts[0].value;
        }
        if (target != null) {
            onChange?.({ ...values, [filter.key]: target });
        }
    };

    // Placeholder for an unselected filter — branch-restricted users see
    // their union label ("All Assigned Branches") like the sidebar.
    const allLabelFor = (filter, fallback) => {
        const meta = asyncOptions[filter.key]?.meta;
        if (meta?.hasCompanyAccess === false) {
            const restricted = filter.restrictedAllLabel
                || (filter.key === 'branch_id' ? 'All Assigned Branches' : null);
            if (restricted) return restricted;
        }
        return filter.allLabel || fallback;
    };

    const renderSingleSelect = (filter, opts, placeholder) => {
        const cfg = filter.asyncOptions;
        const union = unionValueFor(filter);
        const emitValue = (val) => onChange?.({
            ...values,
            [filter.key]: val === '' && union ? union : val,
        });
        if (cfg?.serverSearch) {
            const valueKey = cfg.valueKey || 'id';
            const labelKey = cfg.labelKey || 'name';
            const subLabelKey = cfg.subLabelKey || null;
            return (
                <AsyncSelect
                    value={values[filter.key] ?? ''}
                    onChange={emitValue}
                    endpoint={cfg.endpoint}
                    resolveEndpoint={cfg.resolveEndpoint}
                    valueKey={valueKey}
                    itemLabel={(item) => item[labelKey] || item.name || `#${item[valueKey]}`}
                    itemSublabel={subLabelKey ? (item) => item[subLabelKey] : null}
                    searchParams={{ limit: 30, ...(cfg.params || {}) }}
                    placeholder={placeholder}
                    inputClassName="!px-3 !py-2 sm:!px-3.5 sm:!py-2.5 text-xs sm:text-sm"
                    showSearchIcon={false}
                    dropdownFixed
                />
            );
        }

        return (
            <AsyncSelect
                value={values[filter.key] ?? ''}
                onChange={emitValue}
                placeholder={placeholder}
                options={opts.map((o) => ({ id: o.value, name: o.label, subLabel: o.subLabel }))}
                itemLabel={(it) => it.name}
                itemSublabel={(it) => it.subLabel}
                inputClassName="!px-3 !py-2 sm:!px-3.5 sm:!py-2.5 text-xs sm:text-sm"
                showSearchIcon={false}
                dropdownFixed
            />
        );
    };

    const activeCount = filters.filter((f) => {
        const val = values[f.key];
        if (f.multiple) return Array.isArray(val) && val.length > 0;
        const union = unionValueFor(f);
        if (union && String(val) === String(union)) return false;
        return val !== undefined && val !== null && val !== '';
    }).length;

    // Auto-open the section when a filter becomes active so the selection stays visible
    useEffect(() => {
        if (variant === 'section' && activeCount > 0) setSectionOpen(true);
    }, [activeCount, variant]);

    const handleSelect = (filter, optionValue) => {
        if (filter.multiple) {
            const current = Array.isArray(values[filter.key]) ? values[filter.key] : [];
            const next = current.includes(optionValue)
                ? current.filter((v) => v !== optionValue)
                : [...current, optionValue];
            onChange?.({ ...values, [filter.key]: next });
        } else {
            const current = values[filter.key];
            const next = current === optionValue ? '' : optionValue;
            onChange?.({ ...values, [filter.key]: next });
        }
    };

    const handleClear = () => {
        const cleared = {};
        filters.forEach((f) => { cleared[f.key] = f.multiple ? [] : (unionValueFor(f) || ''); });
        onChange?.(cleared);
        onClear?.();
    };

    if (filters.length === 0) return null;

    // Shared strip — each filter renders as a visible control in a wrapping
    // centered strip (used by the `inline` and `section` variants).
    const renderInlineStrip = () => (
        <div className="flex flex-wrap items-stretch sm:items-end justify-stretch sm:justify-center gap-x-4 gap-y-3">
            {showCompanySwitch && <CompanyContextSelect />}
            {orderedFilters.map((filter) => {
                const opts = getFilterOptions(filter);
                const isLoading = filter.asyncOptions && asyncLoading[filter.key];
                return (
                    <div key={filter.key} className="w-full sm:w-80">
                        <p className="text-[10px] sm:text-xs font-medium text-gray-500 dark:text-slate-400 uppercase tracking-wide mb-1 sm:mb-1.5">
                            {t(filter.label)}
                        </p>
                        {filter.multiple ? (
                            <InlineMultiSelect filter={filter} options={opts} values={values} onSelect={handleSelect} allLabel={allLabelFor(filter, t('All'))} />
                        ) : isLoading ? (
                            <div className="flex items-center gap-2 px-3 py-2 text-xs sm:px-3.5 sm:py-2.5 sm:text-sm text-gray-400 dark:text-slate-500 border border-gray-300 dark:border-slate-700 rounded-lg">
                                <Loader2 className="w-3.5 h-3.5 animate-spin" />
                                {t('Loading…')}
                            </div>
                        ) : (
                            renderSingleSelect(filter, opts, allLabelFor(filter, t('All {label}', { label: t(filter.label) })))
                        )}
                    </div>
                );
            })}
            {activeCount > 0 && (
                <button
                    onClick={handleClear}
                    className="inline-flex items-center gap-1.5 px-3 py-2 text-xs sm:py-2.5 sm:text-sm font-medium text-red-500 hover:text-red-600 transition"
                >
                    <X className="w-3.5 h-3.5" />
                    {t('Clear all')}
                </button>
            )}
        </div>
    );

    // Inline variant — bare strip of filter controls (used inside DataTable).
    if (variant === 'inline') {
        return renderInlineStrip();
    }

    // Section variant — collapsible card wrapping the inline strip (used on
    // page headers outside of DataTable). Collapsed by default; a saved open
    // preference persists via storageKey.
    if (variant === 'section') {
        return (
            <div className="rounded-xl border border-slate-200 dark:border-slate-800 bg-white dark:bg-slate-900"><div aria-hidden="true" className="h-1 bg-blue-500 rounded-t-xl" />
                <button
                    type="button"
                    onClick={() => setSectionOpen((prev) => !prev)}
                    className="w-full flex items-center justify-between gap-2 px-3 py-1.5 text-xs sm:py-2 sm:text-sm font-medium text-gray-600 dark:text-slate-300 hover:text-gray-800 dark:hover:text-slate-100 transition"
                >
                    <span className="inline-flex items-center gap-2">
                        <Funnel className="w-4 h-4 text-[#00b4a0]" />
                        {t('Filters')}
                        {activeCount > 0 && (
                            <span className="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 text-[10px] font-bold text-white bg-[#00b4a0] rounded-full">
                                {activeCount}
                            </span>
                        )}
                    </span>
                    <ChevronDown className={`w-4 h-4 transition-transform ${sectionOpen ? 'rotate-180' : ''}`} />
                </button>
                {sectionOpen && (
                    <div className="border-t border-gray-100 dark:border-slate-800 px-3 py-3">
                        {renderInlineStrip()}
                    </div>
                )}
            </div>
        );
    }

    return (
        <div className="relative" ref={ref}>
            <button
                onClick={() => setOpen(!open)}
                className={`inline-flex items-center gap-2 px-3 py-1.5 text-xs sm:py-2 sm:text-sm border rounded-lg transition ${
                    activeCount > 0
                        ? 'text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/20 border-indigo-300 dark:border-indigo-700'
                        : 'text-gray-600 dark:text-slate-300 bg-white dark:bg-slate-900 border-gray-300 dark:border-slate-700 hover:bg-gray-50 dark:hover:bg-slate-800'
                }`}
            >
                <Funnel className="w-4 h-4" />
                {t('Filter')}
                {activeCount > 0 && (
                    <span className="inline-flex items-center justify-center min-w-[18px] h-[18px] px-1 text-[10px] font-bold text-white bg-indigo-600 rounded-full">
                        {activeCount}
                    </span>
                )}
            </button>

            {open && (
                <div className="absolute end-0 mt-2 w-64 sm:w-72 bg-white dark:bg-slate-900 rounded-lg shadow-2xl border border-gray-200 dark:border-slate-800 z-[100]">
                    {/* Header */}
                    <div className="flex items-center justify-between px-3 py-2 sm:px-4 sm:py-3 border-b border-gray-100 dark:border-slate-800">
                        <span className="text-xs sm:text-sm font-semibold text-gray-700 dark:text-slate-300">{t('Filters')}</span>
                        {activeCount > 0 && (
                            <button
                                onClick={handleClear}
                                className="inline-flex items-center gap-1 text-xs text-red-500 hover:text-red-600 transition"
                            >
                                <X className="w-3 h-3" />
                                {t('Clear all')}
                            </button>
                        )}
                    </div>

                    {/* Filter groups */}
                    <div className="max-h-80 overflow-y-auto py-2">
                        {filters.map((filter) => {
                            const opts = getFilterOptions(filter);
                            const isLoading = filter.asyncOptions && asyncLoading[filter.key];
                            return (
                            <div key={filter.key} className="px-3 py-1.5 sm:px-4 sm:py-2">
                                <p className="text-[10px] sm:text-xs font-medium text-gray-500 dark:text-slate-400 uppercase tracking-wide mb-1 sm:mb-2">
                                    {t(filter.label)}
                                </p>
                                <div>
                                    {isLoading && (
                                        <div className="flex items-center gap-2 px-2 py-1 sm:py-1.5 text-xs sm:text-sm text-gray-400 dark:text-slate-500">
                                            <Loader2 className="w-3.5 h-3.5 animate-spin" />
                                            {t('Loading…')}
                                        </div>
                                    )}
                                    {!isLoading && !filter.multiple && (
                                        renderSingleSelect(filter, opts, allLabelFor(filter, t('Search {label}...', { label: t(filter.label) })))
                                    )}
                                    {!isLoading && filter.multiple && (
                                        <div className="space-y-1">
                                            {opts.length === 0 && (
                                                <p className="px-2 py-1 sm:py-1.5 text-xs sm:text-sm text-gray-400 dark:text-slate-500">{t('No options.')}</p>
                                            )}
                                            {opts.map((opt) => {
                                                const isSelected = Array.isArray(values[filter.key]) && values[filter.key].includes(opt.value);
                                                return (
                                                    <button
                                                        key={opt.value}
                                                        onClick={() => handleSelect(filter, opt.value)}
                                                        className={`w-full flex items-center gap-2 px-2 py-1 sm:py-1.5 text-xs sm:text-sm rounded-lg transition ${
                                                            isSelected
                                                                ? 'text-indigo-600 dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-900/20'
                                                                : 'text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-800'
                                                        }`}
                                                    >
                                                        <span className={`w-4 h-4 flex items-center justify-center rounded border flex-shrink-0 ${
                                                            isSelected
                                                                ? 'bg-indigo-600 border-indigo-600 text-white'
                                                                : 'border-gray-300 dark:border-slate-600'
                                                        }`}>
                                                            {isSelected && <Check className="w-3 h-3" />}
                                                        </span>
                                                        <span className="truncate">{typeof opt.label === 'string' ? t(opt.label) : opt.label}</span>
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    )}
                                </div>
                            </div>
                            );
                        })}
                    </div>
                </div>
            )}
        </div>
    );
}
