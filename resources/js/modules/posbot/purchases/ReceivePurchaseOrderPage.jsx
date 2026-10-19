import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, Button, FormContainer, FormSection, CartTable, Modal,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, DateChooser,
    sanitizeInteger, blockNonIntegerKeys, AsyncSelect,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import {
    Hash, Calendar, Truck, FileText, Package, Calculator,
    Pencil, Zap, AlertCircle, PackageCheck, GitBranch, CreditCard, DollarSign, Percent,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

const DISCOUNT_TYPE_OPTIONS = [
    { value: 'NONE', label: 'None' },
    { value: 'FIXED', label: 'Fixed ($)' },
    { value: 'PERCENTAGE', label: 'Pct (%)' },
];

const SHIPPING_STATUS_OPTIONS = [
    { value: 'PENDING', label: 'Pending' },
    { value: 'IN_TRANSIT', label: 'In Transit' },
    { value: 'DELIVERED', label: 'Delivered' },
    { value: 'CANCELLED', label: 'Cancelled' },
];

const PAYMENT_METHOD_OPTIONS = [
    { value: 'CASH', label: 'Cash' },
    { value: 'BANK_TRANSFER', label: 'Bank Transfer' },
    { value: 'CHEQUE', label: 'Cheque' },
    { value: 'MOBILE_MONEY', label: 'Mobile Money' },
    { value: 'CASH_UNLINKED', label: 'Cash (Unlinked)' },
];

function calcLineDiscount(grossUnitCost, qty, discountType, discountValue) {
    const grossLine = (parseFloat(grossUnitCost) || 0) * (parseFloat(qty) || 0);
    const dv = parseFloat(discountValue) || 0;
    let discountAmount = 0;
    if (discountType === 'PERCENTAGE') {
        discountAmount = Math.min(grossLine, grossLine * (dv / 100));
    } else if (discountType === 'FIXED') {
        discountAmount = Math.min(grossLine, dv);
    }
    const netLine = grossLine - discountAmount;
    const netUnitCost = (parseFloat(qty) || 0) > 0 ? netLine / (parseFloat(qty) || 0) : 0;
    return { grossLine, discountAmount, netLine, netUnitCost };
}

export default function ReceivePurchaseOrderPage({ purchaseOrderId, onCancel, onComplete, onEdit }) {
    const toast = useToast();
    const { formatCurrency, formatAmount, toFixed } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { toDateInputValue } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';

    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [grnNumber, setGrnNumber] = useState('');
    const [po, setPo] = useState(null);
    const [supplierId, setSupplierId] = useState('');
    const [supplierInvoiceNo, setSupplierInvoiceNo] = useState('');
    const [receivedDate, setReceivedDate] = useState(() => toDateInputValue(new Date()));
    const [notes, setNotes] = useState('');
    const [rows, setRows] = useState([]);
    const [recordPayment, setRecordPayment] = useState(false);
    const [paymentMethod, setPaymentMethod] = useState('CASH_UNLINKED');
    const [paymentRefNo, setPaymentRefNo] = useState('');
    const [paymentAmount, setPaymentAmount] = useState('');
    const [paymentDate, setPaymentDate] = useState(() => toDateInputValue(new Date()));
    const [paymentNotes, setPaymentNotes] = useState('');
    // Product ids the user confirmed receiving as already-expired stock.
    const [receiveExpiredIds, setReceiveExpiredIds] = useState([]);
    const [expiredConfirm, setExpiredConfirm] = useState(null); // {productId, message}
    const [poPayments, setPoPayments] = useState([]);
    const [poTotalPaid, setPoTotalPaid] = useState(0);

    const fetchInitialData = useCallback(async () => {
        try {
            const grnRes = await axios.get('api/grns/next-grn-number');
            setGrnNumber(grnRes.data.data.grn_number);

            if (purchaseOrderId) {
                await loadPO(purchaseOrderId);
            }
        } catch {
            toast.error('Failed to load initial data');
        } finally {
            setLoading(false);
        }
    }, [purchaseOrderId, toast]);

    const loadPO = useCallback(async (poId) => {
        try {
            setLoading(true);
            const [res, payRes] = await Promise.all([
                axios.get(`api/grns/po-for-receiving/${poId}`),
                axios.get(`api/purchase-orders/${poId}/payments`),
            ]);
            const poData = res.data.data;
            setPo(poData);
            setSupplierId(String(poData.supplier_id));

            const payments = payRes.data.data || [];
            setPoPayments(payments);
            setPoTotalPaid(parseFloat(payRes.data.summary?.total_paid) || 0);

            setRows(poData.items.map((item) => {
                const receivedQty = parseFloat(item.received_qty) || 0;
                const orderedQty = parseFloat(item.ordered_qty) || 0;
                const remaining = Math.max(0, orderedQty - receivedQty);
                return {
                    po_item_id: item.id,
                    product_id: item.product_id,
                    product_name: item.product?.name || '',
                    product_sku: item.product?.sku || '',
                    lot_batch_tracking: item.product?.lot_batch_tracking || false,
                    expiry_tracking: item.product?.expiry_tracking || false,
                    track_stock: item.product?.track_stock !== false,
                    ordered_qty: orderedQty,
                    received_qty: receivedQty,
                    remaining: remaining,
                    receiving_now: '',
                    gross_unit_cost: String(item.unit_cost),
                    discount_type: item.discount_type || 'NONE',
                    discount_value: String(item.discount_value || '0'),
                    batch_no: '',
                    mfg_date: '',
                    expiry_date: '',
                };
            }));
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load PO for receiving');
            setPo(null);
        } finally {
            setLoading(false);
        }
    }, [toast]);

    useEffect(() => {
        fetchInitialData();
    }, [fetchInitialData]);

    const fillAllRemaining = useCallback(() => {
        setRows((prev) => prev.map((r) => ({
            ...r,
            receiving_now: r.remaining > 0 ? String(r.remaining) : '0',
        })));
    }, []);

    const totals = useMemo(() => {
        let totalGross = 0;
        let totalDiscount = 0;
        let totalNet = 0;
        let totalRecvQty = 0;
        let activeLines = 0;

        rows.forEach((r) => {
            const recvNow = parseFloat(r.receiving_now) || 0;
            if (recvNow <= 0) return;
            activeLines++;
            totalRecvQty += recvNow;
            const c = calcLineDiscount(r.gross_unit_cost, recvNow, r.discount_type, r.discount_value);
            totalGross += c.grossLine;
            totalDiscount += c.discountAmount;
            totalNet += c.netLine;
        });

        const poCompletion = po ? (() => {
            const allItems = rows.map((r) => {
                const recvNow = parseFloat(r.receiving_now) || 0;
                return (r.received_qty + recvNow) >= r.ordered_qty;
            });
            if (allItems.every(Boolean)) return 'FULLY_RECEIVED';
            if (activeLines > 0) return 'PARTIALLY_RECEIVED';
            return po.status;
        })() : '';

        return { totalGross, totalDiscount, totalNet, totalRecvQty, activeLines, poCompletion };
    }, [rows, po]);

    const previousReceivedValue = po ? (parseFloat(po.received_grand_total) || 0) : 0;
    const poGrandTotal = previousReceivedValue + totals.totalNet;
    const previousPayments = poTotalPaid;
    const amountPaidNow = recordPayment ? (parseFloat(paymentAmount) || 0) : 0;
    const totalPaidAll = previousPayments + amountPaidNow;
    const balanceDue = Math.max(0, poGrandTotal - totalPaidAll);
    const paymentStatus = totalPaidAll <= 0 ? 'UNPAID' : (totalPaidAll >= poGrandTotal ? 'PAID' : 'PARTIALLY_PAID');
    const canEdit = po && (po.status === 'PENDING' || po.status === 'ORDERED');

    const cartColumns = useMemo(() => [
        {
            key: 'product_name',
            label: 'Product',
            className: 'text-left',
            cellClassName: 'text-left',
            width: '220px',
            render: (row) => (
                <div className="flex flex-col">
                    <span className="font-medium text-slate-700 dark:text-slate-200">{row.product_name || '—'}</span>
                    <div className="flex items-center gap-1.5">
                        <span className="text-xs text-slate-400">{row.product_sku}</span>
                        {row.lot_batch_tracking && (
                            <span className="text-[10px] px-1 py-0.5 rounded bg-blue-100 text-blue-600 dark:bg-blue-900/30 dark:text-blue-400">Batch</span>
                        )}
                        {row.expiry_tracking && (
                            <span className="text-[10px] px-1 py-0.5 rounded bg-orange-100 text-orange-600 dark:bg-orange-900/30 dark:text-orange-400">Expiry</span>
                        )}
                    </div>
                </div>
            ),
        },
        {
            key: 'ordered_qty',
            label: 'Ordered',
            className: 'text-right',
            cellClassName: 'text-right',
            width: '70px',
            render: (row) => <span className="text-slate-600 dark:text-slate-400">{formatAmount(row.ordered_qty)}</span>,
        },
        {
            key: 'received_qty',
            label: 'Recd',
            className: 'text-right',
            cellClassName: 'text-right',
            width: '60px',
            render: (row) => <span className="text-slate-600 dark:text-slate-400">{formatAmount(row.received_qty)}</span>,
        },
        {
            key: 'remaining',
            label: 'Remaining',
            className: 'text-right',
            cellClassName: 'text-right',
            width: '70px',
            render: (row) => <span className="text-slate-600 dark:text-slate-400 font-medium">{formatAmount(row.remaining)}</span>,
        },
        {
            key: 'receiving_now',
            label: 'Recv Now',
            className: 'text-center',
            cellClassName: 'text-center',
            width: '80px',
            render: (row, updateRow, idx, inputCls) => (
                <input
                    type="number"
                    step="1"
                    min="0"
                    max={row.remaining}
                    value={row.receiving_now}
                    onKeyDown={blockNonIntegerKeys}
                    onChange={(e) => updateRow('receiving_now', sanitizeInteger(e.target.value))}
                    className={inputCls + ' text-center'}
                    placeholder="0"
                />
            ),
        },
        {
            key: 'gross_unit_cost',
            label: 'Gross Cost',
            className: 'text-center',
            cellClassName: 'text-center',
            width: '100px',
            render: (row, updateRow, idx, inputCls) => (
                <input
                    type="number"
                    step="0.01"
                    min="0"
                    value={row.gross_unit_cost}
                    onChange={(e) => updateRow('gross_unit_cost', e.target.value)}
                    className={inputCls + ' text-center'}
                    placeholder="0.00"
                />
            ),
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
            key: 'net_unit_cost',
            label: 'Net Unit',
            className: 'text-right',
            cellClassName: 'text-right',
            width: '90px',
            render: (row) => {
                const c = calcLineDiscount(row.gross_unit_cost, row.receiving_now || '0', row.discount_type, row.discount_value);
                return (
                    <span className="text-slate-700 dark:text-slate-300 font-medium text-xs">
                        {formatCurrency(c.netUnitCost, currencyCode)}
                    </span>
                );
            },
        },
        {
            key: 'batch_no',
            label: 'Batch #',
            className: 'text-center',
            cellClassName: 'text-center',
            width: '100px',
            render: (row, updateRow, idx, inputCls) => {
                const batchEnabled = row.lot_batch_tracking || row.expiry_tracking;
                return (
                    <input
                        type="text"
                        value={row.batch_no}
                        onChange={(e) => updateRow('batch_no', e.target.value)}
                        disabled={!batchEnabled}
                        className={inputCls + ' text-center disabled:opacity-50'}
                        placeholder={batchEnabled ? 'B-XXX' : 'N/A'}
                    />
                );
            },
        },
        {
            key: 'mfg_date',
            label: 'MFG Date',
            className: 'text-center',
            cellClassName: 'text-center',
            width: '160px',
            render: (row, updateRow, idx, inputCls) => {
                const batchEnabled = row.lot_batch_tracking || row.expiry_tracking;
                return (
                    <DateChooser
                        value={row.mfg_date}
                        onChange={(val) => updateRow('mfg_date', val)}
                        disabled={!batchEnabled}
                        maxDate={receivedDate || ''}
                        placeholder={batchEnabled ? 'Select date' : 'N/A'}
                        buttonClassName={inputCls + ' text-center disabled:opacity-50'}
                    />
                );
            },
        },
        {
            key: 'expiry_date',
            label: 'Exp Date',
            className: 'text-center',
            cellClassName: 'text-center',
            width: '160px',
            render: (row, updateRow, idx, inputCls) => (
                <DateChooser
                    value={row.expiry_date}
                    onChange={(val) => updateRow('expiry_date', val)}
                    disabled={!row.expiry_tracking}
                    minDate={row.mfg_date || ''}
                    placeholder={row.expiry_tracking ? 'Required' : 'N/A'}
                    buttonClassName={inputCls + ' text-center disabled:opacity-50' + (row.expiry_tracking && !row.expiry_date ? ' border-red-400' : '')}
                />
            ),
        },
    ], [formatCurrency, formatAmount, currencyCode, receivedDate]);

    const validate = () => {
        if (!po) {
            toast.error('Please select a purchase order');
            return false;
        }
        if (!receivedDate) {
            toast.error('Please select a received date');
            return false;
        }
        const activeRows = rows.filter((r) => (parseFloat(r.receiving_now) || 0) > 0);
        if (activeRows.length === 0) {
            toast.error('Please enter a receiving quantity for at least one line');
            return false;
        }
        for (let i = 0; i < activeRows.length; i++) {
            const r = activeRows[i];
            const recvNow = parseFloat(r.receiving_now);
            if (recvNow > r.remaining) {
                toast.error(`Line ${i + 1}: Cannot receive more than remaining quantity (${r.remaining})`);
                return false;
            }
            if (r.expiry_tracking && !r.expiry_date) {
                toast.error(`Line ${i + 1}: expiry date is required — this product is expiry-tracked`);
                return false;
            }
            if (r.mfg_date && r.expiry_date && r.mfg_date >= r.expiry_date) {
                toast.error(`Line ${i + 1}: MFG date must be before expiry date`);
                return false;
            }
            if (r.mfg_date && r.mfg_date > receivedDate) {
                toast.error(`Line ${i + 1}: MFG date cannot be later than received date`);
                return false;
            }
            if (r.discount_type === 'PERCENTAGE') {
                const dv = parseFloat(r.discount_value) || 0;
                if (dv < 0 || dv > 100) {
                    toast.error(`Line ${i + 1}: Percentage discount must be between 0 and 100`);
                    return false;
                }
            }
        }
        if (recordPayment) {
            const amt = parseFloat(paymentAmount);
            if (isNaN(amt) || amt <= 0) {
                toast.error('Please enter a valid payment amount greater than 0');
                return false;
            }
            if (amt > balanceDue + 0.01) {
                toast.error(`Payment amount exceeds remaining balance due (${toFixed(balanceDue)})`);
                return false;
            }
            if (!paymentDate) {
                toast.error('Please select a payment date');
                return false;
            }
        }
        return true;
    };

    const buildPayload = (confirmedExpired = receiveExpiredIds) => {
        const payload = {
            client_request_id: requestId(),
            purchase_order_id: po.id,
            supplier_id: parseInt(supplierId),
            supplier_invoice_no: supplierInvoiceNo || null,
            received_date: receivedDate,
            notes: notes || null,
            items: rows
                .filter((r) => (parseFloat(r.receiving_now) || 0) > 0)
                .map((r) => ({
                    po_item_id: r.po_item_id,
                    product_id: r.product_id,
                    receiving_now: parseFloat(r.receiving_now) || 0,
                    gross_unit_cost: parseFloat(r.gross_unit_cost) || 0,
                    discount_type: r.discount_type,
                    discount_value: parseFloat(r.discount_value) || 0,
                    batch_no: r.batch_no || null,
                    mfg_date: r.mfg_date || null,
                    expiry_date: r.expiry_date || null,
                    receive_expired: confirmedExpired.includes(r.product_id),
                })),
        };
        if (recordPayment && (parseFloat(paymentAmount) || 0) > 0) {
            payload.payment = {
                enabled: true,
                method: paymentMethod,
                reference_no: paymentRefNo || null,
                amount: parseFloat(paymentAmount) || 0,
                date: paymentDate,
                notes: paymentNotes || null,
            };
        }
        return payload;
    };

    const handleConfirm = (confirmedExpired = receiveExpiredIds) => guard(async () => {
        if (!validate()) return;
        setSaving(true);
        try {
            const res = await axios.post('api/grns', buildPayload(confirmedExpired));
            toast.success(res.data.message || 'Goods received note created. Stock updated.');
            rotateRequestId();
            if (onComplete) {
                onComplete();
            } else {
                onCancel?.();
            }
        } catch (err) {
            const data = err.response?.data;
            // Receiving already-expired stock needs an explicit confirm —
            // the batch lands unsellable; the flag proves it was deliberate.
            if (data?.receiving_expired) {
                setExpiredConfirm({ productId: data.product_id, message: data.message });
            } else {
                toast.error(data?.message || 'Failed to create GRN');
            }
        } finally {
            setSaving(false);
        }
    });

    const confirmExpiredReceipt = () => {
        const next = [...receiveExpiredIds, expiredConfirm.productId];
        setReceiveExpiredIds(next);
        setExpiredConfirm(null);
        handleConfirm(next);
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">Loading receiving page...</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={`Goods Receiving Entry (GRN) — ${grnNumber}`}
            description="Record incoming inventory, capture line discounts, assign batch/mfg/expiry details, and post stock updates"
            onBack={onCancel}
            backLabel="Back to List"
        >
            {/* Step 1: Select Vendor & PO */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 mb-6">
                <h3 className="text-xs font-semibold text-slate-400 uppercase tracking-wide mb-4">Step 1: Select Vendor & Purchase Order</h3>
                <div className="grid grid-cols-1 md:grid-cols-5 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Truck className="w-3 h-3" /> Supplier
                        </label>
                        {po ? (
                            <input
                                value={po.supplier?.name || ''}
                                readOnly
                                className={inputClsRo + ' mt-1.5'}
                            />
                        ) : (
                            <select
                                value=""
                                onChange={(e) => loadPO(e.target.value)}
                                className={inputCls + ' mt-1.5'}
                            >
                                <option value="">— Select PO First —</option>
                            </select>
                        )}
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> PO Reference
                        </label>
                        <div className="mt-1.5">
                            <AsyncSelect
                                value={po?.id || ''}
                                onChange={(id) => (id ? loadPO(id) : setPo(null))}
                                endpoint="api/purchase-orders"
                                resolveEndpoint={(id) => `api/purchase-orders/${id}`}
                                itemLabel={(item) => item.po_number || `#${item.id}`}
                                itemSublabel={(item) => `${item.supplier?.name || 'No supplier'} • ${item.status || ''}`}
                                searchParams={{ per_page: 30, status: 'ORDERED,PARTIALLY_RECEIVED' }}
                                placeholder="Search purchase order..."
                                inputClassName="!px-3 !py-2 text-sm"
                            />
                        </div>
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <GitBranch className="w-3 h-3" /> Branch / Location
                        </label>
                        <input
                            value={po ? (po.branch?.name || `${companyName} (Main)`) : ''}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                            placeholder="— Select PO —"
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <FileText className="w-3 h-3" /> Delivery Note / Invoice #
                        </label>
                        <input
                            type="text"
                            value={supplierInvoiceNo}
                            onChange={(e) => setSupplierInvoiceNo(e.target.value)}
                            className={inputCls + ' mt-1.5'}
                            placeholder="DN-99482"
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Calendar className="w-3 h-3" /> Received Date
                        </label>
                        <DateChooser
                            value={receivedDate}
                            onChange={(val) => setReceivedDate(val)}
                            name="received_date"
                            placeholder="Received date"
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                </div>
            </div>

            {/* Step 2: Receiving Grid */}
            {po ? (
                <div className="mb-6">
                    <div className="flex items-center justify-between mb-3">
                        <h3 className="text-xs font-semibold text-slate-400 uppercase tracking-wide flex items-center gap-1.5">
                            <Package className="w-3.5 h-3.5" /> Step 2: Receiving Grid
                        </h3>
                        <button
                            type="button"
                            onClick={fillAllRemaining}
                            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-sm font-medium text-amber-600 dark:text-amber-400 bg-amber-50 dark:bg-amber-900/30 hover:bg-amber-100 dark:hover:bg-amber-900/50 rounded-lg transition"
                        >
                            <Zap className="w-4 h-4" />
                            Fill All Remaining
                        </button>
                    </div>

                    <CartTable
                        columns={cartColumns}
                        rows={rows}
                        onRowsChange={setRows}
                        hideSearch
                        hideRemove
                        inputCls={inputCls}
                        minRows={0}
                    />
                </div>
            ) : (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-12 text-center mb-6">
                    <Package className="w-10 h-10 text-slate-300 mx-auto mb-3" />
                    <p className="text-slate-400 text-sm">Select a Purchase Order above to load items for receiving.</p>
                </div>
            )}

            {/* Step 3: PO-level Invoice Discount, Order Tax & Shipping Details (from PO) */}
            {po && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                    {/* Left: Invoice Discount + Order Tax */}
                    <div className="space-y-6">
                        <FormSection title="Invoice Discount (from PO)" icon={Percent} columns={1}>
                            <div className="grid grid-cols-2 gap-3 mt-2">
                                <div>
                                    <label className="text-xs text-slate-500">Discount Type</label>
                                    <input
                                        value={(DISCOUNT_TYPE_OPTIONS.find((o) => o.value === po.invoice_discount_type)?.label || 'None')}
                                        readOnly
                                        className={inputClsRo + ' mt-1'}
                                    />
                                </div>
                                <div>
                                    <label className="text-xs text-slate-500">Discount Value</label>
                                    <input
                                        value={po.invoice_discount_value ? String(po.invoice_discount_value) : '0'}
                                        readOnly
                                        className={inputClsRo + ' mt-1'}
                                    />
                                </div>
                            </div>
                            {parseFloat(po.invoice_discount_amount) > 0 && (
                                <div className="mt-3 flex items-center justify-between p-3 bg-red-50 dark:bg-red-900/20 rounded-lg">
                                    <span className="text-sm text-red-700 dark:text-red-400">Invoice Discount Amount</span>
                                    <span className="text-sm font-bold text-red-700 dark:text-red-400">-{formatCurrency(po.invoice_discount_amount, currencyCode)}</span>
                                </div>
                            )}
                        </FormSection>

                        <FormSection title="Order Tax (from PO)" icon={Calculator}>
                            <div className="space-y-3 mt-2">
                                <div>
                                    <label className="text-xs text-slate-500">Order Tax Rate (%)</label>
                                    <input
                                        value={po.order_tax_rate ? String(po.order_tax_rate) + '%' : '0%'}
                                        readOnly
                                        className={inputClsRo + ' mt-1'}
                                    />
                                </div>
                                {parseFloat(po.order_tax_amount) > 0 && (
                                    <div className="flex items-center justify-between p-3 bg-blue-50 dark:bg-blue-900/20 rounded-lg">
                                        <span className="text-sm text-blue-700 dark:text-blue-400">Order Tax Amount</span>
                                        <span className="text-sm font-bold text-blue-700 dark:text-blue-400">+{formatCurrency(po.order_tax_amount, currencyCode)}</span>
                                    </div>
                                )}
                            </div>
                        </FormSection>
                    </div>

                    {/* Right: Shipping Details (from PO) */}
                    <FormSection title="Shipping Details (from PO)" icon={Truck} columns={2}>
                        <div className="sm:col-span-2">
                            <label className="text-xs text-slate-500">Shipping Address</label>
                            <div className="mt-1 text-sm text-slate-700 dark:text-slate-200 bg-slate-50 dark:bg-slate-800 rounded-lg p-2 min-h-[40px]">
                                {po.shipping_address || '—'}
                            </div>
                        </div>
                        <div>
                            <label className="text-xs text-slate-500">Shipping Charges</label>
                            <div className="mt-1 text-sm font-medium text-slate-700 dark:text-slate-200">{formatCurrency(po.shipping_charges || 0, currencyCode)}</div>
                        </div>
                        <div>
                            <label className="text-xs text-slate-500">Shipping Status</label>
                            <div className="mt-1">
                                {(() => {
                                    const ssMeta = {
                                        PENDING: { label: 'Pending', cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
                                        IN_TRANSIT: { label: 'In Transit', cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
                                        DELIVERED: { label: 'Delivered', cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
                                        CANCELLED: { label: 'Cancelled', cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
                                    };
                                    const m = ssMeta[po.shipping_status] || { label: po.shipping_status || '—', cls: 'bg-slate-100 text-slate-600' };
                                    return <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${m.cls}`}>{m.label}</span>;
                                })()}
                            </div>
                        </div>
                        <div>
                            <label className="text-xs text-slate-500">Delivered To</label>
                            <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">{po.delivered_to || '—'}</div>
                        </div>
                        <div>
                            <label className="text-xs text-slate-500">Delivery Person</label>
                            <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">{po.delivery_person || '—'}</div>
                        </div>
                        <div className="sm:col-span-2">
                            <label className="text-xs text-slate-500">Shipping Document</label>
                            <div className="mt-1 text-sm text-slate-700 dark:text-slate-200">{po.shipping_document || '—'}</div>
                        </div>
                    </FormSection>
                </div>
            )}

            {/* Notes + Payment Collection (left) & Receiving & Payment Summary (right) */}
            {po && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                    {/* Left column: Notes (top) + Payment Collection (bottom) */}
                    <div className="space-y-6">
                        <FormSection title="Notes" icon={FileText} columns={1}>
                            <textarea
                                value={notes}
                                onChange={(e) => setNotes(e.target.value)}
                                rows={4}
                                placeholder="Any receiving notes, discrepancies, or vendor delivery remarks..."
                                className={inputCls + ' mt-2 resize-none'}
                            />
                        </FormSection>

                        <FormSection title="Payment Collection" icon={CreditCard} columns={1}>
                            <div className="space-y-3 mt-2">
                                <label className="flex items-center gap-2 cursor-pointer">
                                    <input
                                        type="checkbox"
                                        checked={recordPayment}
                                        onChange={(e) => setRecordPayment(e.target.checked)}
                                        className="w-4 h-4 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                                    />
                                    <span className="text-sm text-slate-600 dark:text-slate-300">Collect payment now</span>
                                </label>

                                {recordPayment && (
                                    <>
                                        <div className="grid grid-cols-2 gap-3">
                                            <div>
                                                <label className="text-xs text-slate-500">Method</label>
                                                <select
                                                    value={paymentMethod}
                                                    onChange={(e) => setPaymentMethod(e.target.value)}
                                                    className={inputCls + ' mt-1'}
                                                >
                                                    {PAYMENT_METHOD_OPTIONS.map((m) => (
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
                                                    placeholder={toFixed(balanceDue)}
                                                />
                                                <div className="flex gap-2 mt-1.5">
                                                    <button
                                                        type="button"
                                                        onClick={() => setPaymentAmount(toFixed(totals.totalNet))}
                                                        className="text-xs px-2 py-1 rounded-md bg-indigo-50 dark:bg-indigo-900/30 text-indigo-600 dark:text-indigo-400 hover:bg-indigo-100 dark:hover:bg-indigo-900/50 transition"
                                                    >
                                                        Pay Receipt Value
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => setPaymentAmount(toFixed(Math.max(0, poGrandTotal - previousPayments)))}
                                                        className="text-xs px-2 py-1 rounded-md bg-emerald-50 dark:bg-emerald-900/30 text-emerald-600 dark:text-emerald-400 hover:bg-emerald-100 dark:hover:bg-emerald-900/50 transition"
                                                    >
                                                        Pay Full Balance
                                                    </button>
                                                </div>
                                            </div>
                                        </div>
                                        <div className="grid grid-cols-2 gap-3">
                                            <div>
                                                <label className="text-xs text-slate-500">Reference No</label>
                                                <input
                                                    type="text"
                                                    value={paymentRefNo}
                                                    onChange={(e) => setPaymentRefNo(e.target.value)}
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
                                        <div>
                                            <label className="text-xs text-slate-500">Payment Notes</label>
                                            <input
                                                type="text"
                                                value={paymentNotes}
                                                onChange={(e) => setPaymentNotes(e.target.value)}
                                                className={inputCls + ' mt-1'}
                                                placeholder="Optional"
                                            />
                                        </div>
                                        {balanceDue > 0 && recordPayment && (
                                            <div className="flex items-center justify-between p-3 bg-amber-50 dark:bg-amber-900/20 rounded-lg">
                                                <span className="text-sm text-amber-700 dark:text-amber-400">Remaining Balance Due</span>
                                                <span className="text-sm font-bold text-amber-700 dark:text-amber-400">{formatCurrency(Math.max(0, balanceDue - amountPaidNow), currencyCode)}</span>
                                            </div>
                                        )}
                                    </>
                                )}
                            </div>
                        </FormSection>
                    </div>

                    {/* Right column: Receiving & Payment Summary */}
                    <FormSection title="Receiving & Payment Summary" icon={Calculator} columns={1}>
                        <div className="space-y-3 mt-2">
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Total Received Quantity</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatAmount(totals.totalRecvQty)} units</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">This Receipt Gross Value</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.totalGross, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">This Receipt Discounts</span>
                                <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(totals.totalDiscount, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">This Receipt Net Value</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(totals.totalNet, currencyCode)}</span>
                            </div>
                            <div className="border-t border-slate-200 dark:border-slate-700 my-2 pt-2">
                                <p className="text-xs font-semibold text-slate-400 uppercase tracking-wide mb-2">PO Full Order Breakdown</p>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">PO Line Subtotal</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency((parseFloat(po.gross_subtotal) || 0) - (parseFloat(po.discount_total) || 0) + (parseFloat(po.tax_total) || 0), currencyCode)}</span>
                            </div>
                            {parseFloat(po.invoice_discount_amount) > 0 && (
                                <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">Invoice Discount</span>
                                    <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatCurrency(po.invoice_discount_amount, currencyCode)}</span>
                                </div>
                            )}
                            {parseFloat(po.order_tax_amount) > 0 && (
                                <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">Order Tax</span>
                                    <span className="text-sm font-medium text-blue-600 dark:text-blue-400">+{formatCurrency(po.order_tax_amount, currencyCode)}</span>
                                </div>
                            )}
                            {parseFloat(po.shipping_charges) > 0 && (
                                <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                    <span className="text-sm text-slate-500 dark:text-slate-400">Shipping Charges</span>
                                    <span className="text-sm font-medium text-slate-700 dark:text-slate-300">+{formatCurrency(po.shipping_charges, currencyCode)}</span>
                                </div>
                            )}
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm font-medium text-slate-600 dark:text-slate-300">Current Payable Total</span>
                                <div className="flex flex-col items-end">
                                    {poGrandTotal !== (parseFloat(po.grand_total) || 0) && (
                                        <span className="text-xs text-slate-400 line-through">{formatCurrency(po.grand_total, currencyCode)}</span>
                                    )}
                                    <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(poGrandTotal, currencyCode)}</span>
                                </div>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Previous Payments Total</span>
                                <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatCurrency(previousPayments, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Amount Paid Today</span>
                                <span className="text-sm font-medium text-indigo-600 dark:text-indigo-400">{formatCurrency(amountPaidNow, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm font-medium text-slate-600 dark:text-slate-300">Remaining Balance Due</span>
                                <span className="text-sm font-bold text-amber-600 dark:text-amber-400">{formatCurrency(balanceDue, currencyCode)}</span>
                            </div>
                            <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                                <span className="text-sm text-slate-500 dark:text-slate-400">Stock Status</span>
                                <span className={`text-xs font-medium px-2 py-0.5 rounded-full ${
                                    totals.poCompletion === 'FULLY_RECEIVED'
                                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                                        : 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-400'
                                }`}>
                                    {totals.poCompletion?.replace('_', ' ') || '—'}
                                </span>
                            </div>
                            <div className="flex items-center justify-between py-2">
                                <span className="text-sm font-medium text-slate-600 dark:text-slate-300">Payment Status</span>
                                <span className={`text-xs font-medium px-2 py-0.5 rounded-full ${
                                    paymentStatus === 'PAID'
                                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                                        : paymentStatus === 'PARTIALLY_PAID'
                                            ? 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400'
                                            : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                                }`}>
                                    {paymentStatus.replace('_', ' ')}
                                </span>
                            </div>
                            <div className="flex items-center gap-2 pt-2 text-xs text-slate-400">
                                <AlertCircle className="w-3.5 h-3.5" />
                                <span>Net unit cost (after discounts) is used for stock valuation & batch costing</span>
                            </div>
                        </div>
                    </FormSection>
                </div>
            )}

            {/* Action Buttons */}
            {po && (
                <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 mt-6 pt-4 border-t border-slate-200 dark:border-slate-800">
                    <Button
                        onClick={onCancel}
                        variant="secondary"
                        disabled={saving}
                    >
                        Cancel
                    </Button>
                    {canEdit && onEdit && (
                        <Button
                            onClick={() => onEdit?.(po)}
                            variant="secondary"
                            disabled={saving}
                        >
                            <Pencil className="w-4 h-4 mr-1" />
                            Edit Order
                        </Button>
                    )}
                    <Button
                        onClick={() => handleConfirm()}
                        variant="primary"
                        disabled={saving}
                    >
                        <PackageCheck className="w-4 h-4 mr-1" />
                        Process Receipt & Payment
                    </Button>
                </div>
            )}

            <Modal
                isOpen={!!expiredConfirm}
                onClose={() => setExpiredConfirm(null)}
                title="Receiving expired stock"
                size="md"
                footer={(
                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={() => setExpiredConfirm(null)}>Cancel</Button>
                        <Button variant="primary" onClick={confirmExpiredReceipt}>
                            Receive as expired
                        </Button>
                    </div>
                )}
            >
                <div className="flex items-start gap-3 text-sm text-slate-600 dark:text-slate-300">
                    <AlertCircle className="w-5 h-5 text-amber-500 shrink-0 mt-0.5" />
                    <p>{expiredConfirm?.message}</p>
                </div>
            </Modal>
        </FormContainer>
    );
}
