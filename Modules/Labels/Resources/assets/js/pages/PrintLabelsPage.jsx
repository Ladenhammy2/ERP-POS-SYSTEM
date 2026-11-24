import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { Search, Loader2, X, Trash2, Printer, Eye, PackageOpen } from 'lucide-react';
import { Button, FormLabel, FormSection, useCurrencyFormatter, useToast, useT } from '@shared';
import { BARCODE_TYPES } from '../lib/barcodes';
import { buildLabelsHtml, printLabels } from '../lib/printDocument';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const DEFAULT_OPTIONS = {
    show_name: true,
    show_price: true,
    show_business: true,
    show_barcode: true,
    show_code: true,
    show_brand: false,
    show_packing: false,
    show_expiry: false,
};

export default function PrintLabelsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const SHOW_OPTIONS = [
        { key: 'show_name', label: t('Product name') },
        { key: 'show_price', label: t('Product price') },
        { key: 'show_business', label: t('Business name') },
        { key: 'show_barcode', label: t('Barcode graphic') },
        { key: 'show_code', label: t('Barcode number') },
        { key: 'show_brand', label: t('Brand') },
        { key: 'show_packing', label: t('Packing date') },
        { key: 'show_expiry', label: t('Expiry date') },
    ];
    const { formatCurrency } = useCurrencyFormatter();

    const [settings, setSettings] = useState([]);
    const [meta, setMeta] = useState({ company_name: '', currency_code: '' });
    const [settingId, setSettingId] = useState(null);
    // 'AUTO' = each sticker uses the product's stored barcode_type,
    // falling back to the selected preset's symbology.
    const [barcodeType, setBarcodeType] = useState('AUTO');
    const [options, setOptions] = useState(DEFAULT_OPTIONS);

    const [items, setItems] = useState([]);
    const [query, setQuery] = useState('');
    const [results, setResults] = useState([]);
    const [searching, setSearching] = useState(false);
    const [showDropdown, setShowDropdown] = useState(false);
    const [preview, setPreview] = useState(false);
    const searchBoxRef = useRef(null);
    const searchTimerRef = useRef(null);

    const setting = useMemo(
        () => settings.find((s) => s.id === Number(settingId)) || settings[0] || null,
        [settings, settingId]
    );

    useEffect(() => {
        axios.get('labels/api/settings').then((res) => {
            const list = res.data.data || [];
            setSettings(list);
            const def = list.find((s) => s.is_default) || list[0];
            if (def) setSettingId(def.id);
        }).catch(() => toast.error(t('Failed to load label settings')));
        axios.get('labels/api/meta').then((res) => setMeta(res.data.data || {})).catch(() => {});
    }, [toast]);

    // ─── Queue handoff: product ids or a purchase/GRN to prefill ────────
    useEffect(() => {
        let raw = null;
        try { raw = JSON.parse(sessionStorage.getItem('labels:queue') || 'null'); } catch { /* ignore */ }
        if (!raw) return;
        sessionStorage.removeItem('labels:queue');

        const pushItems = (list) => setItems((prev) => {
            const existing = new Set(prev.map((i) => i.product.id));
            const merged = [...prev];
            list.forEach((i) => {
                if (!i?.product?.id) return;
                if (existing.has(i.product.id)) {
                    const idx = merged.findIndex((m) => m.product.id === i.product.id);
                    merged[idx] = { ...merged[idx], qty: (merged[idx].qty || 0) + (i.qty || 1) };
                } else {
                    merged.push({ product: i.product, qty: i.qty || 1, packing_date: i.packing_date || '', expiry_date: i.expiry_date || '' });
                }
            });
            return merged;
        });

        if (raw.purchase_id) {
            axios.get(`labels/api/purchases/${raw.purchase_id}/items`)
                .then((res) => pushItems(res.data.data?.items || []))
                .catch(() => toast.error(t('Failed to load purchase items')));
        } else if (raw.grn_id) {
            axios.get(`labels/api/grns/${raw.grn_id}/items`)
                .then((res) => pushItems(res.data.data?.items || []))
                .catch(() => toast.error(t('Failed to load GRN items')));
        } else if (Array.isArray(raw.product_ids) && raw.product_ids.length) {
            axios.get('labels/api/products/search', { params: { 'ids[]': raw.product_ids } })
                .then((res) => pushItems((res.data.data || []).map((p) => ({ product: p, qty: 1 }))))
                .catch(() => toast.error(t('Failed to load queued products')));
        }
    }, [toast]);

    // ─── Product autocomplete ──────────────────────────────────────────
    const handleSearch = useCallback((value) => {
        setQuery(value);
        if (searchTimerRef.current) clearTimeout(searchTimerRef.current);
        if (!value.trim()) {
            setResults([]);
            setShowDropdown(false);
            return;
        }
        searchTimerRef.current = setTimeout(async () => {
            setSearching(true);
            setShowDropdown(true);
            try {
                const res = await axios.get('labels/api/products/search', { params: { query: value } });
                setResults(res.data.data || []);
            } catch {
                setResults([]);
            } finally {
                setSearching(false);
            }
        }, 300);
    }, []);

    useEffect(() => {
        const onClickOutside = (e) => {
            if (searchBoxRef.current && !searchBoxRef.current.contains(e.target)) setShowDropdown(false);
        };
        document.addEventListener('mousedown', onClickOutside);
        return () => document.removeEventListener('mousedown', onClickOutside);
    }, []);

    const addProduct = (product) => {
        setItems((prev) => {
            const idx = prev.findIndex((i) => i.product.id === product.id);
            if (idx >= 0) {
                const copy = [...prev];
                copy[idx] = { ...copy[idx], qty: copy[idx].qty + 1 };
                return copy;
            }
            return [...prev, { product, qty: 1, packing_date: '', expiry_date: '' }];
        });
        setQuery('');
        setResults([]);
        setShowDropdown(false);
    };

    const updateItem = (id, patch) => setItems((prev) => prev.map((i) => (i.product.id === id ? { ...i, ...patch } : i)));
    const removeItem = (id) => setItems((prev) => prev.filter((i) => i.product.id !== id));

    // ─── Preview + print ───────────────────────────────────────────────
    const payload = useMemo(() => (setting ? {
        items,
        options: { ...options, force_barcode_type: barcodeType === 'AUTO' ? null : barcodeType },
        setting,
        meta,
        formatPrice: formatCurrency,
    } : null), [items, options, setting, barcodeType, meta, formatCurrency]);

    const previewHtml = useMemo(
        () => (preview && payload ? buildLabelsHtml(payload) : ''),
        [preview, payload]
    );

    const totalLabels = items.reduce((sum, i) => sum + (parseInt(i.qty, 10) || 0), 0);

    const doPrint = () => {
        if (!payload || totalLabels === 0) {
            toast.error(t('Add at least one product with a label quantity first.'));
            return;
        }
        const win = printLabels(payload);
        if (!win) toast.error(t('Popup blocked — allow popups for this site to print labels.'));
    };

    const canManage = permissions.includes('label.manage');

    return (
        <div className="space-y-6">
            {/* ── Section A: product selection & quantities ─────────────── */}
            <FormSection title={t('Products')} icon={PackageOpen} columns={1}>
                <div className="relative" ref={searchBoxRef}>
                    <Search className="absolute start-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                    <input
                        type="text"
                        value={query}
                        onChange={(e) => handleSearch(e.target.value)}
                        onFocus={() => { if (results.length) setShowDropdown(true); }}
                        placeholder={t('Search products by name, SKU, or barcode...')}
                        className={`${inputCls} ps-9 pe-8`}
                    />
                    {searching && <Loader2 className="absolute end-3 top-1/2 -translate-y-1/2 w-4 h-4 text-indigo-500 animate-spin" />}
                    {showDropdown && (
                        <div className="absolute z-30 left-0 right-0 mt-1 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg shadow-xl max-h-72 overflow-y-auto">
                            {results.length === 0 && !searching ? (
                                <div className="py-5 text-center text-sm text-slate-400">{t('No products found for "{query}"', { query })}</div>
                            ) : results.map((p) => (
                                <button
                                    key={p.id}
                                    type="button"
                                    onClick={() => addProduct(p)}
                                    className="w-full text-start px-3 py-2 hover:bg-slate-50 dark:hover:bg-slate-700/50 flex items-center justify-between gap-3"
                                >
                                    <span className="text-sm text-slate-700 dark:text-slate-200">{p.name}</span>
                                    <span className="text-xs text-slate-400 font-mono">{p.barcode || p.sku}</span>
                                </button>
                            ))}
                        </div>
                    )}
                </div>

                <div className="overflow-x-auto mt-3">
                    <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Barcode')}</th>
                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400 w-28">{t('No. of Labels')}</th>
                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400 w-36">{t('Packing Date')}</th>
                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400 w-36">{t('Expiry Date')}</th>
                                <th className="px-3 py-2 w-10"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {items.length === 0 ? (
                                <tr><td colSpan={6} className="px-3 py-8 text-center text-slate-400">{t('No products queued — search above, or send items from Products / a Purchase.')}</td></tr>
                            ) : items.map((item) => (
                                <tr key={item.product.id}>
                                    <td className="px-3 py-2 text-slate-700 dark:text-slate-200">
                                        {item.product.name}
                                        <span className="block text-xs text-slate-400 font-mono">{item.product.sku}</span>
                                    </td>
                                    <td className="px-3 py-2 text-slate-500 dark:text-slate-400 font-mono text-xs">{item.product.barcode || item.product.sku}</td>
                                    <td className="px-3 py-2">
                                        <input
                                            type="number" min="1" max="9999"
                                            value={item.qty}
                                            onChange={(e) => updateItem(item.product.id, { qty: e.target.value })}
                                            className={inputCls}
                                        />
                                    </td>
                                    <td className="px-3 py-2">
                                        <input
                                            type="date"
                                            value={item.packing_date || ''}
                                            onChange={(e) => updateItem(item.product.id, { packing_date: e.target.value })}
                                            className={inputCls}
                                        />
                                    </td>
                                    <td className="px-3 py-2">
                                        <input
                                            type="date"
                                            value={item.expiry_date || ''}
                                            onChange={(e) => updateItem(item.product.id, { expiry_date: e.target.value })}
                                            className={inputCls}
                                        />
                                    </td>
                                    <td className="px-3 py-2 text-end">
                                        <button type="button" onClick={() => removeItem(item.product.id)} className="text-slate-400 hover:text-red-500">
                                            <Trash2 className="w-4 h-4" />
                                        </button>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </FormSection>

            {/* ── Section B: information toggles ────────────────────────── */}
            <FormSection title={t('Information to show in labels')} icon={Eye} columns={4}>
                {SHOW_OPTIONS.map((opt) => (
                    <label key={opt.key} className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                        <input
                            type="checkbox"
                            checked={!!options[opt.key]}
                            onChange={(e) => setOptions({ ...options, [opt.key]: e.target.checked })}
                            className="w-4 h-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        {opt.label}
                    </label>
                ))}
            </FormSection>

            {/* ── Section C: layout + actions ───────────────────────────── */}
            <FormSection title={t('Paper layout')} icon={Printer} columns={3}>
                <div>
                    <FormLabel>{t('Barcode setting')}</FormLabel>
                    <select
                        value={settingId ?? ''}
                        onChange={(e) => setSettingId(Number(e.target.value))}
                        className={`${inputCls} mt-1.5`}
                    >
                        {settings.map((s) => (
                            <option key={s.id} value={s.id}>
                                {s.name}{s.is_continuous ? ` (${t('roll')})` : ''}{s.is_default ? ` — ${t('default')}` : ''}
                            </option>
                        ))}
                        {settings.length === 0 && <option value="">{t('No presets — create one in Barcode Settings')}</option>}
                    </select>
                </div>
                <div>
                    <FormLabel>{t('Barcode type')}</FormLabel>
                    <select value={barcodeType} onChange={(e) => setBarcodeType(e.target.value)} className={`${inputCls} mt-1.5`}>
                        <option value="AUTO">{t('Auto (per product / preset)')}</option>
                        {BARCODE_TYPES.map((bt) => <option key={bt.value} value={bt.value}>{t(bt.label)}</option>)}
                    </select>
                </div>
                <div className="flex items-end justify-end gap-2">
                    <Button variant="secondary" size="sm" onClick={() => setPreview((v) => !v)} disabled={!payload || totalLabels === 0}>
                        <Eye className="w-4 h-4 mr-1" /> {preview ? t('Hide Preview') : t('Preview')}
                    </Button>
                    <Button variant="primary" size="sm" onClick={doPrint} disabled={!payload || totalLabels === 0}>
                        <Printer className="w-4 h-4 mr-1" /> {t('Print')} {totalLabels > 0 ? `(${totalLabels})` : ''}
                    </Button>
                </div>
            </FormSection>

            {preview && previewHtml && (
                <FormSection title={t('Preview')} icon={Eye} columns={1}>
                    <p className="text-xs text-slate-500 mb-2">{t('Exact print output — {n} sticker(s).', { n: totalLabels })}</p>
                    <iframe
                        title="label-preview"
                        srcDoc={previewHtml}
                        className="w-full h-96 bg-white border border-slate-200 dark:border-slate-700 rounded-lg"
                    />
                </FormSection>
            )}
        </div>
    );
}
