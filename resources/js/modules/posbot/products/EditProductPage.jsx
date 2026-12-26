import React, { useEffect, useState, useMemo, useCallback, useRef } from 'react';
import axios from 'axios';
import { useToast, Button, FormContainer, FormSection, FormLabel, useCurrencyFormatter, useCompanySettings, SupplierSelect, AsyncSelect, sanitizeInteger, blockNonIntegerKeys, useT } from '../../../components/shared';
import { useEnabledModules } from '../../../navigation/enabledModules';
import {
    Package, Save, Boxes, Wrench, PackageCheck, Percent, Tag, Building2, Ruler,
} from 'lucide-react';

const emptyForm = {
    name: '',
    sku: '',
    barcode: '',
    barcode_type: 'CODE128',
    type: 'physical',
    category_id: '',
    brand_id: '',
    description: '',
    cost_price: '',
    retail_profit_percent: '',
    selling_price: '',
    wholesale_profit_percent: '',
    wholesale_price: '',
    tax_class: 'standard',
    tax_rate_id: '',
    tax_type: 'exclusive',
    tax_inclusive: false,
    wholesale_tiers: [],
    track_stock: true,
    reorder_level: '',
    reorder_quantity: '',
    unit_id: '',
    lot_batch_tracking: false,
    expiry_tracking: false,
    serial_tracking: false,
    has_variants: false,
    variant_data: [],
    modifiers: [],
    sellable_pos: true,
    sellable_online: false,
    fast_key: false,
    age_restriction: 'none',
    supplier_id: '',
    supplier_product_code: '',
    warranty_policy_id: '',
    is_active: true,
};

const productTypes = [
    { value: 'physical', label: 'Physical Stock', icon: Package, desc: 'Tangible goods with inventory tracking' },
    { value: 'service', label: 'Service / Labor', icon: Wrench, desc: 'Non-stock services or labor charges' },
    { value: 'assembly', label: 'Assembly / Kit', icon: Boxes, desc: 'Bundle of multiple products' },
    { value: 'digital', label: 'Digital', icon: PackageCheck, desc: 'Digital goods, no stock needed' },
];

const taxClasses = [
    { value: 'standard', label: 'Standard Tax' },
    { value: 'zero_rated', label: 'Zero-Rated' },
    { value: 'exempt', label: 'Exempt' },
];

const ageRestrictions = [
    { value: 'none', label: 'No Restriction' },
    { value: '18_plus', label: '18+ Required' },
    { value: '21_plus', label: '21+ Required' },
    { value: 'prescription', label: 'Prescription Required' },
];

// Fallback symbology list — the Labels module feeds the real options
// via labels/api/meta when enabled.
const FALLBACK_BARCODE_TYPES = [
    { value: 'CODE128', label: 'Code 128 (auto)' },
    { value: 'EAN13', label: 'EAN-13' },
    { value: 'UPCA', label: 'UPC-A' },
    { value: 'CODE39', label: 'Code 39' },
];

const inputCls = 'w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';
const barcodeTypeCls = 'w-36 mt-2 px-2 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';

export default function EditProductPage({ productId, onCancel }) {
    const [form, setForm] = useState(emptyForm);
    const [saving, setSaving] = useState(false);
    const [loading, setLoading] = useState(true);
    const [imageFile, setImageFile] = useState(null);
    const [imagePreview, setImagePreview] = useState('');
    const [currentImage, setCurrentImage] = useState('');
    const [removeImage, setRemoveImage] = useState(false);
    const imageInputRef = useRef(null);
    const [attributes, setAttributes] = useState([]);
    const [selectedAttrIds, setSelectedAttrIds] = useState([]);
    const [variantRows, setVariantRows] = useState([]);
    const [weightedAverageCost, setWeightedAverageCost] = useState(0);
    const dataLoaded = useRef(false);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';
    const enabledModules = useEnabledModules();
    const [barcodeTypes, setBarcodeTypes] = useState(FALLBACK_BARCODE_TYPES);
    const [taxRates, setTaxRates] = useState([]);

    // Configured tax rates for the default-tax picker.
    useEffect(() => {
        axios.get('api/tax-rates/search')
            .then((res) => setTaxRates(res.data.data || []))
            .catch(() => {});
    }, []);

    // Barcode-type options come from the Labels module's settings while it
    // is enabled; the static fallback keeps this form working without it.
    useEffect(() => {
        if (!enabledModules?.includes('Labels')) return;
        axios.get('labels/api/meta').then((res) => {
            const d = res.data?.data || {};
            if (Array.isArray(d.barcode_types) && d.barcode_types.length) setBarcodeTypes(d.barcode_types);
        }).catch(() => {});
    }, [enabledModules]);

    useEffect(() => {
        if (!productId) return;
        const fetchAll = async () => {
            try {
                const [prodRes, attrRes] = await Promise.all([
                    axios.get(`api/products/${productId}`),
                    axios.get('api/product-attributes/options'),
                ]);
                const p = prodRes.data.data;
                setWeightedAverageCost(parseFloat(p.weighted_average_cost) || 0);
                setForm({
                    name: p.name || '',
                    sku: p.sku || '',
                    barcode: p.barcode || '',
                    barcode_type: p.barcode_type || 'CODE128',
                    type: p.type || 'physical',
                    category_id: p.category_id || '',
                    brand_id: p.brand_id || '',
                    description: p.description || '',
                    cost_price: p.cost_price ?? '',
                    retail_profit_percent: p.retail_profit_percent ?? '',
                    selling_price: p.selling_price ?? '',
                    wholesale_profit_percent: p.wholesale_profit_percent ?? '',
                    wholesale_price: p.wholesale_price ?? '',
                    tax_class: p.tax_class || 'standard',
                    tax_rate_id: p.tax_rate_id ? String(p.tax_rate_id) : '',
                    tax_type: p.tax_type || (p.tax_inclusive ? 'inclusive' : 'exclusive'),
                    tax_inclusive: p.tax_inclusive ?? false,
                    wholesale_tiers: p.wholesale_tiers || [],
                    track_stock: p.track_stock ?? true,
                    reorder_level: p.reorder_level ?? '',
                    reorder_quantity: p.reorder_quantity ?? '',
                    unit_id: p.unit_id || '',
                    lot_batch_tracking: p.lot_batch_tracking ?? false,
                    expiry_tracking: p.expiry_tracking ?? false,
                    serial_tracking: p.serial_tracking ?? false,
                    has_variants: p.has_variants ?? false,
                    variant_data: p.variant_data || [],
                    modifiers: p.modifiers || [],
                    sellable_pos: p.sellable_pos ?? true,
                    sellable_online: p.sellable_online ?? false,
                    fast_key: p.fast_key ?? false,
                    age_restriction: p.age_restriction || 'none',
                    supplier_id: p.supplier_id || '',
                    supplier_product_code: p.supplier_product_code || '',
                    warranty_policy_id: p.warranty_policy_id || '',
                    is_active: p.is_active ?? true,
                });
                setCurrentImage(p.image || '');
                setAttributes(attrRes.data.data);

                if (p.has_variants && Array.isArray(p.variant_data) && p.variant_data.length > 0) {
                    setVariantRows(p.variant_data.map((v) => ({
                        ...v,
                        sku: v.sku || '',
                        barcode: v.barcode || '',
                        cost_price: v.cost_price ?? '',
                        retail_profit_percent: v.retail_profit_percent ?? '',
                        wholesale_profit_percent: v.wholesale_profit_percent ?? '',
                        retail_price: v.retail_price ?? '',
                        wholesale_price: v.wholesale_price ?? '',
                    })));
                    const attrIds = new Set();
                    p.variant_data.forEach((v) => {
                        if (Array.isArray(v.attributes)) {
                            v.attributes.forEach((a) => attrIds.add(a.attrId));
                        }
                    });
                    setSelectedAttrIds([...attrIds]);
                }
            } catch {
                toast.error(t('Failed to load product data'));
            } finally {
                setLoading(false);
                dataLoaded.current = true;
            }
        };
        fetchAll();
    }, [productId]);

    // Live price calculations
    const costNum = parseFloat(form.cost_price) || 0;
    const retailPct = parseFloat(form.retail_profit_percent) || 0;
    const wholesalePct = parseFloat(form.wholesale_profit_percent) || 0;
    const sellingPrice = useMemo(() => toFixed(costNum * (1 + retailPct / 100)), [costNum, retailPct, toFixed]);
    const wholesalePrice = useMemo(() => toFixed(costNum * (1 + wholesalePct / 100)), [costNum, wholesalePct, toFixed]);

    useEffect(() => {
        setForm((prev) => ({ ...prev, selling_price: sellingPrice, wholesale_price: wholesalePrice }));
    }, [sellingPrice, wholesalePrice]);

    const set = useCallback((field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    }, []);

    // Variant matrix generation
    const selectedAttributes = useMemo(() => attributes.filter((a) => selectedAttrIds.includes(a.id)), [attributes, selectedAttrIds]);
    const variantCombinations = useMemo(() => {
        if (selectedAttributes.length === 0) return [];
        const valueLists = selectedAttributes.map((attr) =>
            (attr.values || []).filter((v) => v.is_active).map((v) => ({
                attrId: attr.id, attrName: attr.name, value: v.value, code: v.code,
            }))
        );
        if (valueLists.some((l) => l.length === 0)) return [];
        const combine = (lists, prefix = []) => {
            if (lists.length === 0) return [prefix];
            const [first, ...rest] = lists;
            return first.flatMap((v) => combine(rest, [...prefix, v]));
        };
        return combine(valueLists);
    }, [selectedAttributes]);

    // Auto-generate variant rows with incremental SKUs when combinations or main SKU change
    // (only if variantRows doesn't already have data for these combinations)
    useEffect(() => {
        if (variantCombinations.length === 0) {
            if (variantRows.length > 0) setVariantRows([]);
            return;
        }
        // Only regenerate if the number of combinations doesn't match existing rows
        // (i.e., attributes were changed after initial load)
        if (variantRows.length === variantCombinations.length) return;
        setVariantRows(variantCombinations.map((combo, idx) => {
            const existing = variantRows.find((r) =>
                r.attributes && r.attributes.length === combo.length &&
                r.attributes.every((a, i) => a.attrId === combo[i].attrId && a.value === combo[i].value)
            );
            return existing || {
                attributes: combo,
                sku: form.sku ? `${form.sku}-${idx + 1}` : '',
                barcode: '',
                cost_price: form.cost_price || '',
                retail_profit_percent: form.retail_profit_percent || '',
                wholesale_profit_percent: form.wholesale_profit_percent || '',
                retail_price: '',
                wholesale_price: '',
            };
        }));
    }, [variantCombinations, form.sku]);

    // Auto-calculate variant prices from each row's own cost price and profit percentages
    // Also fires when base values change (form.cost_price etc. are in deps)
    useEffect(() => {
        if (variantRows.length === 0) return;
        setVariantRows((prev) => prev.map((row) => {
            const cost = parseFloat(row.cost_price) || 0;
            const retailPctVal = parseFloat(row.retail_profit_percent) || 0;
            const wholesalePctVal = parseFloat(row.wholesale_profit_percent) || 0;
            return {
                ...row,
                retail_price: toFixed(cost * (1 + retailPctVal / 100)),
                wholesale_price: toFixed(cost * (1 + wholesalePctVal / 100)),
            };
        }));
    }, [variantRows.map((r) => `${r.cost_price}|${r.retail_profit_percent}|${r.wholesale_profit_percent}`).join(','), form.cost_price, form.retail_profit_percent, form.wholesale_profit_percent, toFixed]);

    // Sync base cost/profit values into variant rows when base fields change (skip on initial load)
    const lastBaseKey = useRef('');
    useEffect(() => {
        if (!dataLoaded.current || variantRows.length === 0) return;
        const currentBaseKey = `${form.cost_price}|${form.retail_profit_percent}|${form.wholesale_profit_percent}`;
        if (currentBaseKey === lastBaseKey.current) return;
        lastBaseKey.current = currentBaseKey;
        setVariantRows((prev) => prev.map((row) => ({
            ...row,
            cost_price: form.cost_price || '',
            retail_profit_percent: form.retail_profit_percent || '',
            wholesale_profit_percent: form.wholesale_profit_percent || '',
        })));
    }, [form.cost_price, form.retail_profit_percent, form.wholesale_profit_percent]);

    const handleImagePick = (e) => {
        const file = e.target.files?.[0];
        if (!file) return;
        if (!file.type.startsWith('image/')) {
            toast.error(t('Please choose an image file'));
            e.target.value = '';
            return;
        }
        if (file.size > 4 * 1024 * 1024) {
            toast.error(t('Image must be 4MB or smaller'));
            e.target.value = '';
            return;
        }
        if (imagePreview.startsWith('blob:')) URL.revokeObjectURL(imagePreview);
        setImageFile(file);
        setImagePreview(URL.createObjectURL(file));
        setRemoveImage(false);
    };

    const clearImage = () => {
        if (imagePreview.startsWith('blob:')) URL.revokeObjectURL(imagePreview);
        setImageFile(null);
        setImagePreview('');
        setRemoveImage(true);
        if (imageInputRef.current) imageInputRef.current.value = '';
    };

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error(t('Product name is required'));
            return;
        }
        setSaving(true);
        try {
            const payload = { ...form };
            payload.remove_image = removeImage;
            if (form.has_variants && variantRows.length > 0) {
                payload.variant_data = variantRows;
            }
            // Empty selection must persist as NULL — dropping the key would
            // silently keep the previously assigned rate.
            payload.tax_rate_id = payload.tax_rate_id === '' || payload.tax_rate_id === undefined ? null : payload.tax_rate_id;
            ['category_id', 'brand_id', 'unit_id', 'supplier_id', 'warranty_policy_id',
             'reorder_level', 'reorder_quantity',
             'cost_price', 'retail_profit_percent', 'wholesale_profit_percent'].forEach((f) => {
                if (payload[f] === '' || payload[f] === undefined) delete payload[f];
            });
            if (imageFile) {
                // PHP can't parse multipart PUT — POST + _method spoof instead.
                const fd = new FormData();
                const append = (key, val) => {
                    if (val === undefined || val === null) return;
                    if (Array.isArray(val) || (typeof val === 'object' && !(val instanceof File))) {
                        Object.entries(val).forEach(([k, v]) => append(`${key}[${k}]`, v));
                    } else if (typeof val === 'boolean') {
                        fd.append(key, val ? '1' : '0');
                    } else {
                        fd.append(key, val);
                    }
                };
                Object.entries(payload).forEach(([k, v]) => append(k, v));
                fd.append('image_file', imageFile);
                fd.append('_method', 'PUT');
                await axios.post(`api/products/${productId}`, fd);
            } else {
                await axios.put(`api/products/${productId}`, payload);
            }
            toast.success(t('Product updated successfully'));
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update product'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={t('Edit Product')}
            description="Update product information, pricing, inventory, and POS settings."
            onBack={onCancel}
            backLabel="Back to Products"
            loading={loading}
        >
            <form onSubmit={handleSave} className="space-y-6">
                {/* Section 1: Basic Product Information */}
                <FormSection title="1. Basic Product Information" columns={2}>
                    <div className="sm:col-span-2">
                        <FormLabel>Product Name *</FormLabel>
                        <input type="text" required value={form.name} onChange={(e) => set('name', e.target.value)}
                            className={inputCls} placeholder={t('e.g. Wireless Mouse')} />
                    </div>
                    <div>
                        <FormLabel>SKU</FormLabel>
                        <input type="text" value={form.sku || '—'} readOnly className={inputClsRo} />
                    </div>
                    <div>
                        <FormLabel>{t('Barcode / UPC / EAN')}</FormLabel>
                        <div className="flex gap-2">
                            <input type="text" value={form.barcode} onChange={(e) => set('barcode', e.target.value)}
                                className={`${inputCls} flex-1`} placeholder={t('e.g. 8901234567890')} />
                            <select value={form.barcode_type} onChange={(e) => set('barcode_type', e.target.value)}
                                className={barcodeTypeCls} title={t('Barcode symbology')}>
                                {barcodeTypes.map((bt) => <option key={bt.value} value={bt.value}>{t(bt.label)}</option>)}
                            </select>
                        </div>
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Product Type')}</FormLabel>
                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 mt-2">
                            {productTypes.map((opt) => {
                                const Icon = opt.icon;
                                const selected = form.type === opt.value;
                                return (
                                    <button key={opt.value} type="button" onClick={() => set('type', opt.value)}
                                        className={`flex flex-col items-center gap-2 p-3 rounded-lg border-2 transition-all text-center ${selected ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20' : 'border-slate-200 dark:border-slate-700 hover:border-slate-300 dark:hover:border-slate-600'}`}>
                                        <Icon className={`w-5 h-5 ${selected ? 'text-indigo-500' : 'text-slate-400'}`} />
                                        <span className={`text-xs font-medium ${selected ? 'text-indigo-600 dark:text-indigo-400' : 'text-slate-600 dark:text-slate-400'}`}>{t(opt.label)}</span>
                                    </button>
                                );
                            })}
                        </div>
                    </div>
                    <div>
                        <FormLabel>{t('Category')}</FormLabel>
                        <AsyncSelect
                            value={form.category_id}
                            onChange={(val) => set('category_id', val)}
                            endpoint="api/product-categories/search"
                            resolveEndpoint={(id) => `api/product-categories/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(c) => c.name || `#${c.id}`}
                            itemSublabel={(c) => c.code || null}
                            icon={Tag}
                            placeholder={t('Select category...')}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Brand / Manufacturer')}</FormLabel>
                        <AsyncSelect
                            value={form.brand_id}
                            onChange={(val) => set('brand_id', val)}
                            endpoint="api/product-brands/search"
                            resolveEndpoint={(id) => `api/product-brands/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(b) => b.name || `#${b.id}`}
                            itemSublabel={(b) => [b.code, b.country].filter(Boolean).join(' · ') || null}
                            icon={Building2}
                            placeholder={t('Select brand...')}
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Description / Notes')}</FormLabel>
                        <textarea rows="3" value={form.description} onChange={(e) => set('description', e.target.value)}
                            className={inputCls} placeholder={t('Internal staff notes or customer-facing product specs...')} />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Product Image')}</FormLabel>
                        <div className="mt-2 flex items-center gap-3">
                            {(imagePreview || currentImage) ? (
                                <img src={imagePreview || currentImage} alt={t('Product preview')}
                                    className="w-16 h-16 rounded-lg object-cover border border-slate-200 dark:border-slate-700" />
                            ) : (
                                <div className="w-16 h-16 rounded-lg border border-dashed border-slate-300 dark:border-slate-600 flex items-center justify-center text-slate-400">
                                    <Package size={20} />
                                </div>
                            )}
                            <input type="file" accept="image/jpeg,image/png,image/webp,image/gif"
                                ref={imageInputRef} onChange={handleImagePick} className="hidden" />
                            <Button type="button" variant="secondary" onClick={() => imageInputRef.current?.click()}>
                                {imagePreview || currentImage ? t('Change Image') : t('Choose File')}
                            </Button>
                            {(imagePreview || currentImage) && (
                                <button type="button" onClick={clearImage}
                                    className="text-xs text-red-500 hover:text-red-600">
                                    {t('Remove')}
                                </button>
                            )}
                        </div>
                        <p className="mt-1.5 text-xs text-slate-500 dark:text-slate-400">{t('JPG, PNG, WEBP or GIF — max 4MB.')}</p>
                    </div>
                </FormSection>

                {/* Section 2: Pricing & Tax */}
                <FormSection title="2. Pricing & Tax Structure" columns={2}>
                    <div>
                        <FormLabel>{t('Cost Price (COGS)')}</FormLabel>
                        <input type="number" step="any" min="0" value={form.cost_price} onChange={(e) => set('cost_price', e.target.value)}
                            className={inputCls} placeholder="0.00" />
                        {weightedAverageCost > 0 && (
                            <p className="mt-1 text-xs text-indigo-500 dark:text-indigo-400">
                                {t('Weighted Avg Cost: {cost}', { cost: formatCurrency(weightedAverageCost, currencyCode) })}
                            </p>
                        )}
                    </div>
                    <div>
                        <FormLabel>{t('Tax Class')}</FormLabel>
                        <select value={form.tax_class} onChange={(e) => set('tax_class', e.target.value)} className={inputCls}>
                            {taxClasses.map((tc) => (
                                <option key={tc.value} value={tc.value}>{t(tc.label)}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Default Tax Rate')}</FormLabel>
                        <select value={form.tax_rate_id} onChange={(e) => set('tax_rate_id', e.target.value)} className={inputCls}>
                            <option value="">{t('No tax')}</option>
                            {taxRates.map((rate) => (
                                <option key={rate.id} value={String(rate.id)}>{rate.name} ({rate.rate}%)</option>
                            ))}
                        </select>
                        {form.tax_rate_id && !taxRates.some((t) => String(t.id) === form.tax_rate_id) && (
                            <p className="text-xs text-amber-500 mt-1">{t('Stored rate is inactive or removed — saving will clear it.')}</p>
                        )}
                    </div>
                    <div>
                        <FormLabel>{t('Tax Type')}</FormLabel>
                        <select
                            value={form.tax_type}
                            onChange={(e) => setForm((prev) => ({ ...prev, tax_type: e.target.value, tax_inclusive: e.target.value === 'inclusive' }))}
                            className={inputCls}
                        >
                            <option value="exclusive">{t('Exclusive — tax added on top of price')}</option>
                            <option value="inclusive">{t('Inclusive — price already includes tax')}</option>
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Retail Profit %')}</FormLabel>
                        <div className="relative">
                            <input type="number" step="any" min="0" value={form.retail_profit_percent} onChange={(e) => set('retail_profit_percent', e.target.value)}
                                className={inputCls} placeholder={t('e.g. 25')} />
                            <Percent className="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                        </div>
                    </div>
                    <div>
                        <FormLabel>Selling Price (Retail) — Auto-calculated</FormLabel>
                        <input type="text" value={sellingPrice > 0 ? formatCurrency(sellingPrice, currencyCode) : '—'} readOnly className={inputClsRo} />
                    </div>
                    <div>
                        <FormLabel>{t('Wholesale Profit %')}</FormLabel>
                        <div className="relative">
                            <input type="number" step="any" min="0" value={form.wholesale_profit_percent} onChange={(e) => set('wholesale_profit_percent', e.target.value)}
                                className={inputCls} placeholder={t('e.g. 15')} />
                            <Percent className="absolute right-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400" />
                        </div>
                    </div>
                    <div>
                        <FormLabel>Wholesale Price — Auto-calculated</FormLabel>
                        <input type="text" value={wholesalePrice > 0 ? formatCurrency(wholesalePrice, currencyCode) : '—'} readOnly className={inputClsRo} />
                    </div>
                </FormSection>

                {/* Section 3: Inventory & Stock Tracking */}
                <FormSection title="3. Inventory & Stock Tracking" columns={2}>
                    <div className="sm:col-span-2">
                        <div className="flex items-center gap-3">
                            <input type="checkbox" id="edit_track_stock" checked={form.track_stock} onChange={(e) => set('track_stock', e.target.checked)}
                                className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                            <label htmlFor="edit_track_stock" className="text-sm text-slate-700 dark:text-slate-300">
                                {t('Track stock quantity for this product')}
                            </label>
                        </div>
                    </div>
                    {form.track_stock && (
                        <>
                            <div>
                                <FormLabel>{t('Reorder Level (Low Stock Threshold)')}</FormLabel>
                                <input type="number" step="1" min="0" value={form.reorder_level} onChange={(e) => set('reorder_level', sanitizeInteger(e.target.value))} onKeyDown={blockNonIntegerKeys}
                                    className={inputCls} placeholder={t('e.g. 10')} />
                            </div>
                            <div>
                                <FormLabel>{t('Reorder Quantity')}</FormLabel>
                                <input type="number" step="1" min="0" value={form.reorder_quantity} onChange={(e) => set('reorder_quantity', sanitizeInteger(e.target.value))} onKeyDown={blockNonIntegerKeys}
                                    className={inputCls} placeholder={t('e.g. 50')} />
                            </div>
                            <div>
                                <FormLabel>{t('Unit of Measure (UOM)')}</FormLabel>
                                <AsyncSelect
                                    value={form.unit_id}
                                    onChange={(val) => set('unit_id', val)}
                                    endpoint="api/product-units/search"
                                    resolveEndpoint={(id) => `api/product-units/${id}/lookup`}
                                    valueKey="id"
                                    itemLabel={(u) => u.name || `#${u.id}`}
                                    itemSublabel={(u) => u.short_name || u.code || null}
                                    icon={Ruler}
                                    placeholder={t('Select unit...')}
                                />
                            </div>
                            <div>
                                <div className="flex items-center gap-3">
                                    <input type="checkbox" id="edit_lot_batch" checked={form.lot_batch_tracking} onChange={(e) => set('lot_batch_tracking', e.target.checked)}
                                        className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                                    <label htmlFor="edit_lot_batch" className="text-sm text-slate-700 dark:text-slate-300">{t('Lot / Batch Tracking')}</label>
                                </div>
                            </div>
                            <div>
                                <div className="flex items-center gap-3">
                                    <input type="checkbox" id="edit_expiry_track" checked={form.expiry_tracking} onChange={(e) => set('expiry_tracking', e.target.checked)}
                                        className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                                    <label htmlFor="edit_expiry_track" className="text-sm text-slate-700 dark:text-slate-300">{t('Expiry Date Tracking')}</label>
                                </div>
                            </div>
                            <div className="sm:col-span-2">
                                <div className="flex items-center gap-3">
                                    <input type="checkbox" id="edit_serial_track" checked={form.serial_tracking} onChange={(e) => set('serial_tracking', e.target.checked)}
                                        className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                                    <label htmlFor="edit_serial_track" className="text-sm text-slate-700 dark:text-slate-300">
                                        {t('Serial Number Tracking (scan/enter at checkout)')}
                                    </label>
                                </div>
                            </div>
                        </>
                    )}
                </FormSection>

                {/* Section 4: Product Variants & Modifiers */}
                <FormSection title="4. Product Variants & Modifiers" columns={1}>
                    <div className="sm:col-span-1">
                        <div className="flex items-center gap-3 mb-4">
                            <input type="checkbox" id="edit_has_variants" checked={form.has_variants} onChange={(e) => set('has_variants', e.target.checked)}
                                className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                            <label htmlFor="edit_has_variants" className="text-sm text-slate-700 dark:text-slate-300">
                                {t('This product has variants (e.g. Size, Color)')}
                            </label>
                        </div>
                    </div>
                    {form.has_variants && (
                        <div className="sm:col-span-1 space-y-4">
                            <div>
                                <FormLabel>{t('Select Attributes for Variant Matrix')}</FormLabel>
                                <div className="flex flex-wrap gap-2 mt-2">
                                    {attributes.filter((a) => a.is_active).map((attr) => {
                                        const selected = selectedAttrIds.includes(attr.id);
                                        return (
                                            <button key={attr.id} type="button"
                                                onClick={() => setSelectedAttrIds((prev) => selected ? prev.filter((id) => id !== attr.id) : [...prev, attr.id])}
                                                className={`px-3 py-1.5 rounded-lg border-2 text-sm transition-all ${selected ? 'border-indigo-500 bg-indigo-50 dark:bg-indigo-900/20 text-indigo-600 dark:text-indigo-400' : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-400 hover:border-slate-300'}`}>
                                                {attr.name} ({(attr.values || []).filter((v) => v.is_active).length})
                                            </button>
                                        );
                                    })}
                                    {attributes.filter((a) => a.is_active).length === 0 && (
                                        <p className="text-sm text-slate-400">{t('No attributes available. Create attributes first in the Variations page.')}</p>
                                    )}
                                </div>
                            </div>
                            {variantRows.length > 0 && (
                                <div className="overflow-x-auto">
                                    <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                                            <tr>
                                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Variant')}</th>
                                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('SKU')}</th>
                                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Barcode')}</th>
                                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Cost Price')}</th>
                                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Retail %')}</th>
                                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Retail Price')}</th>
                                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Wholesale %')}</th>
                                                <th className="px-3 py-2 text-start font-medium text-slate-500 dark:text-slate-400">{t('Wholesale Price')}</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                                            {variantRows.map((row, idx) => (
                                                <tr key={idx}>
                                                    <td className="px-3 py-2 text-slate-700 dark:text-slate-300">
                                                        {row.attributes.map((c) => `${c.attrName}: ${c.value}`).join(', ')}
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <input type="text" value={row.sku} readOnly className="w-full px-2 py-1 rounded border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400 cursor-not-allowed" />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <input type="text" value={row.barcode} onChange={(e) => setVariantRows((prev) => prev.map((r, i) => i === idx ? { ...r, barcode: e.target.value } : r))} placeholder={t('Barcode')} className="w-full px-2 py-1 rounded border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs" />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <input type="number" step="any" min="0" value={row.cost_price} onChange={(e) => setVariantRows((prev) => prev.map((r, i) => i === idx ? { ...r, cost_price: e.target.value } : r))} placeholder="0.00" className="w-20 px-2 py-1 rounded border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs" />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <input type="number" step="any" min="0" value={row.retail_profit_percent} onChange={(e) => setVariantRows((prev) => prev.map((r, i) => i === idx ? { ...r, retail_profit_percent: e.target.value } : r))} placeholder="0" className="w-16 px-2 py-1 rounded border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs" />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <input type="text" value={row.retail_price ? formatCurrency(row.retail_price, currencyCode) : '—'} readOnly className="w-full px-2 py-1 rounded border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400 cursor-not-allowed" />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <input type="number" step="any" min="0" value={row.wholesale_profit_percent} onChange={(e) => setVariantRows((prev) => prev.map((r, i) => i === idx ? { ...r, wholesale_profit_percent: e.target.value } : r))} placeholder="0" className="w-16 px-2 py-1 rounded border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs" />
                                                    </td>
                                                    <td className="px-3 py-2">
                                                        <input type="text" value={row.wholesale_price ? formatCurrency(row.wholesale_price, currencyCode) : '—'} readOnly className="w-full px-2 py-1 rounded border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-xs text-slate-500 dark:text-slate-400 cursor-not-allowed" />
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                    <p className="text-xs text-slate-400 mt-2">{t('{count} variant(s)', { count: variantRows.length })}</p>
                                </div>
                            )}
                        </div>
                    )}
                </FormSection>

                {/* Section 5: POS & Channel Settings */}
                <FormSection title="5. POS & Channel Settings" columns={1}>
                    <div className="flex items-center gap-3">
                        <input type="checkbox" id="edit_sellable_pos" checked={form.sellable_pos} onChange={(e) => set('sellable_pos', e.target.checked)}
                            className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                        <label htmlFor="edit_sellable_pos" className="text-sm text-slate-700 dark:text-slate-300">{t('Sellable on POS terminals')}</label>
                    </div>
                    <div className="flex items-center gap-3">
                        <input type="checkbox" id="edit_sellable_online" checked={form.sellable_online} onChange={(e) => set('sellable_online', e.target.checked)}
                            className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                        <label htmlFor="edit_sellable_online" className="text-sm text-slate-700 dark:text-slate-300">{t('Sellable online / E-commerce')}</label>
                    </div>
                    <div className="flex items-center gap-3">
                        <input type="checkbox" id="edit_fast_key" checked={form.fast_key} onChange={(e) => set('fast_key', e.target.checked)}
                            className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                        <label htmlFor="edit_fast_key" className="text-sm text-slate-700 dark:text-slate-300">{t('Pin to POS fast keys / quick grid')}</label>
                    </div>
                    <div>
                        <FormLabel>{t('Age / Regulatory Restriction')}</FormLabel>
                        <select value={form.age_restriction} onChange={(e) => set('age_restriction', e.target.value)} className={inputCls}>
                            {ageRestrictions.map((a) => (
                                <option key={a.value} value={a.value}>{t(a.label)}</option>
                            ))}
                        </select>
                    </div>
                </FormSection>

                {/* Section 6: Supplier & Procurement */}
                <FormSection title="6. Supplier & Procurement" columns={2}>
                    <div>
                        <FormLabel>{t('Primary Supplier / Vendor')}</FormLabel>
                        <SupplierSelect
                            value={form.supplier_id}
                            onChange={(val) => set('supplier_id', val)}
                            valueKey="id"
                            placeholder={t('Select supplier...')}
                        />
                    </div>
                    <div>
                        <FormLabel>Supplier Product Code / Part #</FormLabel>
                        <input type="text" value={form.supplier_product_code} onChange={(e) => set('supplier_product_code', e.target.value)}
                            className={inputCls} placeholder={t('e.g. VENDOR-SKU-123')} />
                    </div>
                    <div className="sm:col-span-2">
                        <FormLabel>{t('Warranty Policy')}</FormLabel>
                        <AsyncSelect
                            endpoint="api/warranty-policies/search"
                            resolveEndpoint={(id) => `api/warranty-policies/${id}/lookup`}
                            valueKey="id"
                            itemLabel={(w) => w.name || `#${w.id}`}
                            itemSublabel={(w) => [w.duration_value, w.duration_unit].filter(Boolean).join(' ') || null}
                            placeholder={t('No warranty')}
                            value={form.warranty_policy_id}
                            onChange={(val) => set('warranty_policy_id', val)}
                        />
                    </div>
                </FormSection>

                {/* Active toggle + Actions */}
                <div className="flex items-center gap-3 pt-2">
                    <input type="checkbox" id="edit_prod_active" checked={form.is_active} onChange={(e) => set('is_active', e.target.checked)}
                        className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500" />
                    <label htmlFor="edit_prod_active" className="text-sm text-slate-700 dark:text-slate-300">{t('Active')}</label>
                </div>

                <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                    <Button type="button" variant="danger_outline" onClick={onCancel}>{t('Cancel')}</Button>
                    <Button type="submit" variant="primary" disabled={saving}>
                        <Save className="w-4 h-4 mr-1" />
                        {saving ? t('Saving...') : t('Update Product')}
                    </Button>
                </div>
            </form>
        </FormContainer>
    );
}
