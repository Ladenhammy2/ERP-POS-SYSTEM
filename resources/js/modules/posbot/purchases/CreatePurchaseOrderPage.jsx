import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, useT, Button, FormContainer, FormSection, CartTable,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, DateChooser, SupplierSelect, AsyncSelect,
    sanitizeInteger, blockNonIntegerKeys,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import { toastLoadError } from '../../../lib/loadError';
import {
    Save, Rocket, Hash, Calendar, Truck, FileText, Package,
    Calculator, AlertCircle, GitBranch, Percent,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

const DISCOUNT_TYPE_OPTIONS = [
    { value: 'NONE', label: t('None') },
    { value: 'FIXED', label: t('Fixed') },
    { value: 'PERCENTAGE', label: t('Percentage (%)') },
];

const SHIPPING_STATUS_OPTIONS = [
    { value: 'PENDING', label: t('Pending') },
    { value: 'IN_TRANSIT', label: t('In Transit') },
    { value: 'DELIVERED', label: t('Delivered') },
    { value: 'CANCELLED', label: t('Cancelled') },
];

function emptyRow() {
    return {
        product_id: '',
        product_name: '',
        product_sku: '',
        ordered_qty: '',
        unit_cost: '',
        discount_type: 'NONE',
        discount_value: '',
        tax_rate: '',
        tax_rate_id: null,
    };
}

function calcLine(row) {
    const qty = parseFloat(row.ordered_qty) || 0;
    const unitCost = parseFloat(row.unit_cost) || 0;
    const grossBase = qty * unitCost;
    const discValue = parseFloat(row.discount_value) || 0;
    const discType = row.discount_type;

    let discountAmount = 0;
    if (discType === 'PERCENTAGE') {
        discountAmount = Math.min(grossBase, grossBase * (discValue / 100));
    } else if (discType === 'FIXED') {
        discountAmount = Math.min(grossBase, discValue);
    }

    const netCost = grossBase - discountAmount;
    const taxRate = parseFloat(row.tax_rate) || 0;
    const taxAmount = netCost * (taxRate / 100);
    const lineTotal = netCost + taxAmount;

    return { grossBase, discountAmount, netCost, taxAmount, lineTotal };
}

export default function CreatePurchaseOrderPage({ purchaseOrderId, onCancel }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { toDateInputValue } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const isEditMode = !!purchaseOrderId;

    const [loading, setLoading] = useState(!!purchaseOrderId);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [poNumber, setPoNumber] = useState('');
    const [supplierId, setSupplierId] = useState('');
    const [previousPrices, setPreviousPrices] = useState({});
    const [branchId, setBranchId] = useState('');
    const [orderDate, setOrderDate] = useState(() => toDateInputValue(new Date()));
    const [expectedDate, setExpectedDate] = useState('');
    const [notes, setNotes] = useState('');
    const [rows, setRows] = useState([]);
    const [existingStatus, setExistingStatus] = useState(null);

    // Invoice-level discount state
    const [invoiceDiscountType, setInvoiceDiscountType] = useState('NONE');
    const [invoiceDiscountValue, setInvoiceDiscountValue] = useState('');

    // Order tax state — id is authoritative; rate is display-only
    const [orderTaxRate, setOrderTaxRate] = useState('');
    const [orderTaxRateId, setOrderTaxRateId] = useState('');
    const [taxRates, setTaxRates] = useState([]);

    // Shipping state
    const [shippingAddress, setShippingAddress] = useState('');
    const [shippingCharges, setShippingCharges] = useState('');
    const [shippingStatus, setShippingStatus] = useState('PENDING');
    const [deliveredTo, setDeliveredTo] = useState('');
    const [deliveryPerson, setDeliveryPerson] = useState('');
    const [shippingDocument, setShippingDocument] = useState('');
    const companyName = company?.name || t('Main Company');

    const fetchInitialData = useCallback(async () => {
        try {
            const [poNumRes, branchRes, taxRes] = await Promise.all([
                axios.get('api/purchase-orders/next-po-number'),
                axios.get('api/branches/search'),
                axios.get('api/tax-rates/search').catch(() => ({ data: { data: [] } })),
            ]);
            setPoNumber(poNumRes.data.data.po_number);
            setTaxRates(taxRes.data.data || []);
            // Default to the session working location; '0' (Head Office) when
            // none is pinned and the user has company-level access.
            setBranchId(
                branchRes.data.current_id ? String(branchRes.data.current_id)
                    : branchRes.data.has_company_access ? '0' : ''
            );

            if (purchaseOrderId) {
                const poRes = await axios.get(`api/purchase-orders/${purchaseOrderId}`);
                const po = poRes.data.data;
                setPoNumber(po.po_number);
                setSupplierId(String(po.supplier_id));
                setBranchId(po.branch_id ? String(po.branch_id) : '0');
                setOrderDate(po.order_date || toDateInputValue(new Date()));
                setExpectedDate(po.expected_date || '');
                setNotes(po.notes || '');
                setExistingStatus(po.status);
                setInvoiceDiscountType(po.invoice_discount_type || 'NONE');
                setInvoiceDiscountValue(po.invoice_discount_value ? String(po.invoice_discount_value) : '');
                setOrderTaxRate(po.order_tax_rate ? String(po.order_tax_rate) : '');
                setOrderTaxRateId(po.order_tax_rate_id ? String(po.order_tax_rate_id) : '');
                setShippingAddress(po.shipping_address || '');
                setShippingCharges(po.shipping_charges ? String(po.shipping_charges) : '');
                setShippingStatus(po.shipping_status || 'PENDING');
                setDeliveredTo(po.delivered_to || '');
                setDeliveryPerson(po.delivery_person || '');
                setShippingDocument(po.shipping_document || '');
                setRows(po.items.map((item) => ({
                    product_id: item.product_id,
                    product_name: item.product?.name || '',
                    product_sku: item.product?.sku || '',
                    ordered_qty: String(item.ordered_qty),
                    unit_cost: String(item.unit_cost),
                    discount_type: item.discount_type,
                    discount_value: String(item.discount_value),
                    tax_rate: String(item.tax_rate),
                    tax_rate_id: item.tax_rate_id ?? null,
                })));
            }
        } catch (err) {
            toastLoadError(toast, err, t('Failed to load initial data'));
        } finally {
            setLoading(false);
        }
    }, [purchaseOrderId, toast]);

    useEffect(() => {
        fetchInitialData();
    }, [fetchInitialData]);

    // Derive a stable comma-separated list of product IDs so the previous-
    // price fetch only fires when the set of products changes, not on every
    // keystroke (qty/cost edits).
    const productIdsKey = useMemo(
        () => rows
            .map((r) => parseInt(r.product_id))
            .filter((id) => id > 0)
            .sort((a, b) => a - b)
            .join(','),
        [rows]
    );

    // Fetch previous prices paid to the selected supplier for the products in
    // the cart, so we can display a "previous price" hint below the unit cost
    // field.
    useEffect(() => {
        if (!supplierId || !productIdsKey) {
            setPreviousPrices({});
            return;
        }

        const controller = new AbortController();
        axios
            .get('api/purchase-orders/supplier-product-price', {
                params: {
                    supplier_id: supplierId,
                    product_ids: productIdsKey,
                },
                signal: controller.signal,
            })
            .then((res) => {
                const map = {};
                (res.data.data || []).forEach((entry) => {
                    map[entry.product_id] = entry;
                });
                setPreviousPrices(map);
            })
            .catch((err) => {
                if (err.name !== 'CanceledError') {
                    setPreviousPrices({});
                }
            });

        return () => controller.abort();
    }, [supplierId, productIdsKey]);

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
            netSubtotal += c.netCost;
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

        // Shipping charges
        const shipping = parseFloat(shippingCharges) || 0;

        // Final grand total
        const grandTotal = afterInvoiceDiscount + orderTaxAmount + shipping;

        return {
            grossSubtotal, discountTotal, netSubtotal, taxTotal,
            lineGrandTotal, invoiceDiscountAmount, orderTaxAmount,
            shippingCharges: shipping, grandTotal,
            lineCount: rows.filter((r) => r.product_id).length,
        };
    }, [rows, invoiceDiscountType, invoiceDiscountValue, orderTaxRate, shippingCharges]);

    const handleProductSelect = useCallback((product) => {
        return {
            product_id: product.id,
            product_name: product.name,
            product_sku: product.sku || '',
            ordered_qty: '1',
            unit_cost: String(product.cost_price || product.purchase_price || ''),
            discount_type: 'NONE',
            discount_value: '',
            tax_rate: String(product.tax_rate ?? 0),
            tax_rate_id: product.tax_rate_id ?? null,
        };
    }, []);

    const cartColumns = useMemo(() => [
        {
            key: 'product_name',
            label: t('Product'),
            className: 'text-left',
            cellClassName: 'text-left',
            width: '260px',
            render: (row) => (
                <div className="flex flex-col">
                    <span className="font-medium text-slate-700 dark:text-slate-200">{row.product_name || '—'}</span>
                    {row.product_sku && (
                        <span className="text-xs text-slate-400">{t('SKU: {sku}', { sku: row.product_sku })}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'ordered_qty',
            label: t('Qty'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '80px',
            render: (row, updateRow, idx, inputCls) => (
                <input
                    type="number"
                    step="1"
                    min="0"
                    value={row.ordered_qty}
                    onKeyDown={blockNonIntegerKeys}
                    onChange={(e) => updateRow('ordered_qty', sanitizeInteger(e.target.value))}
                    className={inputCls + ' text-center'}
                    placeholder="0"
                />
            ),
        },
        {
            key: 'unit_cost',
            label: t('Unit Cost'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '110px',
            render: (row, updateRow, idx, inputCls) => {
                const prev = row.product_id ? previousPrices[row.product_id] : null;
                return (
                    <div className="flex flex-col items-center">
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            value={row.unit_cost}
                            onChange={(e) => updateRow('unit_cost', e.target.value)}
                            className={inputCls + ' text-center'}
                            placeholder="0.00"
                        />
                        {prev && (
                            <span className="mt-1 text-[10px] text-indigo-500 dark:text-indigo-400 leading-tight whitespace-nowrap" title={t('Last {action} on {date} in {no}', { action: prev.source === 'grn' || prev.source === 'received_po' ? t('received') : t('ordered'), date: prev.document_date || '—', no: prev.document_no || '—' })}>
                                {t('Prev: {price}', { price: formatCurrency(prev.unit_cost, currencyCode) })}
                            </span>
                        )}
                    </div>
                );
            },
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
            width: '130px',
            render: (row, updateRow, idx, inputCls) => (
                <select
                    value={row.tax_rate_id ?? ''}
                    onChange={(e) => {
                        const id = e.target.value;
                        const selected = taxRates.find((rate) => String(rate.id) === id);
                        updateRow('tax_rate_id', id === '' ? null : parseInt(id));
                        updateRow('tax_rate', selected ? String(selected.rate) : '0');
                    }}
                    className={inputCls + ' text-center'}
                >
                    <option value="">{t('None (0%)')}</option>
                    {taxRates.map((rate) => (
                        <option key={rate.id} value={String(rate.id)}>{rate.name} ({rate.rate}%)</option>
                    ))}
                    {row.tax_rate_id && !taxRates.some((rate) => String(rate.id) === String(row.tax_rate_id)) && (
                        <option value={String(row.tax_rate_id)} disabled>{t('Stored rate ({rate}%)', { rate: row.tax_rate })}</option>
                    )}
                </select>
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
                return (
                    <span className="font-medium text-slate-700 dark:text-slate-200">
                        {formatCurrency(c.lineTotal, currencyCode)}
                    </span>
                );
            },
        },
    ], [formatCurrency, currencyCode, previousPrices, taxRates]);

    const validate = () => {
        if (!supplierId) {
            toast.error(t('Please select a supplier'));
            return false;
        }
        if (!orderDate) {
            toast.error(t('Please select an order date'));
            return false;
        }
        const validRows = rows.filter((r) => r.product_id);
        if (validRows.length === 0) {
            toast.error(t('Please add at least one line item'));
            return false;
        }
        for (let i = 0; i < validRows.length; i++) {
            const r = validRows[i];
            if (!r.ordered_qty || parseFloat(r.ordered_qty) <= 0) {
                toast.error(t('Line {n}: Quantity must be greater than 0', { n: i + 1 }));
                return false;
            }
            if (!r.unit_cost || parseFloat(r.unit_cost) < 0) {
                toast.error(t('Line {n}: Unit cost is required', { n: i + 1 }));
                return false;
            }
            if (r.discount_type === 'PERCENTAGE') {
                const dv = parseFloat(r.discount_value) || 0;
                if (dv < 0 || dv > 100) {
                    toast.error(t('Line {n}: Percentage discount must be between 0 and 100', { n: i + 1 }));
                    return false;
                }
            }
            if (r.discount_type === 'FIXED') {
                const dv = parseFloat(r.discount_value) || 0;
                const gross = (parseFloat(r.ordered_qty) || 0) * (parseFloat(r.unit_cost) || 0);
                if (dv > gross) {
                    toast.error(t('Line {n}: Fixed discount cannot exceed line gross amount', { n: i + 1 }));
                    return false;
                }
            }
        }
        return true;
    };

    const buildPayload = (status) => ({
        client_request_id: requestId(),
        branch_id: branchId ? parseInt(branchId) : null,
        supplier_id: parseInt(supplierId),
        order_date: orderDate,
        expected_date: expectedDate || null,
        notes: notes || null,
        status,
        items: rows.filter((r) => r.product_id).map((r) => ({
            product_id: r.product_id,
            ordered_qty: parseFloat(r.ordered_qty) || 0,
            unit_cost: parseFloat(r.unit_cost) || 0,
            discount_type: r.discount_type,
            discount_value: parseFloat(r.discount_value) || 0,
            tax_rate_id: r.tax_rate_id ?? null,
        })),
        invoice_discount_type: invoiceDiscountType,
        invoice_discount_value: parseFloat(invoiceDiscountValue) || 0,
        order_tax_rate_id: orderTaxRateId || null,
        shipping_address: shippingAddress || null,
        shipping_charges: parseFloat(shippingCharges) || 0,
        shipping_status: shippingStatus,
        delivered_to: deliveredTo || null,
        delivery_person: deliveryPerson || null,
        shipping_document: shippingDocument || null,
    });

    const handleSave = (status) => guard(async () => {
        if (!validate()) return;
        setSaving(true);
        try {
            const payload = buildPayload(status);
            if (purchaseOrderId) {
                await axios.put(`api/purchase-orders/${purchaseOrderId}`, payload);
            } else {
                await axios.post('api/purchase-orders', payload);
            }
            toast.success(status === 'ORDERED'
                ? t('Purchase order created and marked as ordered')
                : t('Purchase order saved as pending'));
            rotateRequestId();
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save purchase order'));
        } finally {
            setSaving(false);
        }
    });

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading purchase order...')}</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={purchaseOrderId ? t('Edit Purchase Order — {no}', { no: poNumber }) : t('Create Purchase Order')}
            description={t('Create a purchase order with line-item discounts and tax calculations')}
            onBack={onCancel}
            backLabel={t('Back to List')}
        >
            {/* Header Meta */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 mb-6">
                <div className="grid grid-cols-1 md:grid-cols-5 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> {t('PO Number')}
                        </label>
                        <input
                            value={poNumber}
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
                                onChange={(val) => setBranchId(val)}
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
                            <Truck className="w-3 h-3" /> {t('Supplier')}
                        </label>
                        <div className="mt-1.5">
                            <SupplierSelect
                                value={supplierId}
                                onChange={(val) => setSupplierId(val)}
                                valueKey="id"
                                placeholder={t('— Select Supplier —')}
                            />
                        </div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> {t('Order Date')}
                        </label>
                        <DateChooser
                            value={orderDate}
                            onChange={(val) => setOrderDate(val)}
                            name="order_date"
                            placeholder={t('Select date')}
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> {t('Expected Delivery')}
                        </label>
                        <DateChooser
                            value={expectedDate}
                            onChange={(val) => setExpectedDate(val)}
                            name="expected_date"
                            minDate={orderDate || ''}
                            placeholder={t('Select date')}
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                </div>
                {existingStatus && (
                    <div className="mt-3 flex items-center gap-2">
                        <span className="text-xs text-slate-400">{t('Current Status:')}</span>
                        <span className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400">
                            {t(existingStatus)}
                        </span>
                    </div>
                )}
            </div>

            {/* Line Items */}
            <div className="mb-6">
                <CartTable
                    title={t('Line Items')}
                    titleIcon={Package}
                    columns={cartColumns}
                    rows={rows}
                    onRowsChange={setRows}
                    onProductSelect={handleProductSelect}
                    emptyRow={emptyRow}
                    addRowLabel={t('Add Blank Row')}
                    searchPlaceholder={t('Search product by name, SKU, or barcode to add to order...')}
                    resultLabel={(p) => p.name}
                    resultSublabel={(p) => p.sku}
                    minRows={0}
                    quantityField="ordered_qty"
                />
            </div>

            {/* Invoice Discount, Order Tax & Shipping Details */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                {/* Left: Invoice Discount + Order Tax */}
                <div className="space-y-6">
                    <FormSection title={t('Invoice Discount')} icon={Percent} columns={1}>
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
                                <span className="text-sm text-red-700 dark:text-red-400">{t('Invoice Discount Amount')}</span>
                                <span className="text-sm font-bold text-red-700 dark:text-red-400">-{formatCurrency(totals.invoiceDiscountAmount, currencyCode)}</span>
                            </div>
                        )}
                    </FormSection>

                    <FormSection title={t('Order Tax')} icon={Calculator}>
                        <div className="space-y-3 mt-2">
                            <div>
                                <label className="text-xs text-slate-500">{t('Order Tax Rate')}</label>
                                <select
                                    value={orderTaxRateId}
                                    onChange={(e) => {
                                        const id = e.target.value;
                                        setOrderTaxRateId(id);
                                        const selected = taxRates.find((rate) => String(rate.id) === id);
                                        setOrderTaxRate(selected ? String(selected.rate) : '');
                                    }}
                                    className={inputCls + ' mt-1'}
                                >
                                    <option value="">{t('None')}</option>
                                    {taxRates.map((rate) => (
                                        <option key={rate.id} value={String(rate.id)}>{rate.name} ({rate.rate}%)</option>
                                    ))}
                                    {orderTaxRateId && !taxRates.some((rate) => String(rate.id) === orderTaxRateId) && (
                                        <option value={orderTaxRateId} disabled>{t('Stored rate ({rate}%)', { rate: orderTaxRate })}</option>
                                    )}
                                </select>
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

                {/* Right: Shipping Details */}
                <FormSection title={t('Shipping Details')} icon={Truck} columns={2}>
                    <div className="sm:col-span-2">
                        <label className="text-xs text-slate-500">{t('Shipping Address')}</label>
                        <textarea
                            value={shippingAddress}
                            onChange={(e) => setShippingAddress(e.target.value)}
                            rows={2}
                            className={inputCls + ' mt-1 resize-none'}
                            placeholder={t('Delivery destination address...')}
                        />
                    </div>
                    <div>
                        <label className="text-xs text-slate-500">{t('Shipping Charges')}</label>
                        <input
                            type="number"
                            step="0.01"
                            min="0"
                            value={shippingCharges}
                            onChange={(e) => setShippingCharges(e.target.value)}
                            className={inputCls + ' mt-1'}
                            placeholder="0.00"
                        />
                    </div>
                    <div>
                        <label className="text-xs text-slate-500">{t('Shipping Status')}</label>
                        <select
                            value={shippingStatus}
                            onChange={(e) => setShippingStatus(e.target.value)}
                            className={inputCls + ' mt-1'}
                        >
                            {SHIPPING_STATUS_OPTIONS.map((o) => (
                                <option key={o.value} value={o.value}>{t(o.label)}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="text-xs text-slate-500">{t('Delivered To')}</label>
                        <input
                            type="text"
                            value={deliveredTo}
                            onChange={(e) => setDeliveredTo(e.target.value)}
                            className={inputCls + ' mt-1'}
                            placeholder={t('Recipient name')}
                        />
                    </div>
                    <div>
                        <label className="text-xs text-slate-500">{t('Delivery Person')}</label>
                        <input
                            type="text"
                            value={deliveryPerson}
                            onChange={(e) => setDeliveryPerson(e.target.value)}
                            className={inputCls + ' mt-1'}
                            placeholder={t('Driver / courier name')}
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <label className="text-xs text-slate-500">{t('Shipping Document')}</label>
                        <input
                            type="text"
                            value={shippingDocument}
                            onChange={(e) => setShippingDocument(e.target.value)}
                            className={inputCls + ' mt-1'}
                            placeholder={t('Tracking number / delivery note reference')}
                        />
                    </div>
                </FormSection>
            </div>

            {/* Summary Footer */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                <FormSection title={t('Notes & Payment Terms')} icon={FileText}>
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={5}
                        placeholder={t('Net 30 payment terms. 10% promo discount applied on line 1...')}
                        className={inputCls + ' mt-2 resize-none'}
                    />
                </FormSection>

                <FormSection title={t('Order Financial Summary')} icon={Calculator}>
                    <div className="space-y-3 mt-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Gross Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.grossSubtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Discount')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(totals.discountTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.netSubtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Tax')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(totals.taxTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.lineGrandTotal, currencyCode)}</span>
                        </div>
                        {totals.invoiceDiscountAmount > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Invoice Discount')}</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(totals.invoiceDiscountAmount, currencyCode)}</span>
                            </div>
                        )}
                        {totals.orderTaxAmount > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Order Tax')}</span>
                                <span className="text-sm font-medium text-blue-600 dark:text-blue-400">+{formatCurrency(totals.orderTaxAmount, currencyCode)}</span>
                            </div>
                        )}
                        {totals.shippingCharges > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Shipping Charges')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(totals.shippingCharges, currencyCode)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Grand Total')}</span>
                            <span className="text-xl font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(totals.grandTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center gap-2 pt-2 text-xs text-slate-400">
                            <AlertCircle className="w-3.5 h-3.5" />
                            <span>{totals.lineCount} line item(s) • Effective net unit cost used for stock valuation upon receiving</span>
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
                    onClick={() => handleSave('PENDING')}
                    variant="secondary"
                    disabled={saving}
                >
                    <Save className="w-4 h-4 mr-1" />
                    {isEditMode ? t('Update Draft Purchase Order') : t('Create Draft Purchase Order')}
                </Button>
                <Button
                    onClick={() => handleSave('ORDERED')}
                    variant="primary"
                    disabled={saving}
                >
                    <Rocket className="w-4 h-4 mr-1" />
                    {isEditMode ? t('Update Purchase Order') : t('Create Purchase Order')}
                </Button>
            </div>
        </FormContainer>
    );
}
