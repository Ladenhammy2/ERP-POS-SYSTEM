import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../lib/printDoc';
import {
    useToast, Button, FormContainer, FormSection, CartTable, Modal, ReceiptPrintModal, useCurrencyFormatter, useCompanySettings, useDateFormatter, DateChooser, CustomerSelect, AsyncSelect,
    sanitizeInteger, blockNonIntegerKeys,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import { toastLoadError } from '../../../lib/loadError';
import { shortExpiryItems, shortExpiryFlag } from '../../../lib/shortExpiry';
import { useEnabledModules } from '../../../navigation/enabledModules';
import {
    Save, Rocket, Hash, Calendar, Users, FileText, Package,
    Calculator, AlertCircle, CreditCard, Truck, Percent, UserCog, AlertTriangle, GitBranch,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

const DISCOUNT_TYPE_OPTIONS = [
    { value: 'NONE', label: 'None' },
    { value: 'FIXED', label: 'Fixed' },
    { value: 'PERCENTAGE', label: 'Percentage (%)' },
];

const PAYMENT_METHODS = [
    { value: 'CASH', label: 'Cash' },
    { value: 'BANK_TRANSFER', label: 'Bank Transfer' },
    { value: 'CHEQUE', label: 'Cheque' },
    { value: 'MOBILE_MONEY', label: 'Mobile Money' },
    { value: 'CASH_UNLINKED', label: 'Cash (Unlinked)' },
];

const SHIPPING_STATUS_OPTIONS = [
    { value: 'PENDING', label: 'Pending' },
    { value: 'IN_TRANSIT', label: 'In Transit' },
    { value: 'DELIVERED', label: 'Delivered' },
    { value: 'CANCELLED', label: 'Cancelled' },
];

function emptyRow() {
    return {
        id: null,
        product_id: '',
        product_name: '',
        product_sku: '',
        batch_id: '',
        batch_label: '',
        available_qty: 0,
        total_qty: 0,
        track_stock: false,
        lot_batch_tracking: false,
        batches: [],
        quantity: '',
        unit_price: '',
        discount_type: 'NONE',
        discount_value: '',
        tax_rate: '0',
        tax_rate_id: null,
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

    const taxableBase = grossBase - discountAmount;
    const taxRate = parseFloat(row.tax_rate) || 0;
    let netBase, taxAmount, lineTotal;
    if (row.tax_type === 'inclusive' && taxRate > 0) {
        netBase = taxableBase / (1 + taxRate / 100);
        taxAmount = taxableBase - netBase;
        lineTotal = taxableBase;
    } else {
        netBase = taxableBase;
        taxAmount = taxableBase * (taxRate / 100);
        lineTotal = netBase + taxAmount;
    }

    return { grossBase, discountAmount, netBase, taxAmount, lineTotal };
}

function ItemEditModal({ item, formatCurrency, currencyCode, onClose, onSave }) {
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
    const taxableBase = gross - discountAmount;
    const taxRate = parseFloat(item.tax_rate) || 0;
    let netBase, taxAmount, lineTotal;
    if (item.tax_type === 'inclusive' && taxRate > 0) {
        netBase = taxableBase / (1 + taxRate / 100);
        taxAmount = taxableBase - netBase;
        lineTotal = taxableBase;
    } else {
        netBase = taxableBase;
        taxAmount = taxableBase * (taxRate / 100);
        lineTotal = netBase + taxAmount;
    }

    return (
        <Modal isOpen={true} onClose={onClose} title="Edit Item" size="md">
            <div className="space-y-4">
                <div className="p-3 rounded-lg bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700">
                    <p className="font-medium text-slate-700 dark:text-slate-200">{item.product_name}</p>
                    {item.product_sku && (
                        <p className="text-xs text-slate-400 mt-0.5">SKU: {item.product_sku}</p>
                    )}
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                        Qty: <span className="font-medium">{qty}</span>
                    </p>
                </div>
                <div>
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">Unit Price</label>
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
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">Discount Type</label>
                    <div className="grid grid-cols-3 gap-2">
                        {DISCOUNT_TYPE_OPTIONS.map((option) => (
                            <button
                                key={option.value}
                                type="button"
                                onClick={() => setDiscountType(option.value)}
                                className={`px-3 py-2 text-sm font-medium rounded-lg border transition ${discountType === option.value ? 'bg-indigo-600 text-white border-indigo-600' : 'bg-white dark:bg-slate-800 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-700'}`}
                            >
                                {option.label}
                            </button>
                        ))}
                    </div>
                </div>
                {discountType !== 'NONE' && (
                    <div>
                        <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">
                            Discount Value {discountType === 'PERCENTAGE' ? '(%)' : `(${currencyCode || ''})`}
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
                    <label className="block text-xs font-medium text-slate-600 dark:text-slate-300 mb-1">Note</label>
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={2}
                        className="w-full px-3 py-2 text-sm border border-slate-200 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500 resize-none"
                        placeholder="Add a note for this item..."
                    />
                </div>
                <div className="p-3 rounded-lg bg-indigo-50 dark:bg-indigo-900/20 border border-indigo-200 dark:border-indigo-800 space-y-1">
                    <div className="flex justify-between text-xs">
                        <span className="text-slate-500 dark:text-slate-400">Gross</span>
                        <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(gross, currencyCode)}</span>
                    </div>
                    {discountAmount > 0 && (
                        <div className="flex justify-between text-xs">
                            <span className="text-slate-500 dark:text-slate-400">Discount</span>
                            <span className="font-medium text-red-600 dark:text-red-400">-{formatCurrency(discountAmount, currencyCode)}</span>
                        </div>
                    )}
                    {taxAmount > 0 && (
                        <div className="flex justify-between text-xs">
                            <span className="text-slate-500 dark:text-slate-400">Tax ({taxRate}%)</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(taxAmount, currencyCode)}</span>
                        </div>
                    )}
                    <div className="flex justify-between text-sm pt-1 border-t border-indigo-200 dark:border-indigo-800">
                        <span className="font-medium text-slate-700 dark:text-slate-200">Line Total</span>
                        <span className="font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(lineTotal, currencyCode)}</span>
                    </div>
                </div>
                <div className="flex justify-end gap-2 pt-1">
                    <button
                        type="button"
                        onClick={onClose}
                        className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                    >
                        Cancel
                    </button>
                    <button
                        type="button"
                        onClick={() => onSave({ unit_price: unitPrice, discount_type: discountType, discount_value: discountValue, notes })}
                        className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"
                    >
                        Apply
                    </button>
                </div>
            </div>
        </Modal>
    );
}

export default function CreateSalePage({ saleId, onCancel, draftOnly = false, permissions = [] }) {
    const toast = useToast();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings, timezone, company } = useCompanySettings();
    const thermalReceipt = settings?.receipt_settings?.mode === 'thermal';
    const autoPrintReceipt = settings?.receipt_settings?.auto_print !== false;
    const receiptPaperWidth = settings?.receipt_settings?.paper_width || 80;
    const saleDocUrl = (id) => `api/sales/${id}/${thermalReceipt ? 'receipt' : 'pdf'}`;
    const [receiptPreviewId, setReceiptPreviewId] = useState(null);
    const { toDateInputValue } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';
    const isEditMode = !!saleId;

    const todayInTimezone = useCallback(() => toDateInputValue(new Date()), [toDateInputValue]);
    const buildQuotationValidUntil = useCallback((quoteDate) => {
        const baseDate = quoteDate ? new Date(`${quoteDate}T00:00:00`) : new Date();
        baseDate.setDate(baseDate.getDate() + 30);
        return toDateInputValue(baseDate);
    }, [toDateInputValue]);

    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [invoiceNo, setInvoiceNo] = useState('');
    const [customerId, setCustomerId] = useState('');
    const [customerBalance, setCustomerBalance] = useState(null);
    const [loadingCustomerBalance, setLoadingCustomerBalance] = useState(false);
    const [previousPrices, setPreviousPrices] = useState({});
    const [salesPersonId, setSalesPersonId] = useState('');
    const [branchId, setBranchId] = useState('');
    const [saleDate, setSaleDate] = useState(todayInTimezone);
    const [notes, setNotes] = useState('');
    const [priceType, setPriceType] = useState('retail');
    const [rows, setRows] = useState([]);
    const [existingStatus, setExistingStatus] = useState(null);
    const [editReason, setEditReason] = useState('');
    const [editingItemIndex, setEditingItemIndex] = useState(null);
    const [shortExpiryWarning, setShortExpiryWarning] = useState(null);
    const [pendingSaveStatus, setPendingSaveStatus] = useState(null);

    // Invoice-level discount state
    const [invoiceDiscountType, setInvoiceDiscountType] = useState('NONE');
    const [invoiceDiscountValue, setInvoiceDiscountValue] = useState('');

    // Order tax state — id is authoritative; rate is display-only
    const [orderTaxRate, setOrderTaxRate] = useState('');
    const [orderTaxRateId, setOrderTaxRateId] = useState('');
    const [taxRates, setTaxRates] = useState([]);
    // Changing a line's rate away from the product default requires the
    // sales.tax_override grant server-side — exact-match only (F6):
    // sales.manage does NOT imply it, so no .manage fallback here.
    const canOverrideTax = permissions.includes('sales.tax_override');

    useEffect(() => {
        axios.get('api/tax-rates/search')
            .then((res) => setTaxRates(res.data.data || []))
            .catch(() => setTaxRates([]));
    }, []);

    // Shipping state
    const [shippingAddress, setShippingAddress] = useState('');
    const [shippingCharges, setShippingCharges] = useState('');
    const [shippingStatus, setShippingStatus] = useState('PENDING');
    const [deliveredTo, setDeliveredTo] = useState('');
    const [deliveryPerson, setDeliveryPerson] = useState('');
    const [shippingDocument, setShippingDocument] = useState('');

    // Payment state
    const [paymentEnabled, setPaymentEnabled] = useState(true);
    const [paymentMethod, setPaymentMethod] = useState('CASH');
    const [paymentAccountId, setPaymentAccountId] = useState('');
    const [paymentAccounts, setPaymentAccounts] = useState([]);
    const [paymentMethodDefaults, setPaymentMethodDefaults] = useState({});
    const enabledModules = useEnabledModules();
    const accountingEnabled = enabledModules?.includes('Accounting') ?? false;
    const [paymentAmount, setPaymentAmount] = useState('');
    const [paymentReference, setPaymentReference] = useState('');
    const [paymentDate, setPaymentDate] = useState(todayInTimezone);
    const [paymentNotes, setPaymentNotes] = useState('');

    const printPdf = useCallback((url) => {
        return printUrl(url);
    }, []);


    const normalizeDateInput = useCallback((value, fallback = '') => (
        value ? String(value).slice(0, 10) : fallback
    ), []);

    const mapSaleItemToRow = useCallback((item) => {
        // A line supplied by a multi-batch FEFO split round-trips to
        // "Auto" — pinning batch_id to the first split's batch would
        // force the whole re-save through a single lot.
        const splitCount = item.batch_splits?.length ?? 0;
        const batchId = splitCount > 1 ? '' : (item.batch_id ? String(item.batch_id) : '');
        const pickedBatch = batchId
            ? (item.batches || []).find((b) => String(b.id) === batchId)
            : null;

        return {
        id: item.id ?? null,
        product_id: item.product_id,
        product_name: item.product?.name || '',
        product_sku: item.product?.sku || '',
        batch_id: batchId,
        batch_label: splitCount > 1 ? '' : (item.batch?.batch_number || ''),
        available_qty: pickedBatch ? pickedBatch.current_quantity : (item.available_qty ?? 0),
        total_qty: item.available_qty ?? 0,
        track_stock: !!item.product?.track_stock,
        lot_batch_tracking: !!item.product?.lot_batch_tracking,
        batches: item.batches || [],
        quantity: item.quantity ? String(item.quantity) : '',
        unit_price: item.unit_price ? String(item.unit_price) : '',
        discount_type: item.discount_type || 'NONE',
        discount_value: item.discount_value ? String(item.discount_value) : '',
        tax_rate: item.tax_rate ? String(item.tax_rate) : '0',
        tax_rate_id: item.tax_rate_id ?? item.product?.tax_rate_id ?? null,
        // sale_items stores no tax_type column — recover it from the stored
        // snapshot: inclusive lines keep line_total == net_base while tax>0.
        tax_type: (parseFloat(item.tax_amount) > 0
            && Math.abs(parseFloat(item.line_total) - parseFloat(item.net_base)) < 0.005)
            ? 'inclusive'
            : (item.product?.tax_type || 'exclusive'),
        notes: item.notes || '',
        };
    }, []);

    const fetchInitialData = useCallback(async () => {
        setLoading(true);
        try {
            if (saleId) {
                const saleRes = await axios.get(`api/sales/${saleId}`, { params: { for_edit: 1 } });
                const sale = saleRes.data.data;
                setInvoiceNo(sale.invoice_no || '');
                setCustomerId(sale.customer_id ? String(sale.customer_id) : '');
                setSalesPersonId(sale.sales_person_id ? String(sale.sales_person_id) : '');
                setBranchId(sale.branch_id ? String(sale.branch_id) : '0');
                setSaleDate(normalizeDateInput(sale.sale_date, todayInTimezone()));
                setNotes(sale.notes || '');
                setPriceType(sale.price_type || 'retail');
                setExistingStatus(sale.status || 'DRAFT');
                setRows((sale.items || []).map(mapSaleItemToRow));
                setInvoiceDiscountType(sale.invoice_discount_type || 'NONE');
                setInvoiceDiscountValue(sale.invoice_discount_value ? String(sale.invoice_discount_value) : '');
                setOrderTaxRate(sale.order_tax_rate ? String(sale.order_tax_rate) : '');
                setOrderTaxRateId(sale.order_tax_rate_id ? String(sale.order_tax_rate_id) : '');
                setShippingAddress(sale.shipping_address || '');
                setShippingCharges(sale.shipping_charges ? String(sale.shipping_charges) : '');
                setShippingStatus(sale.shipping_status || 'PENDING');
                setDeliveredTo(sale.delivered_to || '');
                setDeliveryPerson(sale.delivery_person || '');
                setShippingDocument(sale.shipping_document || '');
                setPaymentEnabled(sale.status !== 'COMPLETED');
                setPaymentMethod('CASH');
                setPaymentAccountId('');
                setPaymentAmount('');
                setPaymentReference('');
                setPaymentDate(todayInTimezone());
                setPaymentNotes('');
            } else {
                const endpoint = draftOnly ? 'api/sales/next-draft-no' : 'api/sales/next-invoice-no';
                const [invRes, branchRes] = await Promise.all([
                    axios.get(endpoint),
                    axios.get('api/branches/search'),
                ]);
                setInvoiceNo(invRes.data.data.invoice_no);
                // Default the form's branch to the session working location;
                // no working location → '0' (Head Office) for unrestricted
                // users, '' for branch-restricted ones (they must pick).
                setBranchId(
                    branchRes.data.current_id ? String(branchRes.data.current_id)
                        : branchRes.data.has_company_access ? '0' : ''
                );
                setCustomerId('');
                setSalesPersonId('');
                setSaleDate(todayInTimezone());
                setNotes('');
                setPriceType('retail');
                setExistingStatus(null);
                setRows([]);
                setInvoiceDiscountType('NONE');
                setInvoiceDiscountValue('');
                setOrderTaxRate('');
                setShippingAddress('');
                setShippingCharges('');
                setShippingStatus('PENDING');
                setDeliveredTo('');
                setDeliveryPerson('');
                setShippingDocument('');
                setPaymentEnabled(true);
                setPaymentMethod('CASH');
                setPaymentAccountId('');
                setPaymentAmount('');
                setPaymentReference('');
                setPaymentDate(todayInTimezone());
                setPaymentNotes('');
            }
        } catch (err) {
            toastLoadError(toast, err, isEditMode ? 'Failed to load sale for editing' : 'Failed to load initial data');
        } finally {
            setLoading(false);
        }
    }, [saleId, todayInTimezone, normalizeDateInput, mapSaleItemToRow, toast, isEditMode]);

    useEffect(() => {
        fetchInitialData();
        if (accountingEnabled) {
            axios.get('accounting/api/payment-accounts')
                .then((res) => setPaymentAccounts(res.data.data || []))
                .catch(() => setPaymentAccounts([]));
            axios.get('accounting/api/payment-accounts/method-defaults')
                .then((res) => setPaymentMethodDefaults(res.data.data || {}))
                .catch(() => setPaymentMethodDefaults({}));
        }
    }, [fetchInitialData, accountingEnabled]);

    // Default "Deposit Into" to the method's tender.* mapped account —
    // re-applies when the mappings arrive after mount, but never overwrites
    // an explicit user choice.
    useEffect(() => {
        if (paymentMethod && !paymentAccountId) {
            const def = paymentMethodDefaults[paymentMethod];
            if (def) setPaymentAccountId(def);
        }
    }, [paymentMethod, paymentAccountId, paymentMethodDefaults]);

    // Fetch the selected customer's outstanding balance.
    useEffect(() => {
        if (!customerId) {
            setCustomerBalance(null);
            return;
        }
        setLoadingCustomerBalance(true);
        axios
            .get(`api/customers/${customerId}/balance`)
            .then((res) => setCustomerBalance(res.data.data))
            .catch(() => setCustomerBalance(null))
            .finally(() => setLoadingCustomerBalance(false));
    }, [customerId]);

    // Derive a stable comma-separated list of product IDs so the previous-
    // price fetch only fires when the set of products changes, not on every
    // keystroke (qty/price edits).
    const productIdsKey = useMemo(
        () => rows
            .map((r) => parseInt(r.product_id))
            .filter((id) => id > 0)
            .sort((a, b) => a - b)
            .join(','),
        [rows]
    );

    // Fetch previous prices for the selected customer's products so we can
    // display a "previous price" hint below the unit price field.
    useEffect(() => {
        if (!customerId || !productIdsKey) {
            setPreviousPrices({});
            return;
        }

        const controller = new AbortController();
        axios
            .get('api/sales/customer-product-price', {
                params: {
                    customer_id: customerId,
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
    }, [customerId, productIdsKey]);

    const handleProductSelect = useCallback((product) => {
        const price = priceType === 'wholesale'
            ? (product.wholesale_price || product.selling_price || 0)
            : (product.selling_price || 0);

        return {
            product_id: product.id,
            product_name: product.name,
            product_sku: product.sku || '',
            // Default "Auto (FEFO)" — no batch_id, so the backend splits
            // the line across earliest-expiring sellable batches. A
            // specific lot is still pickable from the Batch dropdown.
            batch_id: '',
            batch_label: '',
            available_qty: product.available_qty,
            total_qty: product.available_qty,
            track_stock: !!product.track_stock,
            lot_batch_tracking: !!product.lot_batch_tracking,
            batches: product.batches || [],
            quantity: '1',
            unit_price: String(price),
            discount_type: 'NONE',
            discount_value: '',
            tax_rate: String(product.tax_rate ?? 0),
            tax_rate_id: product.tax_rate_id ?? null,
            tax_type: product.tax_type || 'exclusive',
            notes: '',
        };
    }, [priceType]);

    // Detect rows where the entered quantity exceeds the available stock.
    // Used to show inline errors and disable the save / complete buttons.
    // Declared before cartColumns so the column render functions can
    // reference it without a temporal-dead-zone error.
    const stockErrors = useMemo(() => {
        const errors = [];
        rows.forEach((row, idx) => {
            if (!row.product_id || !row.track_stock) return;
            const qty = parseFloat(row.quantity) || 0;
            const availableQty = parseFloat(row.available_qty) || 0;
            if (qty > availableQty) {
                errors.push({
                    idx,
                    product_name: row.product_name,
                    qty,
                    availableQty,
                    message: `${row.product_name}: requested ${qty} but only ${availableQty} in stock`,
                });
            }
        });
        return errors;
    }, [rows]);

    const hasStockErrors = stockErrors.length > 0;

    const cartColumns = useMemo(() => [
        {
            key: 'product',
            label: 'Product',
            className: 'text-left',
            cellClassName: 'text-left',
            width: '260px',
            render: (row, updateRow, idx) => (
                <div className="flex flex-col">
                    <button
                        type="button"
                        onClick={() => setEditingItemIndex(idx)}
                        className="font-medium text-indigo-600 dark:text-indigo-400 hover:text-indigo-800 dark:hover:text-indigo-300 hover:underline text-left"
                        title="Click to edit price, discount, and notes"
                    >
                        {row.product_name || '—'}
                    </button>
                    {row.product_sku && (
                        <span className="text-xs text-slate-400">SKU: {row.product_sku}</span>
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
            key: 'batch',
            label: 'Batch',
            className: 'text-left',
            cellClassName: 'text-left',
            width: '100px',
            render: (row, updateRow) => {
                if (row.batches && row.batches.length > 0) {
                    const today = new Date();
                    today.setHours(0, 0, 0, 0);
                    return (
                        <select
                            value={row.batch_id}
                            onChange={(e) => {
                                const val = e.target.value;
                                const batch = row.batches.find((b) => String(b.id) === val);
                                updateRow('batch_id', val);
                                if (batch) {
                                    updateRow('batch_label', batch.batch_number);
                                    updateRow('available_qty', batch.current_quantity);
                                } else {
                                    // Auto (FEFO) — the backend splits the
                                    // line across batches; stock cap is the
                                    // product total at this location.
                                    updateRow('batch_label', '');
                                    updateRow('available_qty',
                                        row.total_qty ?? row.batches.reduce((s, b) => s + (parseFloat(b.current_quantity) || 0), 0));
                                }
                            }}
                            className="w-full px-2 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        >
                            <option value="">Auto (FEFO)</option>
                            {row.batches.map((b) => {
                                const isShortExpiry = b.expiry_date
                                    && new Date(b.expiry_date + 'T00:00:00') < new Date(today.getTime() + 30 * 86400000);
                                return (
                                    <option key={b.id} value={b.id} className={isShortExpiry ? 'text-amber-600' : ''}>
                                        {b.batch_number} ({b.current_quantity}){b.expiry_date ? ` — exp ${b.expiry_date}` : ''}{isShortExpiry ? ' ⚠ short expiry' : ''}
                                    </option>
                                );
                            })}
                        </select>
                    );
                }
                return <span className="text-xs text-slate-400">—</span>;
            },
        },
        {
            key: 'available_qty',
            label: 'Stock',
            className: 'text-right',
            cellClassName: 'text-right',
            width: '70px',
            render: (row) => {
                const qty = parseFloat(row.quantity) || 0;
                const availableQty = parseFloat(row.available_qty) || 0;
                const overStock = row.track_stock && qty > availableQty;
                return (
                    <span className={`text-xs font-medium ${overStock ? 'text-red-600 dark:text-red-400' : 'text-slate-500'}`}>
                        {row.available_qty}
                    </span>
                );
            },
        },
        {
            key: 'quantity',
            label: 'Qty',
            className: 'text-center',
            cellClassName: 'text-center',
            width: '80px',
            render: (row, updateRow, idx, inputCls) => {
                const qty = parseFloat(row.quantity) || 0;
                const availableQty = parseFloat(row.available_qty) || 0;
                const overStock = row.track_stock && qty > availableQty;
                return (
                    <div className="flex flex-col items-center">
                        <input
                            type="number"
                            step="1"
                            min="0"
                            value={row.quantity}
                            onKeyDown={blockNonIntegerKeys}
                            onChange={(e) => updateRow('quantity', sanitizeInteger(e.target.value))}
                            className={`${inputCls} text-center ${overStock ? 'border-red-400 dark:border-red-500 focus:ring-red-500 bg-red-50 dark:bg-red-900/20' : ''}`}
                            placeholder="0"
                        />
                        {overStock && (
                            <span className="mt-1 text-[10px] text-red-500 dark:text-red-400 leading-tight whitespace-nowrap">
                                Max: {availableQty}
                            </span>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'unit_price',
            label: 'Unit Price',
            className: 'text-center',
            cellClassName: 'text-center',
            width: '110px',
            render: (row) => {
                const prev = row.product_id ? previousPrices[row.product_id] : null;
                return (
                    <div className="flex flex-col items-center">
                        <span className="text-xs font-medium text-slate-700 dark:text-slate-200 whitespace-nowrap">
                            {formatCurrency(parseFloat(row.unit_price) || 0, currencyCode)}
                        </span>
                        {prev && (
                            <span className="mt-1 text-[10px] text-indigo-500 dark:text-indigo-400 leading-tight whitespace-nowrap" title={`Last sold on ${prev.sale_date || '—'} in ${prev.invoice_no || '—'}`}>
                                Prev: {formatCurrency(prev.unit_price, currencyCode)}
                            </span>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'discount',
            label: 'Discount',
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
                            <option key={o.value} value={o.value}>{o.label}</option>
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
            label: 'Tax',
            className: 'text-center',
            cellClassName: 'text-center',
            width: '130px',
            render: (row, updateRow, idx, inputCls) => (
                <select
                    value={row.tax_rate_id ?? ''}
                    onChange={(e) => {
                        const id = e.target.value;
                        const selected = taxRates.find((t) => String(t.id) === id);
                        updateRow('tax_rate_id', id === '' ? null : parseInt(id));
                        updateRow('tax_rate', selected ? String(selected.rate) : '0');
                    }}
                    disabled={!canOverrideTax}
                    title={canOverrideTax ? 'Tax rate' : 'Changing the tax rate requires the Override Sale Tax permission'}
                    className={inputCls + ' text-center' + (!canOverrideTax ? ' opacity-60 cursor-not-allowed' : '')}
                >
                    <option value="">None (0%)</option>
                    {taxRates.map((t) => (
                        <option key={t.id} value={String(t.id)}>{t.name} ({t.rate}%)</option>
                    ))}
                    {row.tax_rate_id && !taxRates.some((t) => String(t.id) === String(row.tax_rate_id)) && (
                        <option value={String(row.tax_rate_id)} disabled>Stored rate ({row.tax_rate}%)</option>
                    )}
                </select>
            ),
        },
        {
            key: 'line_total',
            label: 'Line Total',
            className: 'text-right',
            cellClassName: 'text-right',
            width: '110px',
            render: (row) => {
                const c = calcLine(row);
                return <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(c.lineTotal, currencyCode)}</span>;
            },
        },
    ], [formatCurrency, currencyCode, previousPrices, stockErrors, taxRates, canOverrideTax]);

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

    useEffect(() => {
        if (editingItemIndex !== null && editingItemIndex >= rows.length) {
            setEditingItemIndex(null);
        }
    }, [editingItemIndex, rows.length]);

    const editingItem = editingItemIndex !== null ? rows[editingItemIndex] ?? null : null;

    const isCompletedEdit = isEditMode && existingStatus === 'COMPLETED';
    const allowDraftSave = !isCompletedEdit;
    const showPaymentCollection = !isCompletedEdit && !draftOnly;
    const paidAmount = parseFloat(paymentAmount) || 0;
    const isCashMethod = paymentMethod === 'CASH' || paymentMethod === 'CASH_UNLINKED';
    const changeDue = paymentEnabled && isCashMethod ? Math.max(0, paidAmount - totals.grandTotal) : 0;
    const balanceDue = paymentEnabled ? Math.max(0, totals.grandTotal - paidAmount) : totals.grandTotal;
    const overpaymentNotAllowed = paymentEnabled && !isCashMethod && paidAmount > totals.grandTotal + 0.0001;

    const validate = () => {
        const validRows = rows.filter((r) => r.product_id);
        if (validRows.length === 0) {
            toast.error('Add at least one product to the sale');
            return false;
        }
        for (let i = 0; i < validRows.length; i++) {
            const r = validRows[i];
            const qty = parseFloat(r.quantity) || 0;
            const availableQty = parseFloat(r.available_qty) || 0;
            if (qty <= 0) {
                toast.error(`Quantity must be greater than 0 for ${r.product_name}`);
                return false;
            }
            // Drafts don't deduct stock, so skip stock validation in draftOnly mode
            if (!draftOnly && r.track_stock && qty > availableQty) {
                toast.error(`Insufficient stock for ${r.product_name}. Available: ${availableQty}`);
                return false;
            }
        }
        if (overpaymentNotAllowed) {
            toast.error('Overpayment is only allowed for cash payments');
            return false;
        }
        if (isCompletedEdit && editReason.trim().length < 3) {
            toast.error('A reason is required to edit a completed sale');
            return false;
        }
        return true;
    };

    // Switching the document branch re-prices stock context: re-fetch each
    // row's availability and batches at the new location and drop batch
    // selections that don't exist there.
    const handleBranchChange = useCallback(async (val) => {
        setBranchId(val);
        const productIds = [...new Set(rows.map((r) => parseInt(r.product_id)).filter((id) => id > 0))];
        if (productIds.length === 0) return;
        try {
            const res = await axios.get('api/sales/search-products', {
                params: { product_ids: productIds.join(','), branch_id: val === '' ? undefined : val },
            });
            const byId = new Map((res.data.data || []).map((p) => [p.id, p]));
            setRows((prev) => prev.map((r) => {
                const p = byId.get(parseInt(r.product_id));
                if (!r.product_id || !p) return r;
                const batches = p.batches || [];
                const pickedBatch = r.batch_id
                    ? batches.find((b) => String(b.id) === String(r.batch_id))
                    : null;
                return {
                    ...r,
                    total_qty: p.available_qty,
                    available_qty: pickedBatch ? pickedBatch.current_quantity : p.available_qty,
                    out_of_stock: p.out_of_stock,
                    batches,
                    batch_id: pickedBatch ? r.batch_id : '',
                    batch_label: pickedBatch ? r.batch_label : '',
                };
            }));
        } catch {
            // Keep the old rows if the refresh fails — save-time validation still guards.
        }
    }, [rows]);

    const buildPayload = (status) => ({
        client_request_id: requestId(),
        customer_id: customerId || null,
        sales_person_id: salesPersonId || null,
        branch_id: branchId === '' ? null : parseInt(branchId),
        sale_date: saleDate,
        price_type: priceType,
        status,
        notes: notes || null,
        items: rows.filter((r) => r.product_id).map((r) => ({
            id: r.id || null,
            product_id: parseInt(r.product_id),
            batch_id: r.batch_id ? parseInt(r.batch_id) : null,
            quantity: parseFloat(r.quantity) || 0,
            unit_price: parseFloat(r.unit_price) || 0,
            discount_type: r.discount_type,
            discount_value: parseFloat(r.discount_value) || 0,
            tax_rate_id: r.tax_rate_id ?? null,
            notes: r.notes || null,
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
        edit_reason: isCompletedEdit ? editReason.trim() : null,
        payment: paymentEnabled && status === 'COMPLETED' && !isCompletedEdit ? {
            enabled: true,
            method: paymentMethod,
            payment_account_id: paymentAccountId || null,
            reference_no: paymentReference || null,
            amount: paidAmount,
            date: paymentDate,
            notes: paymentNotes || null,
        } : { enabled: false },
    });

    const resetForm = useCallback(async () => {
        setRows([]);
        setCustomerId('');
        setSalesPersonId('');
        setBranchId('');
        setSaleDate(todayInTimezone());
        setNotes('');
        setPriceType('retail');
        setExistingStatus(null);
        setInvoiceDiscountType('NONE');
        setInvoiceDiscountValue('');
        setOrderTaxRate('');
        setOrderTaxRateId('');
        setEditReason('');
        setShippingAddress('');
        setShippingCharges('');
        setShippingStatus('PENDING');
        setDeliveredTo('');
        setDeliveryPerson('');
        setShippingDocument('');
        setPaymentEnabled(true);
        setPaymentMethod('CASH');
        setPaymentAccountId('');
        setPaymentAmount('');
        setPaymentReference('');
        setPaymentDate(todayInTimezone());
        setPaymentNotes('');
        try {
            const endpoint = draftOnly ? 'api/sales/next-draft-no' : 'api/sales/next-invoice-no';
            const [invRes, branchRes] = await Promise.all([
                axios.get(endpoint),
                axios.get('api/branches/search'),
            ]);
            setInvoiceNo(invRes.data.data.invoice_no);
            setBranchId(
                branchRes.data.current_id ? String(branchRes.data.current_id)
                    : branchRes.data.has_company_access ? '0' : ''
            );
        } catch {
            // keep existing invoice no if refresh fails
        }
    }, [todayInTimezone]);

    // Batches the sale will draw that expire within SHORT_EXPIRY_DAYS —
    // covers Auto (FEFO) rows too, which the old expired-only check skipped.
    const getShortExpiryItems = useCallback(() => shortExpiryItems(rows), [rows]);

    const handleSave = (status, skipExpiryCheck = false) => guard(async () => {
        if (!validate()) return;
        if (status === 'COMPLETED' && !skipExpiryCheck) {
            const expiring = getShortExpiryItems();
            if (expiring.length > 0) {
                setPendingSaveStatus(status);
                setShortExpiryWarning(expiring);
                return;
            }
        }
        setSaving(true);
        try {
            const payload = buildPayload(status);
            const res = isEditMode
                ? await axios.put(`api/sales/${saleId}`, payload)
                : await axios.post('api/sales', payload);
            const savedSaleId = res.data.data.id;
            toast.success(isEditMode
                ? (status === 'COMPLETED' ? 'Sale updated, completed, and invoice generated' : 'Sale updated successfully')
                : (status === 'COMPLETED' ? 'Sale completed and invoice generated' : 'Sale saved as draft'));

            if (status === 'COMPLETED' && autoPrintReceipt) {
                if (thermalReceipt) setReceiptPreviewId(savedSaleId);
                else printPdf(saleDocUrl(savedSaleId));
            }

            rotateRequestId();
            if (isEditMode) {
                onCancel?.();
            } else if (status === 'COMPLETED') {
                await resetForm();
            } else {
                onCancel?.();
            }
        } catch (err) {
            toast.error(err.response?.data?.message || (isEditMode ? 'Failed to update sale' : 'Failed to save sale'));
        } finally {
            setSaving(false);
        }
    });

    const getRowsForDocument = (documentName) => {
        const validRows = rows.filter((r) => r.product_id);
        if (validRows.length === 0) {
            toast.error(`Add at least one product to create a ${documentName}`);
            return null;
        }
        for (let i = 0; i < validRows.length; i++) {
            const r = validRows[i];
            const qty = parseFloat(r.quantity) || 0;
            if (qty <= 0) {
                toast.error(`Quantity must be greater than 0 for ${r.product_name}`);
                return null;
            }
        }
        return validRows;
    };

    const handleSaveAsQuotation = () => guard(async () => {
        const validRows = getRowsForDocument('quotation');
        if (!validRows) return;

        setSaving(true);
        try {
            const payload = {
                client_request_id: requestId(),
                customer_id: customerId || null,
                sales_person_id: salesPersonId || null,
                quote_date: saleDate,
                valid_until: buildQuotationValidUntil(saleDate),
                status: 'DRAFT',
                notes: notes || null,
                items: validRows.map((r) => ({
                    product_id: parseInt(r.product_id),
                    quantity: parseFloat(r.quantity) || 0,
                    unit_price: parseFloat(r.unit_price) || 0,
                    discount_type: r.discount_type,
                    discount_value: parseFloat(r.discount_value) || 0,
                    tax_rate_id: r.tax_rate_id ?? null,
                })),
            };
            const res = await axios.post('api/quotations', payload);
            const savedQuotationId = res.data.data.id;
            toast.success('Quotation created successfully. No stock was deducted.');
            rotateRequestId();
            printPdf(`api/quotations/${savedQuotationId}/pdf`);
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save quotation');
        } finally {
            setSaving(false);
        }
    });

    const handleSaveAsProforma = () => guard(async () => {
        const validRows = getRowsForDocument('proforma');
        if (!validRows) return;

        setSaving(true);
        try {
            const payload = {
                client_request_id: requestId(),
                customer_id: customerId || null,
                sales_person_id: salesPersonId || null,
                proforma_date: saleDate,
                valid_until: null,
                payment_terms: null,
                expected_ship_date: null,
                status: 'DRAFT',
                notes: notes || null,
                items: validRows.map((r) => ({
                    product_id: parseInt(r.product_id),
                    quantity: parseFloat(r.quantity) || 0,
                    unit_price: parseFloat(r.unit_price) || 0,
                    discount_type: r.discount_type,
                    discount_value: parseFloat(r.discount_value) || 0,
                    tax_rate_id: r.tax_rate_id ?? null,
                })),
            };
            const res = await axios.post('api/proformas', payload);
            const savedProformaId = res.data.data.id;
            toast.success('Proforma invoice created successfully. No stock was deducted.');
            rotateRequestId();
            printPdf(`api/proformas/${savedProformaId}/pdf`);
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save proforma');
        } finally {
            setSaving(false);
        }
    });

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">Loading sale form...</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={isEditMode ? `Edit Sale — ${invoiceNo}` : draftOnly ? 'New Draft Sale' : 'New Sale'}
            description={isEditMode
                ? `Update this ${(existingStatus || 'DRAFT').toLowerCase()} sale, adjust line items, and complete it when ready`
                : draftOnly
                ? 'Create a draft sale with line items, discounts, and tax. No stock is deducted and no payment is collected until the sale is completed.'
                : 'Create a sales transaction with line-item discounts, tax, and payment collection'}
            onBack={onCancel}
            backLabel={draftOnly ? 'Back to Drafts' : 'Back to Sales'}
        >
            {/* Completed-sale edits are audited — the reason is mandatory. */}
            {isCompletedEdit && (
                <div className="mb-6 p-4 rounded-xl border border-amber-200 dark:border-amber-800/50 bg-amber-50 dark:bg-amber-900/20">
                    <div className="flex items-start gap-3">
                        <AlertCircle className="w-5 h-5 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5" />
                        <div className="flex-1">
                            <p className="text-sm font-medium text-amber-800 dark:text-amber-300">
                                Editing a completed sale
                            </p>
                            <p className="text-xs text-amber-700 dark:text-amber-400 mt-0.5 mb-2">
                                This sale is finalized and may have payments recorded. Changes are logged with your reason and reported to managers.
                            </p>
                            <textarea
                                value={editReason}
                                onChange={(e) => setEditReason(e.target.value)}
                                required
                                rows={2}
                                placeholder="Reason for editing this completed sale (required) — e.g. customer requested item swap"
                                className={inputCls}
                            />
                        </div>
                    </div>
                </div>
            )}
            {/* Header Meta */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 mb-6">
                <div className="grid grid-cols-1 md:grid-cols-3 lg:grid-cols-6 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> Invoice Number
                        </label>
                        <input
                            value={invoiceNo}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <GitBranch className="w-3 h-3" /> Branch / Location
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
                                disabled={isCompletedEdit}
                            />
                        </div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Users className="w-3 h-3" /> Customer
                        </label>
                        <div className="mt-1.5">
                            <CustomerSelect
                                value={customerId}
                                onChange={(val) => setCustomerId(val)}
                                valueKey="id"
                                placeholder="— Walk-in Customer —"
                            />
                        </div>
                        {customerId && customerBalance && (
                            <div className="mt-1.5 text-xs">
                                {loadingCustomerBalance ? (
                                    <span className="text-slate-400">Loading balance...</span>
                                ) : Number(customerBalance.total_outstanding) > 0 ? (
                                    <span className="text-red-600 dark:text-red-400 font-medium">
                                        Previous Credit: {formatCurrency(customerBalance.total_outstanding, currencyCode)}
                                    </span>
                                ) : (
                                    <span className="text-emerald-600 dark:text-emerald-400 font-medium">
                                        No outstanding balance
                                    </span>
                                )}
                            </div>
                        )}
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> Sale Date
                        </label>
                        <DateChooser
                            value={saleDate}
                            onChange={(val) => setSaleDate(val)}
                            name="sale_date"
                            placeholder="Select date"
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Percent className="w-3 h-3" /> Price Type
                        </label>
                        <div className="flex gap-1 bg-slate-100 dark:bg-slate-800 rounded-lg p-1 mt-1.5">
                            <button
                                type="button"
                                onClick={() => setPriceType('retail')}
                                className={`flex-1 px-3 py-1.5 rounded-md text-xs font-medium transition-colors ${priceType === 'retail' ? 'bg-white dark:bg-slate-700 text-indigo-600 dark:text-indigo-400 shadow-sm' : 'text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200'}`}
                            >
                                Retail
                            </button>
                            <button
                                type="button"
                                onClick={() => setPriceType('wholesale')}
                                className={`flex-1 px-3 py-1.5 rounded-md text-xs font-medium transition-colors ${priceType === 'wholesale' ? 'bg-white dark:bg-slate-700 text-indigo-600 dark:text-indigo-400 shadow-sm' : 'text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-200'}`}
                            >
                                Wholesale
                            </button>
                        </div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">
                            Items
                        </label>
                        <input
                            value={`${totals.lineCount} item(s)`}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                        />
                    </div>
                </div>
            </div>

            {/* Line Items */}
            <div className="mb-6">
                <CartTable
                    title="Line Items"
                    titleIcon={Package}
                    columns={cartColumns}
                    rows={rows}
                    onRowsChange={setRows}
                    searchEndpoint="api/sales/search-products"
                    searchParams={{ branch_id: branchId === '' ? undefined : branchId }}
                    searchPlaceholder="Search product by name, SKU, or barcode to add to sale..."
                    resultLabel={(p) => p.name}
                    resultSublabel={(p) => [
                        p.sku ? `SKU: ${p.sku}` : '',
                        p.barcode ? `Barcode: ${p.barcode}` : '',
                        p.track_stock ? `Stock: ${p.available_qty}` : 'Stock: N/A',
                        priceType === 'wholesale'
                            ? `Wholesale: ${formatCurrency(p.wholesale_price, currencyCode)}`
                            : `Retail: ${formatCurrency(p.selling_price, currencyCode)}`,
                        (() => {
                            const flag = shortExpiryFlag(p);
                            return flag
                                ? `⚠ Exp ${flag.days_left <= 0 ? 'today' : `${flag.days_left}d`} (${flag.expiry_date})`
                                : '';
                        })(),
                    ].filter(Boolean).join(' • ')}
                    onProductSelect={handleProductSelect}
                    isItemDisabled={(p) => p.track_stock && p.available_qty <= 0}
                    emptyRow={emptyRow}
                    addRowLabel="Add Blank Row"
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

            {/* Invoice Discount, Order Tax & Shipping Details */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                {/* Left: Invoice Discount + Order Tax */}
                <div className="space-y-6">
                    <FormSection title="Invoice Discount" icon={Percent} columns={1}>
                        <div className="grid grid-cols-2 gap-3 mt-2">
                            <div>
                                <label className="text-xs text-slate-500">Discount Type</label>
                                <select
                                    value={invoiceDiscountType}
                                    onChange={(e) => setInvoiceDiscountType(e.target.value)}
                                    className={inputCls + ' mt-1'}
                                >
                                    {DISCOUNT_TYPE_OPTIONS.map((o) => (
                                        <option key={o.value} value={o.value}>{o.label}</option>
                                    ))}
                                </select>
                            </div>
                            <div>
                                <label className="text-xs text-slate-500">Discount Value</label>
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
                                <span className="text-sm text-red-700 dark:text-red-400">Invoice Discount Amount</span>
                                <span className="text-sm font-bold text-red-700 dark:text-red-400">-{formatCurrency(totals.invoiceDiscountAmount, currencyCode)}</span>
                            </div>
                        )}
                    </FormSection>

                    <FormSection title="Order Tax" icon={Calculator} columns={1}>
                        <div className="space-y-3 mt-2">
                            <div>
                                <label className="text-xs text-slate-500">Order Tax Rate</label>
                                <select
                                    value={orderTaxRateId}
                                    onChange={(e) => {
                                        const id = e.target.value;
                                        setOrderTaxRateId(id);
                                        const selected = taxRates.find((t) => String(t.id) === id);
                                        setOrderTaxRate(selected ? String(selected.rate) : '');
                                    }}
                                    className={inputCls + ' mt-1'}
                                >
                                    <option value="">None</option>
                                    {taxRates.map((t) => (
                                        <option key={t.id} value={String(t.id)}>{t.name} ({t.rate}%)</option>
                                    ))}
                                    {orderTaxRateId && !taxRates.some((t) => String(t.id) === orderTaxRateId) && (
                                        <option value={orderTaxRateId} disabled>Stored rate ({orderTaxRate}%)</option>
                                    )}
                                </select>
                            </div>
                            {totals.orderTaxAmount > 0 && (
                                <div className="flex items-center justify-between p-3 bg-blue-50 dark:bg-blue-900/20 rounded-lg">
                                    <span className="text-sm text-blue-700 dark:text-blue-400">Order Tax Amount</span>
                                    <span className="text-sm font-bold text-blue-700 dark:text-blue-400">+{formatCurrency(totals.orderTaxAmount, currencyCode)}</span>
                                </div>
                            )}
                        </div>
                    </FormSection>
                </div>

                {/* Right: Shipping Details */}
                <FormSection title="Shipping Details" icon={Truck} columns={2}>
                    <div className="sm:col-span-2">
                        <label className="text-xs text-slate-500">Sale Person</label>
                        <div className="mt-1">
                            <AsyncSelect
                                value={salesPersonId}
                                onChange={(val) => setSalesPersonId(val)}
                                endpoint="api/users/search"
                                resolveEndpoint={(id) => `api/users/${id}/lookup`}
                                valueKey="id"
                                itemLabel={(u) => u.name || `#${u.id}`}
                                itemSublabel={(u) => u.email || null}
                                icon={UserCog}
                                placeholder="— Select sale person —"
                            />
                        </div>
                    </div>
                    <div className="sm:col-span-2">
                        <label className="text-xs text-slate-500">Shipping Address</label>
                        <textarea
                            value={shippingAddress}
                            onChange={(e) => setShippingAddress(e.target.value)}
                            rows={2}
                            className={inputCls + ' mt-1 resize-none'}
                            placeholder="Delivery destination address..."
                        />
                    </div>
                    <div>
                        <label className="text-xs text-slate-500">Shipping Charges</label>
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
                        <label className="text-xs text-slate-500">Shipping Status</label>
                        <select
                            value={shippingStatus}
                            onChange={(e) => setShippingStatus(e.target.value)}
                            className={inputCls + ' mt-1'}
                        >
                            {SHIPPING_STATUS_OPTIONS.map((o) => (
                                <option key={o.value} value={o.value}>{o.label}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="text-xs text-slate-500">Delivered To</label>
                        <input
                            type="text"
                            value={deliveredTo}
                            onChange={(e) => setDeliveredTo(e.target.value)}
                            className={inputCls + ' mt-1'}
                            placeholder="Recipient name"
                        />
                    </div>
                    <div>
                        <label className="text-xs text-slate-500">Delivery Person</label>
                        <input
                            type="text"
                            value={deliveryPerson}
                            onChange={(e) => setDeliveryPerson(e.target.value)}
                            className={inputCls + ' mt-1'}
                            placeholder="Driver / courier name"
                        />
                    </div>
                    <div className="sm:col-span-2">
                        <label className="text-xs text-slate-500">Shipping Document</label>
                        <input
                            type="text"
                            value={shippingDocument}
                            onChange={(e) => setShippingDocument(e.target.value)}
                            className={inputCls + ' mt-1'}
                            placeholder="Tracking number / delivery note reference"
                        />
                    </div>
                </FormSection>
            </div>

            {/* Summary Footer */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                {/* Left: Notes + Payment */}
                <div className="flex flex-col gap-6">
                    <FormSection
                        title="Notes"
                        icon={FileText}
                        columns={1}
                        className="flex-1 flex flex-col min-h-0"
                        bodyClassName="flex-1 min-h-0"
                    >
                        <textarea
                            value={notes}
                            onChange={(e) => setNotes(e.target.value)}
                            rows={3}
                            placeholder="Any special instructions or notes for this sale..."
                            className={inputCls + ' mt-2 resize-none h-full min-h-24'}
                        />
                    </FormSection>

                    <FormSection title="Payment Collection" icon={CreditCard}>
                        {showPaymentCollection ? (
                            <div className="space-y-3 mt-2">
                                <label className="flex items-center gap-2 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={paymentEnabled}
                                        onChange={(e) => setPaymentEnabled(e.target.checked)}
                                        className="w-4 h-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <span className="text-sm text-slate-600 dark:text-slate-300">Collect payment now</span>
                                </label>

                                {paymentEnabled && (
                                    <>
                                        <div className="grid grid-cols-2 gap-3">
                                            <div>
                                                <label className="text-xs text-slate-500">Method</label>
                                                <select
                                                    value={paymentMethod}
                                                    onChange={(e) => { setPaymentMethod(e.target.value); setPaymentAccountId(paymentMethodDefaults[e.target.value] ?? ''); }}
                                                    className={inputCls + ' mt-1'}
                                                >
                                                    {PAYMENT_METHODS.map((m) => (
                                                        <option key={m.value} value={m.value}>{m.label}</option>
                                                    ))}
                                                </select>
                                            </div>
                                            <div>
                                                <label className="text-xs text-slate-500">Amount</label>
                                                <input
                                                    type="number"
                                                    step="0.01"
                                                    min="0"
                                                    value={paymentAmount}
                                                    onChange={(e) => setPaymentAmount(e.target.value)}
                                                    className={inputCls + ' mt-1'}
                                                    placeholder={toFixed(totals.grandTotal)}
                                                />
                                            </div>
                                        </div>
                                        {paymentAccounts.length > 0 && (
                                            <div>
                                                <label className="text-xs text-slate-500">Deposit Into</label>
                                                <select
                                                    value={paymentAccountId}
                                                    onChange={(e) => setPaymentAccountId(e.target.value)}
                                                    className={inputCls + ' mt-1'}
                                                >
                                                    <option value="">Auto — from payment method</option>
                                                    {paymentAccounts.map((a) => (
                                                        <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                                    ))}
                                                </select>
                                            </div>
                                        )}
                                        <div className="grid grid-cols-2 gap-3">
                                            <div>
                                                <label className="text-xs text-slate-500">Reference No</label>
                                                <input
                                                    type="text"
                                                    value={paymentReference}
                                                    onChange={(e) => setPaymentReference(e.target.value)}
                                                    className={inputCls + ' mt-1'}
                                                    placeholder="Optional"
                                                />
                                            </div>
                                            <div>
                                                <label className="text-xs text-slate-500">Payment Date</label>
                                                <DateChooser
                                                    value={paymentDate}
                                                    onChange={(val) => setPaymentDate(val)}
                                                    name="payment_date"
                                                    placeholder="Payment date"
                                                    buttonClassName={inputCls + ' mt-1'}
                                                />
                                            </div>
                                        </div>
                                        {changeDue > 0 && (
                                            <div className="flex items-center justify-between p-3 bg-green-50 dark:bg-green-900/20 rounded-lg">
                                                <span className="text-sm text-green-700 dark:text-green-400">Change Due</span>
                                                <span className="text-sm font-bold text-green-700 dark:text-green-400">{formatCurrency(changeDue, currencyCode)}</span>
                                            </div>
                                        )}
                                        {overpaymentNotAllowed && (
                                            <div className="flex items-center justify-between p-3 bg-red-50 dark:bg-red-900/20 rounded-lg">
                                                <span className="text-sm text-red-700 dark:text-red-400">Overpayment is only allowed for cash payments</span>
                                            </div>
                                        )}
                                        {balanceDue > 0 && paymentEnabled && (
                                            <div className="flex items-center justify-between p-3 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
                                                <span className="text-sm text-amber-700 dark:text-amber-400">Balance Due</span>
                                                <span className="text-sm font-bold text-amber-700 dark:text-amber-400">{formatCurrency(balanceDue, currencyCode)}</span>
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        ) : (
                            <div className="mt-2 rounded-lg bg-slate-50 dark:bg-slate-800/50 p-3 text-sm text-slate-600 dark:text-slate-300">
                                Payments for completed sales are managed from the Sales list payment action so existing payment history stays accurate.
                            </div>
                        )}
                    </FormSection>
                </div>

                {/* Right: Financial Summary */}
                <FormSection title="Financial Summary" icon={Calculator}>
                    <div className="space-y-3 mt-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Gross Subtotal</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.grossSubtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Line Discount</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(totals.discountTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Net Subtotal</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.netSubtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Line Tax</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(totals.taxTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Subtotal</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.lineGrandTotal, currencyCode)}</span>
                        </div>
                        {totals.invoiceDiscountAmount > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Invoice Discount</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(totals.invoiceDiscountAmount, currencyCode)}</span>
                            </div>
                        )}
                        {totals.orderTaxAmount > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Order Tax</span>
                                <span className="text-sm font-medium text-blue-600 dark:text-blue-400">+{formatCurrency(totals.orderTaxAmount, currencyCode)}</span>
                            </div>
                        )}
                        {totals.shippingCharges > 0 && (
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Shipping Charges</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(totals.shippingCharges, currencyCode)}</span>
                            </div>
                        )}
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">Grand Total</span>
                            <span className="text-xl font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(totals.grandTotal, currencyCode)}</span>
                        </div>
                        {paymentEnabled && showPaymentCollection && (
                            <>
                                <div className="flex items-center justify-between py-2 border-t border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">Amount Paid</span>
                                    <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(paidAmount, currencyCode)}</span>
                                </div>
                                <div className="flex items-center justify-between py-2">
                                    <span className="text-sm font-medium text-slate-600 dark:text-slate-300">Balance Due</span>
                                    <span className={`text-lg font-bold ${balanceDue > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                        {formatCurrency(balanceDue, currencyCode)}
                                    </span>
                                </div>
                            </>
                        )}
                        <div className="flex items-center gap-2 pt-2 text-xs text-slate-400">
                            <AlertCircle className="w-3.5 h-3.5" />
                            <span>{totals.lineCount} line item(s) • Stock will be deducted automatically on completion</span>
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* Stock Warning Banner */}
            {hasStockErrors && !draftOnly && (
                <div className="mt-6 rounded-lg border border-red-200 dark:border-red-800 bg-red-50 dark:bg-red-900/20 p-4">
                    <div className="flex items-start gap-2">
                        <AlertCircle className="w-5 h-5 text-red-500 dark:text-red-400 flex-shrink-0 mt-0.5" />
                        <div className="flex-1">
                            <p className="text-sm font-semibold text-red-700 dark:text-red-400">
                                Insufficient stock — cannot save or print until resolved
                            </p>
                            <ul className="mt-1.5 space-y-0.5">
                                {stockErrors.map((err) => (
                                    <li key={err.idx} className="text-xs text-red-600 dark:text-red-400">
                                        • {err.message}
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </div>
            )}

            {draftOnly && (
                <div className="mt-6 rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 p-4">
                    <div className="flex items-start gap-2">
                        <AlertCircle className="w-5 h-5 text-amber-500 dark:text-amber-400 flex-shrink-0 mt-0.5" />
                        <div className="flex-1">
                            <p className="text-sm font-semibold text-amber-700 dark:text-amber-400">
                                Draft mode — no stock will be deducted
                            </p>
                            <p className="text-xs text-amber-600 dark:text-amber-500 mt-1">
                                This sale will be saved as a draft. Stock validation, payment collection, and invoice printing are skipped. You can complete the sale later from the Drafts tab.
                            </p>
                        </div>
                    </div>
                </div>
            )}

            {/* Action Buttons */}
            <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 mt-6 pt-4 border-t border-slate-200 dark:border-slate-800">
                <Button
                    type="button"
                    variant="danger_outline"
                    onClick={onCancel}
                    disabled={saving}
                >
                    Cancel
                </Button>
                {allowDraftSave && (
                    <Button
                        onClick={() => handleSave('DRAFT')}
                        variant={draftOnly ? "primary" : "secondary"}
                        disabled={saving || (!draftOnly && hasStockErrors)}
                        title={(!draftOnly && hasStockErrors) ? 'Resolve stock errors before saving' : ''}
                    >
                        <Save className="w-4 h-4 mr-1" />
                        {isEditMode ? 'Update Draft Sale' : 'Create Draft Sale'}
                    </Button>
                )}
                {!isEditMode && !draftOnly && (
                    <Button
                        onClick={handleSaveAsQuotation}
                        variant="secondary"
                        disabled={saving}
                        title="Save this sale as a quotation. No stock will be deducted or reserved."
                    >
                        <FileText className="w-4 h-4 mr-1" />
                        Save as Quotation
                    </Button>
                )}
                {!isEditMode && !draftOnly && (
                    <Button
                        onClick={handleSaveAsProforma}
                        variant="secondary"
                        disabled={saving}
                        title="Save this sale as a proforma invoice. No stock will be deducted."
                    >
                        <FileText className="w-4 h-4 mr-1" />
                        Save as Proforma
                    </Button>
                )}
                {!draftOnly && (
                    <Button
                        onClick={() => handleSave('COMPLETED')}
                        variant="primary"
                        disabled={saving || hasStockErrors}
                        title={hasStockErrors ? 'Resolve stock errors before completing' : ''}
                    >
                        <Rocket className="w-4 h-4 mr-1" />
                        {isCompletedEdit ? 'Update Sale' : isEditMode ? 'Update Sale' : 'Create Sale'}
                    </Button>
                )}
            </div>

            {shortExpiryWarning && (
                <Modal isOpen={true} onClose={() => { setShortExpiryWarning(null); setPendingSaveStatus(null); }} title="Short-Expiry Product Warning" size="md">
                    <div className="space-y-4">
                        <div className="flex items-start gap-3 p-3 rounded-lg bg-amber-50 dark:bg-amber-900/20 border border-amber-200 dark:border-amber-800">
                            <AlertTriangle className="w-5 h-5 text-amber-600 dark:text-amber-400 flex-shrink-0 mt-0.5" />
                            <div>
                                <p className="text-sm font-medium text-amber-700 dark:text-amber-300">
                                    You are about to sell short-expiry products
                                </p>
                                <p className="text-xs text-amber-600 dark:text-amber-400 mt-1">
                                    The following items draw from batches expiring within 30 days. Please verify before proceeding.
                                </p>
                            </div>
                        </div>
                        <div className="space-y-2 max-h-60 overflow-y-auto">
                            {shortExpiryWarning.map((item, idx) => (
                                <div key={idx} className="flex items-center justify-between p-2.5 rounded-lg bg-slate-50 dark:bg-slate-800/50 border border-slate-200 dark:border-slate-700">
                                    <div>
                                        <p className="text-sm font-medium text-slate-700 dark:text-slate-200">{item.product_name}</p>
                                        <p className="text-xs text-slate-500 dark:text-slate-400">
                                            Batch: {item.batch_number} • Qty: {item.quantity}
                                        </p>
                                    </div>
                                    <span className="text-xs font-medium text-amber-700 dark:text-amber-400 px-2 py-1 rounded-full bg-amber-100 dark:bg-amber-900/30">
                                        {item.days_left < 0 ? `Expired: ${item.expiry_date}` : item.days_left === 0 ? 'Expires today' : `${item.days_left}d left (${item.expiry_date})`}
                                    </span>
                                </div>
                            ))}
                        </div>
                        <div className="flex justify-end gap-2 pt-1">
                            <button
                                type="button"
                                onClick={() => { setShortExpiryWarning(null); setPendingSaveStatus(null); }}
                                className="px-4 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-transparent border border-slate-300 dark:border-slate-700 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800 transition"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                onClick={() => {
                                    const status = pendingSaveStatus;
                                    setShortExpiryWarning(null);
                                    setPendingSaveStatus(null);
                                    handleSave(status, true);
                                }}
                                className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium text-white bg-amber-600 rounded-lg hover:bg-amber-700 transition"
                            >
                                <AlertTriangle className="w-4 h-4" />
                                Confirm Sale
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

            <ReceiptPrintModal
                isOpen={!!receiptPreviewId}
                onClose={() => setReceiptPreviewId(null)}
                url={receiptPreviewId ? `api/sales/${receiptPreviewId}/receipt` : ''}
                paperWidth={receiptPaperWidth}
            />
        </FormContainer>
    );
}
