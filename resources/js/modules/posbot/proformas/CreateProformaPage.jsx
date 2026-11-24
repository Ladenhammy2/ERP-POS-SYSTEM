import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, useT, Button, FormContainer, FormSection, CartTable, Modal, useCurrencyFormatter, useCompanySettings, useDateFormatter, DateChooser, CustomerSelect, AsyncSelect, sanitizeInteger, blockNonIntegerKeys,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import { toastLoadError } from '../../../lib/loadError';
import {
    Save, Hash, Calendar, Users, FileText, Package,
    Calculator, AlertCircle, Send, Percent, UserCog, Truck, GitBranch,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

const DISCOUNT_TYPE_OPTIONS = [
    { value: 'NONE', label: t('None') },
    { value: 'FIXED', label: t('Fixed') },
    { value: 'PERCENTAGE', label: t('Percentage (%)') },
];

function emptyRow() {
    return {
        product_id: '',
        product_name: '',
        product_sku: '',
        available_qty: 0,
        track_stock: false,
        out_of_stock: false,
        quantity: '',
        unit_price: '',
        discount_type: 'NONE',
        discount_value: '',
        tax_rate_id: '',
        tax_rate: '0',
        tax_type: 'exclusive',
        notes: '',
    };
}

function calcLine(row) {
    const qty = parseFloat(row.quantity) || 0;
    const unitPrice = parseFloat(row.unit_price) || 0;
    const grossBase = qty * unitPrice;
    const discValue = parseFloat(row.discount_value) || 0;
    const discType = row.discount_type;

    let discountAmount = 0;
    if (discType === 'PERCENTAGE') {
        discountAmount = Math.min(grossBase, grossBase * (discValue / 100));
    } else if (discType === 'FIXED') {
        discountAmount = Math.min(grossBase, discValue);
    }

    const netBase = grossBase - discountAmount;
    const taxRate = parseFloat(row.tax_rate) || 0;
    const taxAmount = row.tax_type === 'inclusive' && taxRate > 0
        ? netBase - (netBase / (1 + taxRate / 100))
        : netBase * (taxRate / 100);
    const lineTotal = row.tax_type === 'inclusive' ? netBase : netBase + taxAmount;

    return { grossBase, discountAmount, netBase, taxAmount, lineTotal };
}

function ItemEditModal({ item, formatCurrency, currencyCode, onClose, onSave }) {
    const t = useT();
    const [unitPrice, setUnitPrice] = useState(item.unit_price || '');
    const [discountType, setDiscountType] = useState(item.discount_type || 'NONE');
    const [discountValue, setDiscountValue] = useState(item.discount_value || '');
    const [notes, setNotes] = useState(item.notes || '');

    const qty = parseFloat(item.quantity) || 0;
    const price = parseFloat(unitPrice) || 0;
    const gross = qty * price;
    let discountAmount = 0;
    if (discountType === 'PERCENTAGE') {
        discountAmount = Math.min(gross, gross * ((parseFloat(discountValue) || 0) / 100));
    } else if (discountType === 'FIXED') {
        discountAmount = Math.min(gross, parseFloat(discountValue) || 0);
    }
    const netBase = gross - discountAmount;
    const taxRate = parseFloat(item.tax_rate) || 0;
    const taxAmount = item.tax_type === 'inclusive' && taxRate > 0
        ? netBase - (netBase / (1 + taxRate / 100))
        : netBase * (taxRate / 100);
    const lineTotal = item.tax_type === 'inclusive' ? netBase : netBase + taxAmount;

    return (
        <Modal isOpen={true} onClose={onClose} title={t('Edit Item')} size="md">
            <div className="space-y-4">
                <div className="p-3 rounded-lg bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700">
                    <p className="font-medium text-slate-700 dark:text-slate-200">{item.product_name}</p>
                    {item.product_sku && (
                        <p className="text-xs text-slate-400 mt-0.5">{t('SKU: {sku}', { sku: item.product_sku })}</p>
                    )}
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        {t('Qty:')} <span className="font-medium">{qty}</span>
                    </p>
                </div>
                <div>
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">{t('Unit Price')}</label>
                    <input
                        type="number"
                        step="0.01"
                        min="0"
                        value={unitPrice}
                        onChange={(e) => setUnitPrice(e.target.value)}
                        className="w-full px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        placeholder="0.00"
                    />
                </div>
                <div>
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">{t('Discount Type')}</label>
                    <div className="grid grid-cols-3 gap-2">
                        {DISCOUNT_TYPE_OPTIONS.map((option) => (
                            <button
                                key={option.value}
                                type="button"
                                onClick={() => setDiscountType(option.value)}
                                className={`px-3 py-2 text-sm font-medium rounded-lg border transition ${discountType === option.value ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700'}`}
                            >
                                {t(option.label)}
                            </button>
                        ))}
                    </div>
                </div>
                {discountType !== 'NONE' && (
                    <div>
                        <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">
                            {t('Discount Value')} {discountType === 'PERCENTAGE' ? '(%)' : `(${currencyCode || ''})`}
                        </label>
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            value={discountValue}
                            onChange={(e) => setDiscountValue(e.target.value)}
                            className="w-full px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                            placeholder="0.00"
                        />
                    </div>
                )}
                <div>
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">{t('Note')}</label>
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={2}
                        className="w-full px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500 resize-none"
                        placeholder={t('Add a note for this item...')}
                    />
                </div>
                <div className="p-3 rounded-lg bg-indigo-50 dark:bg-indigo-900/20 border border-indigo-200 dark:border-indigo-800 space-y-1">
                    <div className="flex justify-between text-xs">
                        <span className="text-slate-500 dark:text-slate-400">{t('Gross')}</span>
                        <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(gross, currencyCode)}</span>
                    </div>
                    {discountAmount > 0 && (
                        <div className="flex justify-between text-xs">
                            <span className="text-slate-500 dark:text-slate-400">{t('Discount')}</span>
                            <span className="font-medium text-red-600 dark:text-red-400">-{formatCurrency(discountAmount, currencyCode)}</span>
                        </div>
                    )}
                    {taxAmount > 0 && (
                        <div className="flex justify-between text-xs">
                            <span className="text-slate-500 dark:text-slate-400">{t('Tax ({rate}%)', { rate: taxRate })}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(taxAmount, currencyCode)}</span>
                        </div>
                    )}
                    <div className="flex justify-between text-sm pt-1 border-t border-indigo-200 dark:border-indigo-800">
                        <span className="font-medium text-slate-700 dark:text-slate-200">{t('Line Total')}</span>
                        <span className="font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(lineTotal, currencyCode)}</span>
                    </div>
                </div>
                <div className="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                    >
                        {t('Cancel')}
                    </button>
                    <button
                        type="button"
                        onClick={() => onSave({ unit_price: unitPrice, discount_type: discountType, discount_value: discountValue, notes })}
                        className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"
                    >
                        {t('Apply')}
                    </button>
                </div>
            </div>
        </Modal>
    );
}

export default function CreateProformaPage({ proformaId, onCancel, permissions = [] }) {
    const canOverrideTax = permissions.includes('sales.tax_override');
    const { toDateInputValue: toDateInputValueRaw } = useDateFormatter();
    const todayInTimezone = useCallback(() => toDateInputValueRaw(new Date()), [toDateInputValueRaw]);

    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [proformaNumber, setProformaNumber] = useState('');
    const [customerId, setCustomerId] = useState('');
    const [salesPersonId, setSalesPersonId] = useState('');
    const [branchId, setBranchId] = useState('');
    const [proformaDate, setProformaDate] = useState(todayInTimezone);
    const [validUntil, setValidUntil] = useState('');
    const [paymentTerms, setPaymentTerms] = useState('');
    const [expectedShipDate, setExpectedShipDate] = useState('');
    const [notes, setNotes] = useState('');
    const [rows, setRows] = useState([]);
    const [existingStatus, setExistingStatus] = useState(null);
    const [editingItemIndex, setEditingItemIndex] = useState(null);

    // Invoice-level discount state
    const [invoiceDiscountType, setInvoiceDiscountType] = useState('NONE');
    const [invoiceDiscountValue, setInvoiceDiscountValue] = useState('');

    // Order tax state
    const [orderTaxRate, setOrderTaxRate] = useState('');
    const [taxRates, setTaxRates] = useState([]);

    const toast = useToast();
    const t = useT();

    useEffect(() => {
        axios.get('api/tax-rates/search')
            .then((res) => setTaxRates(res.data.data || []))
            .catch(() => {});
    }, []);

    const printPdf = useCallback((url) => {
        return printUrl(url, 'Proforma');
    }, []);

    const { formatCurrency } = useCurrencyFormatter();
    const { settings, timezone, company } = useCompanySettings();
    const { formatDate, toDateInputValue } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';
    const isEditMode = !!proformaId;

    const normalizeDateInput = useCallback((value, fallback = '') => (
        value ? String(value).slice(0, 10) : fallback
    ), []);

    const mapProformaItemToRow = useCallback((item) => ({
        product_id: item.product_id,
        product_name: item.product?.name || '',
        product_sku: item.product?.sku || '',
        available_qty: item.available_qty ?? 0,
        track_stock: !!item.product?.track_stock,
        out_of_stock: !!item.out_of_stock,
        quantity: item.quantity ? String(item.quantity) : '',
        unit_price: item.unit_price ? String(item.unit_price) : '',
        discount_type: item.discount_type || 'NONE',
        discount_value: item.discount_value ? String(item.discount_value) : '',
        tax_rate_id: item.tax_rate_id ? String(item.tax_rate_id) : '',
        tax_rate: item.tax_rate ? String(item.tax_rate) : '0',
        // No tax_type column on proforma_items — infer from the stored
        // snapshot: inclusive lines keep line_total == net_base while tax>0.
        tax_type: (parseFloat(item.tax_amount) > 0
            && Math.abs(parseFloat(item.line_total) - parseFloat(item.net_base)) < 0.005)
            ? 'inclusive'
            : (item.product?.tax_type || 'exclusive'),
        notes: item.notes || '',
    }), []);

    const fetchInitialData = useCallback(async () => {
        setLoading(true);
        try {
            if (proformaId) {
                const res = await axios.get(`api/proformas/${proformaId}`);
                const p = res.data.data;
                setProformaNumber(p.proforma_number || '');
                setCustomerId(p.customer_id ? String(p.customer_id) : '');
                setSalesPersonId(p.sales_person_id ? String(p.sales_person_id) : '');
                setBranchId(p.branch_id ? String(p.branch_id) : '0');
                setProformaDate(normalizeDateInput(p.proforma_date, todayInTimezone()));
                setValidUntil(normalizeDateInput(p.valid_until, ''));
                setPaymentTerms(p.payment_terms || '');
                setExpectedShipDate(normalizeDateInput(p.expected_ship_date, ''));
                setNotes(p.notes || '');
                setExistingStatus(p.status || 'DRAFT');
                setRows((p.items || []).map(mapProformaItemToRow));
                setInvoiceDiscountType(p.invoice_discount_type || 'NONE');
                setInvoiceDiscountValue(p.invoice_discount_value ? String(p.invoice_discount_value) : '');
                setOrderTaxRate(p.order_tax_rate ? String(p.order_tax_rate) : '');
            } else {
                const [proformaRes, branchRes] = await Promise.all([
                    axios.get('api/proformas/next-proforma-no'),
                    axios.get('api/branches/search'),
                ]);
                setProformaNumber(proformaRes.data.data.proforma_number);
                // Default to the session working location; '0' (Head Office)
                // when none is pinned and the user has company-level access.
                setBranchId(
                    branchRes.data.current_id ? String(branchRes.data.current_id)
                        : branchRes.data.has_company_access ? '0' : ''
                );
                setCustomerId('');
                setSalesPersonId('');
                setProformaDate(todayInTimezone());
                setValidUntil('');
                setPaymentTerms('');
                setExpectedShipDate('');
                setNotes('');
                setExistingStatus(null);
                setRows([]);
                setInvoiceDiscountType('NONE');
                setInvoiceDiscountValue('');
                setOrderTaxRate('');
            }
        } catch (err) {
            toastLoadError(toast, err, isEditMode ? 'Failed to load proforma for editing' : 'Failed to load initial data');
        } finally {
            setLoading(false);
        }
    }, [proformaId, todayInTimezone, normalizeDateInput, mapProformaItemToRow, toast, isEditMode]);

    useEffect(() => {
        fetchInitialData();
    }, [fetchInitialData]);

    // Re-fetch row availability when the branch changes — stock figures are
    // per-location, so the shown quantities would otherwise be stale.
    const handleBranchChange = useCallback(async (val) => {
        setBranchId(val);
        const productIds = [...new Set(rows.map((r) => parseInt(r.product_id)).filter((id) => id > 0))];
        if (productIds.length === 0) return;
        try {
            const res = await axios.get('api/proformas/search-products', {
                params: { product_ids: productIds.join(','), branch_id: val === '' ? undefined : val },
            });
            const byId = new Map((res.data.data || []).map((p) => [p.id, p]));
            setRows((prev) => prev.map((r) => {
                const p = byId.get(parseInt(r.product_id));
                return (!r.product_id || !p) ? r
                    : { ...r, available_qty: p.available_qty, out_of_stock: p.out_of_stock };
            }));
        } catch {
            // Keep stale quantities on failure — proformas don't validate stock.
        }
    }, [rows]);

    const handleProductSelect = useCallback((product) => ({
        product_id: product.id,
        product_name: product.name,
        product_sku: product.sku || '',
        available_qty: product.available_qty,
        track_stock: !!product.track_stock,
        out_of_stock: !!product.out_of_stock,
        quantity: '1',
        unit_price: String(product.selling_price || ''),
        discount_type: 'NONE',
        discount_value: '',
        tax_rate_id: product.tax_rate_id ? String(product.tax_rate_id) : '',
        tax_rate: product.tax_rate != null ? String(product.tax_rate) : '0',
        tax_type: product.tax_type || 'exclusive',
        notes: '',
    }), []);

    const cartColumns = useMemo(() => [
        {
            key: 'product',
            label: t('Product'),
            className: 'text-left',
            cellClassName: 'text-left',
            width: '260px',
            render: (row, updateRow, idx) => (
                <div className="flex flex-col">
                    <button
                        type="button"
                        onClick={() => setEditingItemIndex(idx)}
                        className="font-medium text-indigo-600 dark:text-indigo-400 hover:text-indigo-800 dark:hover:text-indigo-300 hover:underline text-left"
                        title={t('Click to edit price and discount')}
                    >
                        {row.product_name || '—'}
                    </button>
                    {row.product_sku && (
                        <span className="text-xs text-slate-400">{t('SKU: {sku}', { sku: row.product_sku })}</span>
                    )}
                    {row.notes && (
                        <span className="text-[10px] text-amber-600 dark:text-amber-400 mt-0.5 italic" title={row.notes}>
                            {row.notes.length > 30 ? row.notes.slice(0, 30) + '…' : row.notes}
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'stock_status',
            label: t('Stock'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '120px',
            render: (row) => {
                if (!row.track_stock) {
                    return <span className="text-xs text-slate-400">N/A</span>;
                }
                if (row.out_of_stock || parseFloat(row.available_qty) <= 0) {
                    return (
                        <span className="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs font-medium bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400">
                            <AlertCircle className="w-3 h-3" />
                            0
                        </span>
                    );
                }
                return <span className="text-xs text-slate-500">{row.available_qty}</span>;
            },
        },
        {
            key: 'quantity',
            label: t('Qty'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '80px',
            render: (row, updateRow, idx, inputCls) => (
                <input
                    type="number"
                    step="1"
                    min="0"
                    value={row.quantity}
                    onKeyDown={blockNonIntegerKeys}
                    onChange={(e) => updateRow('quantity', sanitizeInteger(e.target.value))}
                    className={inputCls + ' text-center'}
                    placeholder="0"
                />
            ),
        },
        {
            key: 'unit_price',
            label: t('Unit Price'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '110px',
            render: (row) => (
                <span className="text-xs font-medium text-slate-700 dark:text-slate-200 whitespace-nowrap">
                    {formatCurrency(parseFloat(row.unit_price) || 0, currencyCode)}
                </span>
            ),
        },
        {
            key: 'discount',
            label: t('Discount'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '160px',
            render: (row, updateRow, idx, inputCls) => (
                <div className="flex gap-1 justify-center">
                    <select
                        value={row.discount_type}
                        onChange={(e) => updateRow('discount_type', e.target.value)}
                        className={inputCls + ' text-xs flex-shrink-0'}
                        style={{ width: '5rem' }}
                    >
                        {DISCOUNT_TYPE_OPTIONS.map((o) => (
                            <option key={o.value} value={o.value}>{t(o.label)}</option>
                        ))}
                    </select>
                    <input
                        type="number"
                        step="0.01"
                        min="0"
                        value={row.discount_value}
                        onChange={(e) => updateRow('discount_value', e.target.value)}
                        className={inputCls + ' text-center'}
                        placeholder="0"
                        disabled={row.discount_type === 'NONE'}
                        style={{ width: '4rem' }}
                    />
                </div>
            ),
        },
        {
            key: 'tax_rate',
            label: t('Tax'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '120px',
            render: (row, updateRow, idx, inputCls) => (
                canOverrideTax ? (
                    <select
                        value={row.tax_rate_id}
                        onChange={(e) => {
                            const id = e.target.value;
                            const selected = taxRates.find((rate) => String(rate.id) === id);
                            updateRow('tax_rate_id', id);
                            updateRow('tax_rate', selected ? String(selected.rate) : '0');
                        }}
                        className={inputCls + ' text-center'}
                    >
                        <option value="">{t('None (0%)')}</option>
                        {taxRates.map((rate) => (
                            <option key={rate.id} value={String(rate.id)}>{rate.name} ({rate.rate}%)</option>
                        ))}
                        {row.tax_rate_id && !taxRates.some((rate) => String(rate.id) === row.tax_rate_id) && (
                            <option value={row.tax_rate_id} disabled>{t('Stored ({rate}%)', { rate: row.tax_rate })}</option>
                        )}
                    </select>
                ) : (
                    <span className="text-xs text-slate-500 dark:text-slate-400">
                        {row.tax_rate_id
                            ? (taxRates.find((rate) => String(rate.id) === row.tax_rate_id)?.name || `${row.tax_rate}%`)
                            : '—'}
                    </span>
                )
            ),
        },
        {
            key: 'line_total',
            label: t('Line Total'),
            className: 'text-right',
            cellClassName: 'text-right',
            width: '110px',
            render: (row) => {
                const c = calcLine(row);
                return <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(c.lineTotal, currencyCode)}</span>;
            },
        },
    ], [formatCurrency, currencyCode, taxRates, canOverrideTax]);

    const totals = useMemo(() => {
        let grossSubtotal = 0;
        let discountTotal = 0;
        let netSubtotal = 0;
        let taxTotal = 0;
        let lineGrandTotal = 0;

        rows.forEach((row) => {
            if (!row.product_id) return;
            const c = calcLine(row);
            grossSubtotal += c.grossBase;
            discountTotal += c.discountAmount;
            netSubtotal += c.netBase;
            taxTotal += c.taxAmount;
            lineGrandTotal += c.lineTotal;
        });

        // Invoice-level discount
        const invDiscValue = parseFloat(invoiceDiscountValue) || 0;
        let invoiceDiscountAmount = 0;
        if (invoiceDiscountType === 'PERCENTAGE') {
            invoiceDiscountAmount = Math.min(lineGrandTotal, lineGrandTotal * (invDiscValue / 100));
        } else if (invoiceDiscountType === 'FIXED') {
            invoiceDiscountAmount = Math.min(lineGrandTotal, invDiscValue);
        }

        const afterInvoiceDiscount = lineGrandTotal - invoiceDiscountAmount;

        // Order tax
        const oTaxRate = parseFloat(orderTaxRate) || 0;
        const orderTaxAmount = afterInvoiceDiscount * (oTaxRate / 100);

        const grandTotal = afterInvoiceDiscount + orderTaxAmount;

        return {
            grossSubtotal, discountTotal, netSubtotal, taxTotal,
            lineGrandTotal, invoiceDiscountAmount, orderTaxAmount,
            grandTotal,
            lineCount: rows.filter((r) => r.product_id).length,
        };
    }, [rows, invoiceDiscountType, invoiceDiscountValue, orderTaxRate]);

    useEffect(() => {
        if (editingItemIndex !== null && editingItemIndex >= rows.length) {
            setEditingItemIndex(null);
        }
    }, [editingItemIndex, rows.length]);

    const editingItem = editingItemIndex !== null ? rows[editingItemIndex] ?? null : null;

    const validate = () => {
        const validRows = rows.filter((r) => r.product_id);
        if (validRows.length === 0) {
            toast.error(t('Add at least one product to the proforma'));
            return false;
        }
        for (let i = 0; i < validRows.length; i++) {
            const r = validRows[i];
            const qty = parseFloat(r.quantity) || 0;
            if (qty <= 0) {
                toast.error(t('Quantity must be greater than 0 for {name}', { name: r.product_name }));
                return false;
            }
        }
        if (!proformaDate) {
            toast.error(t('Proforma date is required'));
            return false;
        }
        if (validUntil && new Date(validUntil) < new Date(proformaDate)) {
            toast.error(t('Valid until date must be on or after the proforma date'));
            return false;
        }
        return true;
    };

    const buildPayload = (status) => ({
        client_request_id: requestId(),
        customer_id: customerId || null,
        sales_person_id: salesPersonId || null,
        branch_id: branchId === '' ? null : parseInt(branchId),
        proforma_date: proformaDate,
        valid_until: validUntil || null,
        payment_terms: paymentTerms || null,
        expected_ship_date: expectedShipDate || null,
        status,
        invoice_discount_type: invoiceDiscountType,
        invoice_discount_value: parseFloat(invoiceDiscountValue) || 0,
        order_tax_rate: parseFloat(orderTaxRate) || 0,
        notes: notes || null,
        items: rows.filter((r) => r.product_id).map((r) => ({
            product_id: parseInt(r.product_id),
            quantity: parseFloat(r.quantity) || 0,
            unit_price: parseFloat(r.unit_price) || 0,
            discount_type: r.discount_type,
            discount_value: parseFloat(r.discount_value) || 0,
            tax_rate: parseFloat(r.tax_rate) || 0,
            tax_rate_id: r.tax_rate_id ? parseInt(r.tax_rate_id) : null,
            notes: r.notes || null,
        })),
    });

    const handleSave = (status) => guard(async () => {
        if (!validate()) return;
        setSaving(true);
        try {
            const payload = buildPayload(status);
            const res = isEditMode
                ? await axios.put(`api/proformas/${proformaId}`, payload)
                : await axios.post('api/proformas', payload);
            const savedProformaId = res.data.data.id;
            toast.success(isEditMode
                ? (status === 'SENT' ? t('Proforma updated and sent to customer') : t('Proforma updated successfully'))
                : (status === 'SENT' ? t('Proforma saved and sent to customer') : t('Proforma saved as draft')));

            if (status === 'SENT') {
                printPdf(`api/proformas/${savedProformaId}/pdf`);
            }

            rotateRequestId();
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || (isEditMode ? t('Failed to update proforma') : t('Failed to save proforma')));
        } finally {
            setSaving(false);
        }
    });

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading proforma form...')}</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={isEditMode ? t('Edit Proforma — {no}', { no: proformaNumber }) : t('New Proforma Invoice')}
            description={isEditMode
                ? t('Update this {status} proforma invoice, adjust line items, and send when ready', { status: (existingStatus || 'DRAFT').toLowerCase() })
                : t('Create a proforma invoice for a customer. Does NOT deduct inventory or record payments. Convert to a sale when the customer confirms.')}
            onBack={onCancel}
            backLabel={t('Back to Proformas')}
        >
            {/* Header Meta */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 mb-6">
                <div className="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-5 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> {t('Proforma Number')}
                        </label>
                        <input
                            value={proformaNumber}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <GitBranch className="w-3 h-3" /> {t('Branch / Location')}
                        </label>
                        <div className="mt-1.5">
                            <AsyncSelect
                                value={branchId}
                                onChange={handleBranchChange}
                                endpoint="api/branches/search"
                                resolveEndpoint={(id) => `api/branches/${id}`}
                                valueKey="id"
                                itemLabel={(b) => b.is_head_office ? `${b.name} (HQ)` : b.name || `#${b.id}`}
                                itemSublabel={(b) => b.code || null}
                                icon={GitBranch}
                                placeholder={`${companyName} (Main)`}
                            />
                        </div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Users className="w-3 h-3" /> {t('Customer')}
                        </label>
                        <div className="mt-1.5">
                            <CustomerSelect
                                value={customerId}
                                onChange={(val) => setCustomerId(val)}
                                valueKey="id"
                                placeholder={t('— Walk-in Customer —')}
                            />
                        </div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> {t('Proforma Date')}
                        </label>
                        <DateChooser
                            value={proformaDate}
                            onChange={(val) => setProformaDate(val)}
                            name="proforma_date"
                            placeholder={t('Select date')}
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">
                            {t('Items')}
                        </label>
                        <input
                            value={t('{n} item(s)', { n: totals.lineCount })}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                        />
                    </div>
                </div>
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4 mt-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> {t('Valid Until (Optional)')}
                        </label>
                        <DateChooser
                            value={validUntil}
                            onChange={(val) => setValidUntil(val)}
                            name="valid_until"
                            minDate={proformaDate || ''}
                            placeholder={t('— No expiry —')}
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Truck className="w-3 h-3" /> {t('Expected Ship Date (Optional)')}
                        </label>
                        <DateChooser
                            value={expectedShipDate}
                            onChange={(val) => setExpectedShipDate(val)}
                            name="expected_ship_date"
                            minDate={proformaDate || ''}
                            placeholder={t('— Not set —')}
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">
                            {t('Prepared By (Sales Person)')}
                        </label>
                        <div className="mt-1.5">
                            <AsyncSelect
                                value={salesPersonId}
                                onChange={(val) => setSalesPersonId(val)}
                                endpoint="api/users/search"
                                resolveEndpoint={(id) => `api/users/${id}/lookup`}
                                valueKey="id"
                                itemLabel={(u) => u.name || `#${u.id}`}
                                itemSublabel={(u) => u.email || null}
                                icon={UserCog}
                                placeholder={t('— Select sales person —')}
                            />
                        </div>
                    </div>
                </div>
                <div className="grid grid-cols-1 mt-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">
                            {t('Payment Terms (Optional)')}
                        </label>
                        <input
                            type="text"
                            value={paymentTerms}
                            onChange={(e) => setPaymentTerms(e.target.value)}
                            className={inputCls + ' mt-1.5'}
                            placeholder={t('e.g. 50% advance, 50% on delivery')}
                            maxLength={255}
                        />
                    </div>
                </div>
            </div>

            {/* Line Items */}
            <div className="mb-6">
                <CartTable
                    title={t('Line Items')}
                    titleIcon={Package}
                    columns={cartColumns}
                    rows={rows}
                    onRowsChange={setRows}
                    searchEndpoint="api/proformas/search-products"
                    searchParams={{ branch_id: branchId === '' ? undefined : branchId }}
                    searchPlaceholder={t('Search product by name, SKU, or barcode to add to proforma...')}
                    resultLabel={(p) => p.name}
                    resultSublabel={(p) => [
                        p.sku ? `SKU: ${p.sku}` : '',
                        p.barcode ? `Barcode: ${p.barcode}` : '',
                        p.track_stock ? t('Stock: {v}', { v: p.available_qty }) : t('Stock: N/A'),
                        t('Price: {v}', { v: formatCurrency(p.selling_price, currencyCode) }),
                    ].filter(Boolean).join(' • ')}
                    onProductSelect={handleProductSelect}
                    emptyRow={emptyRow}
                    addRowLabel={t('Add Blank Row')}
                    minRows={0}
                />
                {editingItem && (
                    <ItemEditModal
                        item={editingItem}
                        formatCurrency={formatCurrency}
                        currencyCode={currencyCode}
                        onClose={() => setEditingItemIndex(null)}
                        onSave={(updates) => {
                            setRows((prev) => prev.map((row, index) => index === editingItemIndex ? { ...row, ...updates } : row));
                            setEditingItemIndex(null);
                        }}
                    />
                )}
            </div>

            {/* Invoice Discount & Order Tax */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                {/* Left: Invoice Discount + Order Tax */}
                <div className="space-y-6">
                    <FormSection title={t('Proforma Discount')} icon={Percent} columns={1}>
                        <div className="grid grid-cols-2 gap-3 mt-2">
                            <div>
                                <label className="text-xs text-slate-500">{t('Discount Type')}</label>
                                <select
                                    value={invoiceDiscountType}
                                    onChange={(e) => setInvoiceDiscountType(e.target.value)}
                                    className={inputCls + ' mt-1'}
                                >
                                    {DISCOUNT_TYPE_OPTIONS.map((o) => (
                                        <option key={o.value} value={o.value}>{t(o.label)}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="text-xs text-slate-500">{t('Discount Value')}</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    value={invoiceDiscountValue}
                                    onChange={(e) => setInvoiceDiscountValue(e.target.value)}
                                    className={inputCls + ' mt-1'}
                                    placeholder="0"
                                    disabled={invoiceDiscountType === 'NONE'}
                                />
                            </div>
                        </div>
                        {totals.invoiceDiscountAmount > 0 && (
                            <div className="mt-3 flex items-center justify-between p-3 bg-red-50 dark:bg-red-900/20 rounded-lg">
                                <span className="text-sm text-red-700 dark:text-red-400">{t('Discount Amount')}</span>
                                <span className="text-sm font-bold text-red-700 dark:text-red-400">-{formatCurrency(totals.invoiceDiscountAmount, currencyCode)}</span>
                            </div>
                        )}
                    </FormSection>

                    <FormSection title={t('Order Tax')} icon={Calculator}>
                        <div className="space-y-3 mt-2">
                            <div>
                                <label className="text-xs text-slate-500">{t('Order Tax Rate (%)')}</label>
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    max="100"
                                    value={orderTaxRate}
                                    onChange={(e) => setOrderTaxRate(e.target.value)}
                                    className={inputCls + ' mt-1'}
                                    placeholder="0"
                                />
                            </div>
                            {totals.orderTaxAmount > 0 && (
                                <div className="flex items-center justify-between p-3 bg-blue-50 dark:bg-blue-900/20 rounded-lg">
                                    <span className="text-sm text-blue-700 dark:text-blue-400">{t('Order Tax Amount')}</span>
                                    <span className="text-sm font-bold text-blue-700 dark:text-blue-400">+{formatCurrency(totals.orderTaxAmount, currencyCode)}</span>
                                </div>
                            )}
                        </div>
                    </FormSection>
                </div>

                {/* Right: Notes */}
                <FormSection
                    title={t('Terms & Notes')}
                    icon={FileText}
                    columns={1}
                    className="flex-1 flex flex-col min-h-0"
                    bodyClassName="flex-1 min-h-0"
                >
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={3}
                        placeholder={t('This is a proforma invoice. No goods have been shipped and no payment is due until a formal invoice is issued upon order confirmation...')}
                        className={inputCls + ' mt-2 resize-none h-full min-h-24'}
                    />
                </FormSection>
            </div>

            {/* Summary Footer */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                {/* Left: Proforma Info */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-sm font-semibold text-slate-700 dark:text-slate-200 mb-4">{t('Proforma Information')}</h3>
                    <div className="space-y-2.5">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Proforma Date')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatDate(proformaDate)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Valid Until')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{validUntil ? formatDate(validUntil) : '—'}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Expected Ship Date')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{expectedShipDate ? formatDate(expectedShipDate) : '—'}</span>
                        </div>
                        {paymentTerms && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Payment Terms')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{paymentTerms}</span>
                            </div>
                        )}
                        <div className="flex items-center gap-2 pt-2 text-xs text-slate-400">
                            <AlertCircle className="w-3.5 h-3.5" />
                            <span>{t('{n} line item(s) • No stock will be deducted. Conversion happens later.', { n: totals.lineCount })}</span>
                        </div>
                    </div>
                </div>

                {/* Right: Financial Summary */}
                <FormSection title={t('Financial Summary')} icon={Calculator}>
                    <div className="space-y-3 mt-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Gross Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.grossSubtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Line Discount')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(totals.discountTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.netSubtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Line Tax')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(totals.taxTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.lineGrandTotal, currencyCode)}</span>
                        </div>
                        {totals.invoiceDiscountAmount > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Proforma Discount')}</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(totals.invoiceDiscountAmount, currencyCode)}</span>
                            </div>
                        )}
                        {totals.orderTaxAmount > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Order Tax')}</span>
                                <span className="text-sm font-medium text-blue-600 dark:text-blue-400">+{formatCurrency(totals.orderTaxAmount, currencyCode)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Grand Total')}</span>
                            <span className="text-xl font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(totals.grandTotal, currencyCode)}</span>
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* Action Buttons */}
            <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 mt-6 pt-4 border-t border-slate-200 dark:border-slate-800">
                <Button
                    type="button"
                    variant="danger_outline"
                    onClick={onCancel}
                    disabled={saving}
                >
                    {t('Cancel')}
                </Button>
                <Button
                    onClick={() => handleSave('DRAFT')}
                    variant="secondary"
                    disabled={saving}
                >
                    <Save className="w-4 h-4 mr-1" />
                    {isEditMode ? t('Update Draft Proforma') : t('Create Draft Proforma')}
                </Button>
                <Button
                    onClick={() => handleSave('SENT')}
                    variant="primary"
                    disabled={saving}
                >
                    <Send className="w-4 h-4 mr-1" />
                    {isEditMode ? t('Update Proforma') : t('Create Proforma')}
                </Button>
            </div>

        </FormContainer>
    );
}
