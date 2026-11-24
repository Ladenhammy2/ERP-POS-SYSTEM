import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import { printUrl } from '../../../../lib/printDoc';
import {
    useToast, Button, FormContainer, FormSection,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, DateChooser, Modal,
    sanitizeInteger, blockNonIntegerKeys,
} from '../../../../components/shared';
import CartTable from '../../../../components/shared/CartTable';
import { useIdempotentSubmit } from '../../../../components/shared/useIdempotentSubmit';
import { useEnabledModules } from '../../../../navigation/enabledModules';
import {
    Hash, Calendar, Users, Package, Calculator, CreditCard, FileText,
    Search, Undo2, AlertCircle, CheckCircle, ArrowLeft, RotateCcw, Repeat,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

const CONDITION_OPTIONS = [
    { value: 'RESALABLE', label: t('Resalable') },
    { value: 'DAMAGED', label: t('Damaged') },
    { value: 'DEFECTIVE', label: t('Defective') },
    { value: 'EXPIRED', label: t('Expired') },
    { value: 'OTHER', label: t('Other') },
];

const REASON_OPTIONS = [
    { value: 'CUSTOMER_RETURN', label: t('Customer Return') },
    { value: 'DAMAGED', label: t('Damaged') },
    { value: 'WRONG_PRODUCT', label: t('Wrong Product') },
    { value: 'DEFECTIVE', label: t('Defective') },
    { value: 'WRONG_SIZE', label: t('Wrong Size') },
    { value: 'OTHER', label: t('Other') },
];

const REFUND_METHOD_OPTIONS = [
    { value: 'CASH', label: t('Cash') },
    { value: 'BANK_TRANSFER', label: t('Bank Transfer') },
    { value: 'CHEQUE', label: t('Cheque') },
    { value: 'MOBILE_MONEY', label: t('Mobile Money') },
    { value: 'CASH_UNLINKED', label: t('Cash (Unlinked)') },
    { value: 'STORE_CREDIT', label: t('Store Credit') },
];

const SETTLEMENT_METHOD_OPTIONS = [
    { value: 'CASH', label: t('Cash') },
    { value: 'BANK_TRANSFER', label: t('Bank Transfer') },
    { value: 'CHEQUE', label: t('Cheque') },
    { value: 'MOBILE_MONEY', label: t('Mobile Money') },
    { value: 'STORE_CREDIT', label: t('Store Credit') },
];

/**
 * Returned line totals, mirroring SalesReturnService::processReturn exactly —
 * inclusive-tax lines keep line_total at the taxable base (price already
 * contains tax); exclusive lines add tax on top.
 */
function returnLineTotals(item, qty) {
    const grossBase = qty * item.unit_price;
    const discountAmount = item.discount_type === 'PERCENTAGE'
        ? grossBase * (item.discount_value / 100)
        : item.discount_type === 'FIXED'
        ? Math.min(grossBase, item.discount_value)
        : 0;
    const taxableBase = grossBase - discountAmount;
    const rate = (item.tax_rate || 0) / 100;
    const inclusive = !!item.tax_inclusive && rate > 0;
    const taxAmount = inclusive
        ? taxableBase - taxableBase / (1 + rate)
        : taxableBase * rate;
    const netBase = inclusive ? taxableBase - taxAmount : taxableBase;
    const lineTotal = inclusive ? taxableBase : taxableBase + taxAmount;
    return { grossBase, discountAmount, netBase, taxableBase, taxAmount, lineTotal };
}

export default function CreateSalesReturnPage({ saleId, onCancel }) {
    const [searchTerm, setSearchTerm] = useState('');
    const [saleData, setSaleData] = useState(null);
    const [returnableItems, setReturnableItems] = useState([]);
    const [returnQtys, setReturnQtys] = useState({});
    const [returnConditions, setReturnConditions] = useState({});
    const [loading, setLoading] = useState(false);
    const [processing, setProcessing] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const { toDateInputValue } = useDateFormatter();
    const [returnDate, setReturnDate] = useState(() => toDateInputValue(new Date()));
    const [reason, setReason] = useState('CUSTOMER_RETURN');
    const [notes, setNotes] = useState('');
    const [refundMethod, setRefundMethod] = useState('CASH_UNLINKED');
    const [isExchange, setIsExchange] = useState(false);
    const [exchangeRows, setExchangeRows] = useState([]);
    const [settlementMethod, setSettlementMethod] = useState('CASH');
    const [settlementAccountId, setSettlementAccountId] = useState('');
    const [paymentAccountId, setPaymentAccountId] = useState('');
    const [paymentAccounts, setPaymentAccounts] = useState([]);
    const enabledModules = useEnabledModules();
    const accountingEnabled = enabledModules?.includes('Accounting') ?? false;
    const [refundReferenceNo, setRefundReferenceNo] = useState('');
    const [resultModal, setResultModal] = useState(null);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';

    useEffect(() => {
        if (saleId) {
            loadSale(saleId);
        }
        if (accountingEnabled) {
            axios.get('accounting/api/payment-accounts')
                .then((res) => setPaymentAccounts(res.data.data || []))
                .catch(() => setPaymentAccounts([]));
        }
    }, [saleId, accountingEnabled]);

    const loadSale = useCallback(async (id) => {
        setLoading(true);
        try {
            const res = await axios.get(`api/sales/${id}/returnable`);
            const data = res.data.data;
            setSaleData(data.sale);
            setReturnableItems(data.items || []);
            setReturnQtys({});
            setReturnConditions({});
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load sale'));
            setSaleData(null);
            setReturnableItems([]);
        } finally {
            setLoading(false);
        }
    }, [toast]);

    const handleSearch = async () => {
        if (!searchTerm.trim()) {
            toast.error(t('Please enter an invoice number'));
            return;
        }
        setLoading(true);
        try {
            const res = await axios.get('api/sales', { params: { search: searchTerm.trim() } });
            const sales = res.data.data || [];
            const found = sales.find((s) => s.invoice_no === searchTerm.trim());
            if (!found) {
                toast.error(t('Invoice not found'));
                setLoading(false);
                return;
            }
            await loadSale(found.id);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to search sales'));
            setLoading(false);
        }
    };

    // Exchange: product picked → row shaped like the sales cart (server
    // resolves real tax/pricing the same way at checkout time).
    const handleExchangeProductSelect = useCallback((product) => {
        const price = product.selling_price || 0;
        const newRow = {
            product_id: product.id,
            product_name: product.name,
            product_sku: product.sku || '',
            batch_id: '',
            batch_label: '',
            available_qty: product.available_qty,
            track_stock: !!product.track_stock,
            batches: product.batches || [],
            quantity: '1',
            unit_price: String(price),
            discount_type: 'NONE',
            discount_value: '',
            tax_rate: String(product.tax_rate ?? 0),
            tax_rate_id: product.tax_rate_id ?? null,
            tax_type: product.tax_type || 'exclusive',
        };
        if (product.batches && product.batches.length > 0) {
            const first = product.batches[0];
            newRow.batch_id = String(first.id);
            newRow.batch_label = first.batch_number;
            newRow.available_qty = first.current_quantity;
        }
        return newRow;
    }, []);

    const exchangeColumns = useMemo(() => [
        {
            key: 'product', label: t('Product'), width: '240px',
            render: (row) => (
                <div className="flex flex-col">
                    <span className="font-medium text-slate-700 dark:text-slate-200">{row.product_name || '—'}</span>
                    {row.product_sku && <span className="text-xs text-slate-400">SKU: {row.product_sku}</span>}
                </div>
            ),
        },
        {
            key: 'batch', label: t('Batch'), width: '110px',
            render: (row, updateRow) => row.batches?.length ? (
                <select
                    value={row.batch_id}
                    onChange={(e) => {
                        updateRow('batch_id', e.target.value);
                        const b = row.batches.find((x) => String(x.id) === e.target.value);
                        if (b) updateRow('batch_label', b.batch_number);
                    }}
                    className={inputCls + ' text-xs'}
                >
                    {row.batches.map((b) => (
                        <option key={b.id} value={b.id}>{b.batch_number} ({b.current_quantity})</option>
                    ))}
                </select>
            ) : <span className="text-xs text-slate-400">—</span>,
        },
        {
            key: 'quantity', label: t('Qty'), width: '80px',
            render: (row, updateRow) => (
                <input
                    type="number" min="0.01" step="1"
                    value={row.quantity}
                    onKeyDown={blockNonIntegerKeys}
                    onChange={(e) => updateRow('quantity', sanitizeInteger(e.target.value))}
                    className={inputCls + ' text-center'}
                />
            ),
        },
        {
            key: 'unit_price', label: t('Unit Price'), width: '110px',
            render: (row, updateRow) => (
                <input
                    type="number" min="0" step="0.01"
                    value={row.unit_price}
                    onChange={(e) => updateRow('unit_price', e.target.value)}
                    className={inputCls + ' text-right'}
                />
            ),
        },
        {
            key: 'line_total', label: t('Total'), width: '110px', className: 'text-right', cellClassName: 'text-right',
            render: (row) => {
                const qty = parseFloat(row.quantity) || 0;
                const price = parseFloat(row.unit_price) || 0;
                const base = qty * price;
                const rate = (parseFloat(row.tax_rate) || 0) / 100;
                const total = row.tax_type === 'inclusive' ? base : base * (1 + rate);
                return <span className="text-sm font-medium text-slate-700 dark:text-slate-200">{formatCurrency(total, currencyCode)}</span>;
            },
        },
    ], [formatCurrency, currencyCode]);

    const handleQtyChange = (saleItemId, value, maxQty) => {
        const qty = Math.max(0, Math.min(parseFloat(value) || 0, maxQty));
        setReturnQtys((prev) => ({ ...prev, [saleItemId]: qty }));
    };

    const handleConditionChange = (saleItemId, value) => {
        setReturnConditions((prev) => ({ ...prev, [saleItemId]: value }));
    };

    const returnCalc = useMemo(() => {
        let grossSubtotal = 0;
        let discountTotal = 0;
        let netSubtotal = 0;
        let taxTotal = 0;
        let returnTotal = 0;
        let returnQtyCount = 0;
        const selectedItems = [];

        const computedLines = [];
        returnableItems.forEach((item) => {
            const qty = parseFloat(returnQtys[item.sale_item_id] || 0);
            if (qty <= 0) return;

            const line = returnLineTotals(item, qty);
            computedLines.push({ item, qty, line });
        });

        // Apportion the invoice-level discount and order tax the same way
        // the backend does — each returned line's share is weighted by its
        // slice of the invoice's line totals, and rounding residue lands on
        // the last line so full coverage sums exactly.
        const invoiceLineTotal = Math.max(0.0001, returnableItems.reduce((s, i) => s + parseFloat(i.line_total || 0), 0));
        const invoiceDiscount = saleData ? parseFloat(saleData.invoice_discount_amount || 0) : 0;
        const orderTax = saleData ? parseFloat(saleData.order_tax_amount || 0) : 0;

        if (computedLines.length > 0 && (invoiceDiscount > 0 || orderTax > 0)) {
            const returnedWeight = computedLines.reduce((s, c) => s + c.line.lineTotal, 0);
            const discountTarget = Math.round(invoiceDiscount * returnedWeight / invoiceLineTotal * 10000) / 10000;
            const orderTaxTarget = Math.round(orderTax * returnedWeight / invoiceLineTotal * 10000) / 10000;
            let discountAllocated = 0;
            let orderTaxAllocated = 0;

            computedLines.forEach((c, idx) => {
                const weight = c.line.lineTotal / invoiceLineTotal;
                const isLast = idx === computedLines.length - 1;
                const discountShare = isLast
                    ? Math.round((discountTarget - discountAllocated) * 10000) / 10000
                    : Math.round(invoiceDiscount * weight * 10000) / 10000;
                const orderTaxShare = isLast
                    ? Math.round((orderTaxTarget - orderTaxAllocated) * 10000) / 10000
                    : Math.round(orderTax * weight * 10000) / 10000;
                discountAllocated += discountShare;
                orderTaxAllocated += orderTaxShare;
                c.line.netBase -= discountShare;
                c.line.taxAmount += orderTaxShare;
                c.line.lineTotal = c.line.netBase + c.line.taxAmount;
            });
        }

        computedLines.forEach(({ item, qty, line }) => {
            grossSubtotal += line.grossBase;
            discountTotal += line.discountAmount;
            netSubtotal += line.netBase;
            taxTotal += line.taxAmount;
            returnTotal += line.lineTotal;
            returnQtyCount += qty;

            selectedItems.push({
                sale_item_id: item.sale_item_id,
                quantity: qty,
                condition: returnConditions[item.sale_item_id] || 'RESALABLE',
            });
        });

        const originalSaleTotal = saleData ? parseFloat(saleData.grand_total) : 0;
        const originalPaid = saleData ? parseFloat(saleData.amount_paid) : 0;
        const netSale = originalSaleTotal - returnTotal;
        const customerPosition = netSale - originalPaid;

        let newDue, refund;
        if (customerPosition > 0.01) {
            newDue = customerPosition;
            refund = 0;
        } else if (Math.abs(customerPosition) <= 0.01) {
            newDue = 0;
            refund = 0;
        } else {
            newDue = 0;
            refund = Math.abs(customerPosition);
        }

        return {
            grossSubtotal, discountTotal, netSubtotal, taxTotal, returnTotal,
            originalSaleTotal, originalPaid, netSale, newDue, refund,
            selectedItems, returnQtyCount,
            hasItems: selectedItems.length > 0,
            lineCount: selectedItems.length,
        };
    }, [returnableItems, returnQtys, returnConditions, saleData]);

    // Replacement-items total for the exchange preview — same line math as
    // a sale (exclusive/inclusive tax per product's configured type).
    const exchangeCalc = useMemo(() => {
        let newTotal = 0;
        const validRows = [];
        exchangeRows.forEach((row) => {
            if (!row.product_id) return;
            const qty = parseFloat(row.quantity) || 0;
            const price = parseFloat(row.unit_price) || 0;
            const grossBase = qty * price;
            const disc = row.discount_type === 'PERCENTAGE'
                ? grossBase * (parseFloat(row.discount_value) || 0) / 100
                : row.discount_type === 'FIXED'
                ? Math.min(grossBase, parseFloat(row.discount_value) || 0)
                : 0;
            const taxableBase = grossBase - disc;
            const rate = (parseFloat(row.tax_rate) || 0) / 100;
            const inclusive = row.tax_type === 'inclusive' && rate > 0;
            const lineTotal = inclusive
                ? taxableBase
                : taxableBase + taxableBase * rate;
            newTotal += lineTotal;
            validRows.push({
                product_id: parseInt(row.product_id),
                batch_id: row.batch_id ? parseInt(row.batch_id) : null,
                quantity: qty,
                unit_price: price,
                discount_type: row.discount_type || 'NONE',
                discount_value: parseFloat(row.discount_value) || 0,
                tax_rate_id: row.tax_rate_id ?? null,
            });
        });

        const creditApplied = Math.min(returnCalc.refund, newTotal);
        const difference = newTotal - creditApplied;
        return { newTotal, creditApplied, difference, validRows };
    }, [exchangeRows, returnCalc.refund]);

    const handleProcessReturn = () => guard(async () => {
        if (!returnCalc.hasItems) {
            toast.error(t('Please enter at least one return quantity'));
            return;
        }
        if (isExchange && exchangeCalc.validRows.length === 0) {
            toast.error(t('Add at least one replacement item, or turn off exchange'));
            return;
        }
        if (!isExchange && returnCalc.refund > 0 && !refundMethod) {
            toast.error(t('Please select a refund method'));
            return;
        }

        setProcessing(true);
        try {
            const res = isExchange
                ? await axios.post('api/sale-exchanges', {
                    client_request_id: requestId(),
                    sale_id: saleData.id,
                    return_date: returnDate,
                    return_items: returnCalc.selectedItems,
                    new_items: exchangeCalc.validRows,
                    reason,
                    notes: notes || null,
                    refund_method: saleData?.customer_id ? 'STORE_CREDIT' : 'CASH',
                    settlement_method: exchangeCalc.difference > 0 ? settlementMethod : null,
                    settlement_account_id: settlementAccountId || null,
                    settlement_reference_no: refundReferenceNo || null,
                })
                : await axios.post('api/sales-returns', {
                    client_request_id: requestId(),
                    sale_id: saleData.id,
                    return_date: returnDate,
                    items: returnCalc.selectedItems,
                    reason,
                    notes: notes || null,
                    refund_method: returnCalc.refund > 0 ? refundMethod : null,
                    payment_account_id: returnCalc.refund > 0 && paymentAccountId ? paymentAccountId : null,
                    refund_reference_no: refundReferenceNo || null,
                });
            const d = res.data.data;
            // Exchange responses nest the return + new sale; flatten for the
            // shared result modal.
            setResultModal(d.sales_return ? {
                ...d.sales_return,
                id: d.sales_return.id,
                return_number: d.sales_return.return_number,
                original_sale_invoice: d.sales_return.original_sale?.invoice_no ?? saleData?.invoice_no,
                return_total: d.exchange.return_total,
                net_sale_total: d.exchange.new_sale_total,
                refund_required: d.exchange.refund_amount,
                new_due: d.sales_return.new_due,
                new_sale_invoice: d.new_sale?.invoice_no ?? null,
                exchange: d.exchange,
            } : d);
            toast.success(isExchange ? t('Exchange processed successfully') : t('Sales return processed successfully'));
            rotateRequestId();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to process return'));
        } finally {
            setProcessing(false);
        }
    });

    const handleResultClose = () => {
        setResultModal(null);
        onCancel();
    };

    const printPdf = (id) => {
        return printUrl(`api/sales-returns/${id}/pdf`, 'Sales Return');
    };

    // ─── Search step (no sale loaded yet) ───────────────────────────
    if (!saleData && !loading) {
        return (
            <FormContainer
                title={t('New Sales Return')}
                description={t('Process a customer return against an original sale')}
                onBack={onCancel}
                backLabel={t('Back to Sales Returns')}
            >
                <fieldset className="border border-slate-300 dark:border-slate-700 rounded-lg p-6 bg-slate-50/50 dark:bg-slate-800/30">
                    <legend className="px-2 text-sm font-semibold text-indigo-600 dark:text-indigo-400 flex items-center gap-1.5">
                        <Search className="w-4 h-4" />
                        {t('Search Original Invoice')}
                    </legend>
                    <div className="flex gap-3 mt-2">
                        <input
                            type="text"
                            value={searchTerm}
                            onChange={(e) => setSearchTerm(e.target.value)}
                            onKeyDown={(e) => e.key === 'Enter' && handleSearch()}
                            placeholder={t('Enter invoice number (e.g. INV-2026-00001)')}
                            className={inputCls + ' flex-1'}
                        />
                        <Button onClick={handleSearch} disabled={loading}>
                            <Search className="w-4 h-4 mr-1" />
                            {t('Search')}
                        </Button>
                    </div>
                    <p className="mt-3 text-xs text-slate-400 flex items-center gap-1.5">
                        <AlertCircle className="w-3.5 h-3.5" />
                        {t('Only completed sales can be returned. Enter the invoice number exactly as it appears on the invoice.')}
                    </p>
                </fieldset>
            </FormContainer>
        );
    }

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading sale details...')}</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={t('New Sales Return')}
            description={t('Process a customer return against invoice {no}', { no: saleData?.invoice_no || '' })}
            onBack={onCancel}
            backLabel={t('Back to Sales Returns')}
        >
            {/* ─── Header Meta ─────────────────────────────────────── */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                <div className="grid grid-cols-1 md:grid-cols-5 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> {t('Invoice Number')}
                        </label>
                        <input
                            value={saleData?.invoice_no || ''}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Users className="w-3 h-3" /> {t('Customer')}
                        </label>
                        <input
                            value={saleData?.customer?.name || t('Walk-in Customer')}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> {t('Return Date')}
                        </label>
                        <DateChooser
                            value={returnDate}
                            onChange={(val) => setReturnDate(val)}
                            name="return_date"
                            placeholder={t('Select date')}
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <RotateCcw className="w-3 h-3" /> {t('Reason')}
                        </label>
                        <select
                            value={reason}
                            onChange={(e) => setReason(e.target.value)}
                            className={inputCls + ' mt-1.5'}
                        >
                            {REASON_OPTIONS.map((o) => (
                                <option key={o.value} value={o.value}>{t(o.label)}</option>
                            ))}
                        </select>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400">
                            Items
                        </label>
                        <input
                            value={t('{count} item(s)', { count: returnCalc.lineCount })}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                        />
                    </div>
                </div>
            </div>

            {/* ─── Original Sale Summary ───────────────────────────── */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                <div className="grid grid-cols-2 md:grid-cols-4 gap-4">
                    <div>
                        <div className="text-xs text-slate-400 dark:text-slate-500">{t('Sale Date')}</div>
                        <div className="text-sm font-medium text-slate-700 dark:text-slate-200 mt-0.5">
                            {saleData?.sale_date || '—'}
                        </div>
                    </div>
                    <div>
                        <div className="text-xs text-slate-400 dark:text-slate-500">{t('Original Total')}</div>
                        <div className="text-sm font-medium text-slate-700 dark:text-slate-200 mt-0.5">
                            {formatCurrency(saleData?.grand_total || 0, currencyCode)}
                        </div>
                    </div>
                    <div>
                        <div className="text-xs text-slate-400 dark:text-slate-500">{t('Amount Paid')}</div>
                        <div className="text-sm font-medium text-slate-700 dark:text-slate-200 mt-0.5">
                            {formatCurrency(saleData?.amount_paid || 0, currencyCode)}
                        </div>
                    </div>
                    <div>
                        <div className="text-xs text-slate-400 dark:text-slate-500">{t('Balance Due')}</div>
                        <div className="text-sm font-medium text-slate-700 dark:text-slate-200 mt-0.5">
                            {formatCurrency(saleData?.balance_due || 0, currencyCode)}
                        </div>
                    </div>
                </div>
            </div>

            {/* ─── Return Items Table ──────────────────────────────── */}
            <div>
                <fieldset className="border border-slate-300 dark:border-slate-700 rounded-lg p-4 bg-slate-50/50 dark:bg-slate-800/30">
                    <legend className="px-2 text-sm font-semibold text-indigo-600 dark:text-indigo-400 flex items-center gap-1.5">
                        <Package className="w-4 h-4" />
                        {t('Returned Items')}
                    </legend>
                    <div className="overflow-x-auto mt-2">
                        <table className="w-full">
                            <thead>
                                <tr className="border-b border-slate-200 dark:border-slate-700">
                                    <th className="text-left py-2 px-3 text-xs font-medium text-slate-500 dark:text-slate-400">{t('Product')}</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-slate-500 dark:text-slate-400">{t('Sold')}</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-slate-500 dark:text-slate-400">{t('Returned')}</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-slate-500 dark:text-slate-400">{t('Returnable')}</th>
                                    <th className="text-center py-2 px-3 text-xs font-medium text-slate-500 dark:text-slate-400">{t('Unit Price')}</th>
                                    <th className="text-center py-2 px-3 text-xs font-medium text-slate-500 dark:text-slate-400">{t('Return Qty')}</th>
                                    <th className="text-left py-2 px-3 text-xs font-medium text-slate-500 dark:text-slate-400">{t('Condition')}</th>
                                    <th className="text-right py-2 px-3 text-xs font-medium text-slate-500 dark:text-slate-400">{t('Line Total')}</th>
                                </tr>
                            </thead>
                            <tbody>
                                {returnableItems.map((item) => {
                                    const qty = parseFloat(returnQtys[item.sale_item_id] || 0);
                                    const { lineTotal } = returnLineTotals(item, qty);

                                    return (
                                        <tr key={item.sale_item_id} className="border-b border-slate-100 dark:border-slate-800">
                                            <td className="py-3 px-3">
                                                <div className="text-sm font-medium text-slate-700 dark:text-slate-200">{item.product_name}</div>
                                                {item.sku && <div className="text-xs text-slate-400">SKU: {item.sku}</div>}
                                            </td>
                                            <td className="text-right py-3 px-3 text-sm text-slate-500 dark:text-slate-400">{toFixed(item.original_qty)}</td>
                                            <td className="text-right py-3 px-3 text-sm text-slate-500 dark:text-slate-400">{toFixed(item.already_returned)}</td>
                                            <td className="text-right py-3 px-3 text-sm font-medium text-slate-700 dark:text-slate-200">{toFixed(item.returnable)}</td>
                                            <td className="text-center py-3 px-3 text-sm text-slate-600 dark:text-slate-400">
                                                {formatCurrency(item.unit_price, currencyCode)}
                                            </td>
                                            <td className="text-center py-3 px-3">
                                                <input
                                                    type="number"
                                                    min="0"
                                                    max={item.returnable}
                                                    step="1"
                                                    value={returnQtys[item.sale_item_id] || ''}
                                                    onKeyDown={blockNonIntegerKeys}
                                                    onChange={(e) => handleQtyChange(item.sale_item_id, sanitizeInteger(e.target.value), item.returnable)}
                                                    className={inputCls + ' text-center w-20'}
                                                    placeholder="0"
                                                />
                                            </td>
                                            <td className="py-3 px-3">
                                                <select
                                                    value={returnConditions[item.sale_item_id] || 'RESALABLE'}
                                                    onChange={(e) => handleConditionChange(item.sale_item_id, e.target.value)}
                                                    className={inputCls + ' text-xs'}
                                                >
                                                    {CONDITION_OPTIONS.map((o) => (
                                                        <option key={o.value} value={o.value}>{t(o.label)}</option>
                                                    ))}
                                                </select>
                                            </td>
                                            <td className="text-right py-3 px-3 text-sm font-medium text-slate-700 dark:text-slate-200">
                                                {qty > 0 ? formatCurrency(lineTotal, currencyCode) : '—'}
                                            </td>
                                        </tr>
                                    );
                                })}
                            </tbody>
                        </table>
                    </div>
                    <div className="mt-3 flex items-center gap-2 text-xs text-slate-400">
                        <AlertCircle className="w-3.5 h-3.5" />
                        <span>
                            {t('Resalable items restore stock & reverse COGS. Damaged/Defective/Expired items are written off (no stock restored).')}
                        </span>
                    </div>
                </fieldset>
            </div>

            {/* ─── Exchange toggle ─────────────────────────────────── */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 flex items-center justify-between">
                <label className="flex items-center gap-3 cursor-pointer">
                    <input
                        type="checkbox"
                        checked={isExchange}
                        onChange={(e) => {
                            setIsExchange(e.target.checked);
                            if (!e.target.checked) setExchangeRows([]);
                        }}
                        className="w-4 h-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                    />
                    <span className="text-sm font-medium text-slate-700 dark:text-slate-200 flex items-center gap-1.5">
                        <Repeat className="w-4 h-4 text-indigo-500" />
                        {t('Exchange — take replacement items in the same transaction')}
                    </span>
                </label>
                {isExchange && (
                    <span className="text-xs text-slate-400">
                        {t('Return credit applies to the new sale first; any difference is collected or kept as store credit.')}
                    </span>
                )}
            </div>

            {/* ─── Exchange: replacement items + settlement ────────── */}
            {isExchange && (
                <div className="space-y-4">
                    <CartTable
                        title={t('Replacement Items')}
                        titleIcon={Package}
                        columns={exchangeColumns}
                        rows={exchangeRows}
                        onRowsChange={setExchangeRows}
                        searchEndpoint="api/sales/search-products"
                        searchParams={{ branch_id: saleData?.branch_id ?? undefined }}
                        searchPlaceholder={t('Search product by name, SKU, or barcode to add...')}
                        resultLabel={(p) => p.name}
                        resultSublabel={(p) => [
                            p.sku ? `${t('SKU')}: ${p.sku}` : '',
                            p.track_stock ? `${t('Stock')}: ${p.available_qty}` : `${t('Stock')}: ${t('N/A')}`,
                            `${t('Retail')}: ${formatCurrency(p.selling_price, currencyCode)}`,
                        ].filter(Boolean).join(' • ')}
                        onProductSelect={handleExchangeProductSelect}
                        isItemDisabled={(p) => p.track_stock && p.available_qty <= 0}
                        minRows={0}
                    />

                    {exchangeCalc.validRows.length > 0 && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 space-y-3">
                            <div className="flex items-center justify-between py-1">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('Return Credit')}</span>
                                <span className="text-sm font-medium text-amber-600 dark:text-amber-400">
                                    {formatCurrency(returnCalc.refund, currencyCode)}
                                    {returnCalc.refund > 0 && (
                                        <span className="text-xs text-slate-400 ml-2">
                                            ({saleData?.customer_id ? t('store credit') : t('cash')})
                                        </span>
                                    )}
                                </span>
                            </div>
                            <div className="flex items-center justify-between py-1 border-t border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">{t('New Items Total')}</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(exchangeCalc.newTotal, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-1 border-t border-slate-100 dark:border-slate-800">
                                <span className="text-sm font-medium text-slate-600 dark:text-slate-300">
                                    {exchangeCalc.difference > 0.0001 ? t('Customer Pays Difference') : (returnCalc.refund - exchangeCalc.newTotal) > 0.0001 ? t('Credit Left on Account') : t('Even Exchange')}
                                </span>
                                <span className={`text-lg font-bold ${exchangeCalc.difference > 0.0001 ? 'text-indigo-600 dark:text-indigo-400' : 'text-green-600 dark:text-green-400'}`}>
                                    {exchangeCalc.difference > 0.0001
                                        ? formatCurrency(exchangeCalc.difference, currencyCode)
                                        : formatCurrency(Math.max(0, returnCalc.refund - exchangeCalc.newTotal), currencyCode)}
                                </span>
                            </div>
                            {exchangeCalc.difference > 0.0001 && (
                                <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 pt-2">
                                    <div>
                                        <label className="text-xs text-slate-500">{t('Payment Method')}</label>
                                        <select
                                            value={settlementMethod}
                                            onChange={(e) => setSettlementMethod(e.target.value)}
                                            className={inputCls + ' mt-1'}
                                        >
                                            {SETTLEMENT_METHOD_OPTIONS
                                                .filter((o) => o.value !== 'STORE_CREDIT' || saleData?.customer_id)
                                                .map((o) => (
                                                    <option key={o.value} value={o.value}>{t(o.label)}</option>
                                                ))}
                                        </select>
                                    </div>
                                    {paymentAccounts.length > 0 && settlementMethod !== 'STORE_CREDIT' && (
                                        <div>
                                            <label className="text-xs text-slate-500">{t('Account')}</label>
                                            <select
                                                value={settlementAccountId}
                                                onChange={(e) => setSettlementAccountId(e.target.value)}
                                                className={inputCls + ' mt-1'}
                                            >
                                                <option value="">{t('Auto — from method')}</option>
                                                {paymentAccounts.map((a) => (
                                                    <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                                ))}
                                            </select>
                                        </div>
                                    )}
                                    <div>
                                        <label className="text-xs text-slate-500">{t('Reference No')}</label>
                                        <input
                                            type="text"
                                            value={refundReferenceNo}
                                            onChange={(e) => setRefundReferenceNo(e.target.value)}
                                            className={inputCls + ' mt-1'}
                                            placeholder={t('Cheque # / Transaction ID')}
                                        />
                                    </div>
                                </div>
                            )}
                        </div>
                    )}
                </div>
            )}

            {/* ─── Refund Details (only if refund required) ────────── */}
            {returnCalc.refund > 0 && !isExchange && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <FormSection title={t('Refund Method')} icon={CreditCard}>
                        <div>
                            <label className="text-xs text-slate-500">{t('Refund Method')}</label>
                            <select
                                value={refundMethod}
                                onChange={(e) => setRefundMethod(e.target.value)}
                                className={inputCls + ' mt-1'}
                            >
                                {REFUND_METHOD_OPTIONS.map((o) => (
                                    <option key={o.value} value={o.value}>{t(o.label)}</option>
                                ))}
                            </select>
                        </div>
                        {refundMethod === 'STORE_CREDIT' && (
                            <div className="sm:col-span-2 flex items-center justify-between p-3 bg-indigo-50 dark:bg-indigo-900/20 rounded-lg">
                                <span className="text-sm text-indigo-700 dark:text-indigo-300">{t("Refund issues as store credit on the customer's balance")}</span>
                                <span className="text-sm font-bold text-indigo-700 dark:text-indigo-300">
                                    {formatCurrency(saleData?.customer?.credit_balance ?? 0, currencyCode)} {t('held')}
                                </span>
                            </div>
                        )}
                        {paymentAccounts.length > 0 && refundMethod !== 'STORE_CREDIT' && (
                            <div>
                                <label className="text-xs text-slate-500">{t('Pay From Account')}</label>
                                <select
                                    value={paymentAccountId}
                                    onChange={(e) => setPaymentAccountId(e.target.value)}
                                    className={inputCls + ' mt-1'}
                                >
                                    <option value="">{t('Auto — from refund method')}</option>
                                    {paymentAccounts.map((a) => (
                                        <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                    ))}
                                </select>
                            </div>
                        )}
                        <div>
                            <label className="text-xs text-slate-500">{t('Reference No')}</label>
                            <input
                                type="text"
                                value={refundReferenceNo}
                                onChange={(e) => setRefundReferenceNo(e.target.value)}
                                className={inputCls + ' mt-1'}
                                placeholder={t('Cheque # / Transaction ID')}
                            />
                        </div>
                        {returnCalc.refund > 0 && (
                            <div className="sm:col-span-2 flex items-center justify-between p-3 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
                                <span className="text-sm text-amber-700 dark:text-amber-400">{t('Refund Amount')}</span>
                                <span className="text-sm font-bold text-amber-700 dark:text-amber-400">
                                    {formatCurrency(returnCalc.refund, currencyCode)}
                                </span>
                            </div>
                        )}
                    </FormSection>

                    <FormSection title={t('Notes')} icon={FileText} columns={1}>
                        <textarea
                            value={notes}
                            onChange={(e) => setNotes(e.target.value)}
                            rows={4}
                            placeholder={t('Any additional notes about this return...')}
                            className={inputCls + ' mt-1 resize-none'}
                        />
                    </FormSection>
                </div>
            )}

            {/* ─── Notes (when no refund required) ─────────────────── */}
            {returnCalc.refund <= 0 && (
                <FormSection title={t('Notes')} icon={FileText} columns={1}>
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={3}
                        placeholder={t('Any additional notes about this return...')}
                        className={inputCls + ' mt-1 resize-none'}
                    />
                </FormSection>
            )}

            {/* ─── Summary Footer ──────────────────────────────────── */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Left: Return Impact on Sale */}
                <FormSection title={t('Return Impact on Original Sale')} icon={Calculator}>
                    <div className="space-y-3 sm:col-span-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Original Sale Total')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(returnCalc.originalSaleTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Less: Return Total')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(returnCalc.returnTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Sale After Return')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(returnCalc.netSale, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Previously Paid')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(returnCalc.originalPaid, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('New Customer Due')}</span>
                            <span className={`text-lg font-bold ${returnCalc.newDue > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                {formatCurrency(returnCalc.newDue, currencyCode)}
                            </span>
                        </div>
                    </div>
                </FormSection>

                {/* Right: Financial Summary */}
                <FormSection title={t('Financial Summary')} icon={Calculator}>
                    <div className="space-y-3 sm:col-span-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Gross Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(returnCalc.grossSubtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Line Discount')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(returnCalc.discountTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Subtotal')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(returnCalc.netSubtotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Line Tax')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(returnCalc.taxTotal, currencyCode)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Return Total')}</span>
                            <span className="text-xl font-bold text-red-600 dark:text-red-400">{formatCurrency(returnCalc.returnTotal, currencyCode)}</span>
                        </div>
                        {returnCalc.refund > 0 && (
                            <>
                                <div className="flex items-center justify-between py-2 border-t border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">{t('Refund to Customer')}</span>
                                    <span className="text-sm font-medium text-amber-600 dark:text-amber-400">{formatCurrency(returnCalc.refund, currencyCode)}</span>
                                </div>
                                <div className="flex items-center justify-between py-2">
                                    <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('New Customer Due')}</span>
                                    <span className={`text-lg font-bold ${returnCalc.newDue > 0 ? 'text-red-600 dark:text-red-400' : 'text-green-600 dark:text-green-400'}`}>
                                        {formatCurrency(returnCalc.newDue, currencyCode)}
                                    </span>
                                </div>
                            </>
                        )}
                        <div className="flex items-center gap-2 pt-2 text-xs text-slate-400">
                            <AlertCircle className="w-3.5 h-3.5" />
                            <span>{t('{lines} item(s) • {units} units being returned', { lines: returnCalc.lineCount, units: toFixed(returnCalc.returnQtyCount) })}</span>
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* ─── Action Buttons ──────────────────────────────────── */}
            <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-200 dark:border-slate-800">
                <Button onClick={onCancel} variant="danger_outline" disabled={processing}>
                    {t('Cancel')}
                </Button>
                <Button
                    onClick={handleProcessReturn}
                    variant="primary"
                    disabled={processing || !returnCalc.hasItems || (isExchange && exchangeCalc.validRows.length === 0)}
                    className={isExchange ? 'bg-indigo-600 hover:bg-indigo-700' : 'bg-red-600 hover:bg-red-700'}
                >
                    {isExchange ? <Repeat className="w-4 h-4 mr-1" /> : <Undo2 className="w-4 h-4 mr-1" />}
                    {processing ? t('Processing...') : (isExchange ? t('Process Exchange') : t('Create Sales Return'))}
                </Button>
            </div>

            {/* ─── Result Modal ────────────────────────────────────── */}
            <Modal
                isOpen={!!resultModal}
                onClose={handleResultClose}
                title={t('Return Completed')}
                size="md"
            >
                {resultModal && (
                    <div className="space-y-4">
                        <div className="flex items-center justify-center">
                            <div className="w-16 h-16 rounded-full bg-green-100 dark:bg-green-900/30 flex items-center justify-center">
                                <CheckCircle className="w-8 h-8 text-green-600 dark:text-green-400" />
                            </div>
                        </div>
                        <div className="text-center">
                            <h3 className="text-lg font-bold text-slate-800 dark:text-white">{t('Return Processed Successfully')}</h3>
                            <p className="text-sm text-slate-500 dark:text-slate-400 mt-1">{t('Return No')}: {resultModal.return_number}</p>
                        </div>
                        <div className="bg-slate-50 dark:bg-slate-800 rounded-lg p-4 space-y-2">
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t('Invoice')}</span>
                                <span className="font-medium text-slate-700 dark:text-slate-200">{resultModal.original_sale_invoice}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t('Returned')}</span>
                                <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(resultModal.return_total, currencyCode)}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t('New Sale Total')}</span>
                                <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(resultModal.net_sale_total, currencyCode)}</span>
                            </div>
                            <div className="flex justify-between text-sm">
                                <span className="text-slate-500 dark:text-slate-400">{t('Previously Paid')}</span>
                                <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(resultModal.original_paid, currencyCode)}</span>
                            </div>
                            {resultModal.new_sale_invoice && (
                                <div className="flex justify-between text-sm pt-2 border-t border-slate-200 dark:border-slate-700">
                                    <span className="text-slate-500 dark:text-slate-400">{t('New Sale')}</span>
                                    <span className="font-medium text-indigo-600 dark:text-indigo-400">{resultModal.new_sale_invoice}</span>
                                </div>
                            )}
                            {resultModal.exchange && (
                                <div className="flex justify-between text-sm">
                                    <span className="text-slate-500 dark:text-slate-400">{t('Exchange Outcome')}</span>
                                    <span className="font-medium text-slate-700 dark:text-slate-200 capitalize">{t(resultModal.exchange.outcome)}</span>
                                </div>
                            )}
                            {resultModal.refund_required > 0 ? (
                                <div className="flex justify-between text-sm pt-2 border-t border-slate-200 dark:border-slate-700">
                                    <span className="font-bold text-slate-700 dark:text-slate-200">{t('Refund')}</span>
                                    <span className="font-bold text-amber-600 dark:text-amber-400">{formatCurrency(resultModal.refund_required, currencyCode)}</span>
                                </div>
                            ) : (
                                <div className="flex justify-between text-sm pt-2 border-t border-slate-200 dark:border-slate-700">
                                    <span className="font-bold text-slate-700 dark:text-slate-200">{t('New Due')}</span>
                                    <span className="font-bold text-slate-700 dark:text-slate-200">{formatCurrency(resultModal.new_due, currencyCode)}</span>
                                </div>
                            )}
                        </div>
                        <div className="flex justify-end gap-3 pt-2">
                            <Button variant="danger_outline" onClick={handleResultClose}>
                                {t('Close')}
                            </Button>
                            <Button onClick={() => printPdf(resultModal.id)}>
                                {t('Print Return Receipt')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>
        </FormContainer>
    );
}
