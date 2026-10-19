import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, Button, FormContainer, FormSection, Modal,
    useCurrencyFormatter, useCompanySettings, useDateFormatter, DateChooser, AsyncSelect, sanitizeInteger, blockNonIntegerKeys,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import {
    PackageOpen, ArrowLeft, Plus, Trash2, Save, Rocket, AlertCircle,
    Calendar, Hash, DollarSign, FileText, Package, GitBranch,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

function emptyRow(costPrice = '') {
    return {
        batch_number: '',
        mfg_date: '',
        expiry_date: '',
        quantity: '',
        unit_cost: costPrice,
        notes: '',
    };
}

export default function OpeningStockPage({ product, onCancel }) {
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const { formatCurrency, formatAmount, toFixed } = useCurrencyFormatter();
    const { settings, company } = useCompanySettings();
    const { toDateInputValue } = useDateFormatter();
    const [referenceNo, setReferenceNo] = useState('');
    const [entryDate, setEntryDate] = useState(() => toDateInputValue(new Date()));
    const [notes, setNotes] = useState('');
    const productCost = product?.cost_price ? String(product.cost_price) : '';
    const [rows, setRows] = useState([emptyRow(productCost)]);
    const [existingHeaders, setExistingHeaders] = useState([]);
    const [editingHeaderId, setEditingHeaderId] = useState(null);
    const [branchId, setBranchId] = useState('');
    // User confirmed receiving already-expired stock (single-product page —
    // the flag applies to the whole save).
    const [receiveExpiredConfirmed, setReceiveExpiredConfirmed] = useState(false);
    const [expiredConfirm, setExpiredConfirm] = useState(null); // {status, message}
    const toast = useToast();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || 'Main Company';

    const fetchInitialData = useCallback(async () => {
        if (!product?.id) {
            setLoading(false);
            return;
        }
        try {
            const [refRes, existingRes] = await Promise.all([
                axios.get('api/opening-stock/next-reference'),
                axios.get('api/opening-stock', { params: { product_id: product.id } }),
            ]);
            setReferenceNo(refRes.data.data.reference_no);

            const headers = existingRes.data.data || [];
            setExistingHeaders(headers);

            const draftHeader = headers.find((h) => h.status === 'draft');
            if (draftHeader) {
                setEditingHeaderId(draftHeader.id);
                setReferenceNo(draftHeader.reference_no);
                setBranchId(draftHeader.branch_id ? String(draftHeader.branch_id) : '');
                setEntryDate(draftHeader.entry_date ? draftHeader.entry_date.split('T')[0] : toDateInputValue(new Date()));
                setNotes(draftHeader.notes || '');
                if (draftHeader.items && draftHeader.items.length > 0) {
                    setRows(draftHeader.items.map((item) => ({
                        batch_number: item.batch_number || '',
                        mfg_date: item.mfg_date ? item.mfg_date.split('T')[0] : '',
                        expiry_date: item.expiry_date ? item.expiry_date.split('T')[0] : '',
                        quantity: String(item.quantity ?? ''),
                        unit_cost: String(item.unit_cost ?? ''),
                        notes: item.notes || '',
                    })));
                }
            }
        } catch {
            toast.error('Failed to load opening stock data');
        } finally {
            setLoading(false);
        }
    }, [product?.id]);

    useEffect(() => {
        fetchInitialData();
    }, [fetchInitialData]);

    const totals = useMemo(() => {
        const totalQty = rows.reduce((sum, r) => sum + (parseFloat(r.quantity) || 0), 0);
        const totalValue = rows.reduce((sum, r) => {
            const qty = parseFloat(r.quantity) || 0;
            const cost = parseFloat(r.unit_cost) || 0;
            return sum + qty * cost;
        }, 0);
        return { totalQty, totalValue, lineCount: rows.length };
    }, [rows]);

    const updateRow = (idx, field, value) => {
        setRows((prev) => prev.map((r, i) => (i === idx ? { ...r, [field]: value } : r)));
    };

    const addRow = () => setRows((prev) => [...prev, emptyRow(productCost)]);
    const removeRow = (idx) => setRows((prev) => prev.filter((_, i) => i !== idx));

    const autoBatch = (idx) => {
        const generated = 'BATCH-' + Date.now().toString(36).toUpperCase() + '-' + (idx + 1);
        updateRow(idx, 'batch_number', generated);
    };

    const validate = (status) => {
        if (!product?.id) {
            toast.error('No product selected');
            return false;
        }
        if (!entryDate) {
            toast.error('Entry date is required');
            return false;
        }
        for (let i = 0; i < rows.length; i++) {
            const r = rows[i];
            if (!r.quantity || parseFloat(r.quantity) <= 0) {
                toast.error(`Row ${i + 1}: Quantity must be greater than 0`);
                return false;
            }
            if (!r.unit_cost || parseFloat(r.unit_cost) < 0) {
                toast.error(`Row ${i + 1}: Unit cost is required`);
                return false;
            }
            if (status === 'posted' && product.expiry_tracking && !r.expiry_date) {
                toast.error(`Row ${i + 1}: Expiry date is required — this product is expiry-tracked`);
                return false;
            }
            if (r.mfg_date && r.expiry_date && r.expiry_date <= r.mfg_date) {
                toast.error(`Row ${i + 1}: Expiry date must be after manufacturing date`);
                return false;
            }
        }
        return true;
    };

    const buildPayload = (status, expiredOk = receiveExpiredConfirmed) => ({
        client_request_id: requestId(),
        product_id: product.id,
        branch_id: branchId ? parseInt(branchId) : null,
        entry_date: entryDate,
        notes: notes || null,
        status,
        items: rows.map((r) => ({
            batch_number: r.batch_number || null,
            mfg_date: r.mfg_date || null,
            expiry_date: r.expiry_date || null,
            quantity: parseFloat(r.quantity) || 0,
            unit_cost: parseFloat(r.unit_cost) || 0,
            notes: r.notes || null,
            receive_expired: expiredOk,
        })),
    });

    const handleSave = (status, expiredOk = receiveExpiredConfirmed) => guard(async () => {
        if (!validate(status)) return;
        setSaving(true);
        try {
            const payload = buildPayload(status, expiredOk);
            let res;
            if (editingHeaderId) {
                res = await axios.put(`api/opening-stock/${editingHeaderId}`, payload);
            } else {
                res = await axios.post('api/opening-stock', payload);
            }
            toast.success(status === 'posted'
                ? 'Opening stock posted successfully'
                : 'Opening stock saved as draft');
            rotateRequestId();
            if (status === 'posted') {
                onCancel?.();
            } else {
                setEditingHeaderId(res.data.data.id);
            }
        } catch (err) {
            const data = err.response?.data;
            // Receiving already-expired stock needs an explicit confirm —
            // the batch lands unsellable; the flag proves it was deliberate.
            if (data?.receiving_expired) {
                setExpiredConfirm({ status, message: data.message });
            } else {
                toast.error(data?.message || 'Failed to save opening stock');
            }
        } finally {
            setSaving(false);
        }
    });

    const confirmExpiredReceipt = () => {
        setReceiveExpiredConfirmed(true);
        const status = expiredConfirm.status;
        setExpiredConfirm(null);
        handleSave(status, true);
    };

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">Loading opening stock...</div>
            </div>
        );
    }

    if (!product) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">No product selected.</div>
            </div>
        );
    }

    return (
        <FormContainer
            title="Opening Stock Entry"
            subtitle={product.name}
            icon={PackageOpen}
            actions={
                <Button onClick={onCancel} variant="danger_outline">
                    <ArrowLeft className="w-4 h-4 mr-1" />
                    Back to Products
                </Button>
            }
        >
            {/* Header Meta */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 mb-6">
                <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> Reference #
                        </label>
                        <input
                            value={referenceNo}
                            readOnly
                            className={inputClsRo + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Package className="w-3 h-3" /> Product
                        </label>
                        <input
                            value={product.name}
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
                            <Calendar className="w-3 h-3" /> Entry Date
                        </label>
                        <DateChooser
                            value={entryDate}
                            onChange={(val) => setEntryDate(val)}
                            name="entry_date"
                            placeholder="Select date"
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                </div>
                {product.sku && (
                    <div className="mt-3 text-xs text-slate-400">
                        SKU: {product.sku} {product.barcode ? `| Barcode: ${product.barcode}` : ''}
                    </div>
                )}
                {existingHeaders.length > 0 && (
                    <div className="mt-3 flex items-center gap-2 flex-wrap">
                        <span className="text-xs text-slate-400">Existing entries:</span>
                        {existingHeaders.map((h) => (
                            <span
                                key={h.id}
                                className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${h.status === 'posted' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400'}`}
                            >
                                {h.reference_no} ({h.status})
                            </span>
                        ))}
                    </div>
                )}
            </div>

            {/* Item Entry Table */}
            <fieldset className="border border-slate-300 dark:border-slate-700 rounded-lg p-4 bg-slate-50/50 dark:bg-slate-800/30 mb-6">
                <legend className="px-2 text-sm font-semibold text-indigo-600 dark:text-indigo-400 flex items-center gap-1.5">
                    <PackageOpen className="w-4 h-4" />
                    Line Items
                </legend>
                <div className="overflow-x-auto mt-2">
                    <table className="w-full text-sm border border-slate-200 dark:border-slate-700 rounded-lg">
                        <thead className="bg-slate-50 dark:bg-slate-800/50">
                            <tr>
                                <th className="px-2 py-2 text-center font-medium text-slate-500 dark:text-slate-400 w-8">#</th>
                                <th className="px-2 py-2 text-right font-medium text-slate-500 dark:text-slate-400 w-40">Qty</th>
                                <th className="px-2 py-2 text-right font-medium text-slate-500 dark:text-slate-400 w-40">Unit Cost</th>
                                <th className="px-2 py-2 text-left font-medium text-slate-500 dark:text-slate-400 w-60">Batch / Lot #</th>
                                <th className="px-2 py-2 text-left font-medium text-slate-500 dark:text-slate-400 w-60">Mfg Date</th>
                                <th className="px-2 py-2 text-left font-medium text-slate-500 dark:text-slate-400 w-60">Exp Date</th>
                                <th className="px-2 py-2 text-right font-medium text-slate-500 dark:text-slate-400 w-28">Subtotal</th>
                                <th className="px-2 py-2 text-left font-medium text-slate-500 dark:text-slate-400">Notes</th>
                                <th className="px-2 py-2 text-center font-medium text-slate-500 dark:text-slate-400 w-10"></th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-slate-100 dark:divide-slate-800">
                            {rows.map((row, idx) => {
                                const qty = parseFloat(row.quantity) || 0;
                                const cost = parseFloat(row.unit_cost) || 0;
                                const subtotal = toFixed(qty * cost);
                                return (
                                    <tr key={idx} className="hover:bg-slate-50 dark:hover:bg-slate-800/30">
                                        <td className="px-2 py-2 text-center text-slate-400 text-xs">{idx + 1}</td>
                                        <td className="px-2 py-2">
                                            <input
                                                type="number"
                                                step="1"
                                                min="0"
                                                value={row.quantity}
                                                onChange={(e) => updateRow(idx, 'quantity', sanitizeInteger(e.target.value))}
                                                onKeyDown={blockNonIntegerKeys}
                                                placeholder="0"
                                                className={inputCls + ' text-right'}
                                            />
                                        </td>
                                        <td className="px-2 py-2">
                                            <input
                                                type="number"
                                                step="any"
                                                min="0"
                                                value={row.unit_cost}
                                                onChange={(e) => updateRow(idx, 'unit_cost', e.target.value)}
                                                placeholder="0.00"
                                                className={inputCls + ' text-right'}
                                            />
                                        </td>
                                        <td className="px-2 py-2">
                                            <div className="flex items-center gap-1">
                                                <input
                                                    value={row.batch_number}
                                                    onChange={(e) => updateRow(idx, 'batch_number', e.target.value)}
                                                    placeholder="BATCH-001"
                                                    className={inputCls + ' w-28'}
                                                />
                                                <button
                                                    type="button"
                                                    onClick={() => autoBatch(idx)}
                                                    className="text-xs px-2 py-1 rounded bg-indigo-50 text-indigo-600 hover:bg-indigo-100 dark:bg-indigo-900/30 dark:text-indigo-400 whitespace-nowrap"
                                                >
                                                    Auto
                                                </button>
                                            </div>
                                        </td>
                                        <td className="px-2 py-2">
                                            <DateChooser
                                                value={row.mfg_date}
                                                onChange={(val) => updateRow(idx, 'mfg_date', val)}
                                                maxDate={row.expiry_date || ''}
                                                placeholder="Select date"
                                                buttonClassName={inputCls + ' w-32'}
                                            />
                                        </td>
                                        <td className="px-2 py-2">
                                            <DateChooser
                                                value={row.expiry_date}
                                                onChange={(val) => updateRow(idx, 'expiry_date', val)}
                                                minDate={row.mfg_date || ''}
                                                placeholder={product?.expiry_tracking ? 'Required' : 'Select date'}
                                                buttonClassName={inputCls + ' w-32' + (product?.expiry_tracking && !row.expiry_date ? ' border-red-400' : '')}
                                            />
                                        </td>
                                        <td className="px-2 py-2 text-right text-slate-700 dark:text-slate-300 font-medium whitespace-nowrap">
                                            {subtotal > 0 ? formatCurrency(subtotal, currencyCode) : '—'}
                                        </td>
                                        <td className="px-2 py-2">
                                            <input
                                                value={row.notes}
                                                onChange={(e) => updateRow(idx, 'notes', e.target.value)}
                                                placeholder="Rack A, Box #2..."
                                                className={inputCls}
                                            />
                                        </td>
                                        <td className="px-2 py-2 text-center">
                                            <button
                                                type="button"
                                                onClick={() => removeRow(idx)}
                                                disabled={rows.length === 1}
                                                className="text-red-400 hover:text-red-600 disabled:opacity-30 disabled:cursor-not-allowed"
                                            >
                                                <Trash2 className="w-4 h-4" />
                                            </button>
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
                <div className="mt-3">
                    <Button onClick={addRow} variant="secondary">
                        <Plus className="w-4 h-4 mr-1" />
                        Add Line Item
                    </Button>
                </div>
            </fieldset>

            {/* Summary Footer */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                <FormSection title="General Notes" icon={FileText}>
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={4}
                        placeholder="Initial audit balance check, remarks..."
                        className={inputCls + ' mt-2 resize-none'}
                    />
                </FormSection>

                <FormSection title="Summary" icon={DollarSign}>
                    <div className="space-y-3 mt-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Total Line Items</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{totals.lineCount}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">Total Quantity</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatAmount(totals.totalQty)} Units</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">Grand Total Value</span>
                            <span className="text-lg font-bold text-slate-800 dark:text-white">
                                {formatCurrency(totals.totalValue, currencyCode)}
                            </span>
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
                    Cancel
                </Button>
                <Button
                    onClick={() => handleSave('draft')}
                    variant="secondary"
                    disabled={saving}
                >
                    <Save className="w-4 h-4 mr-1" />
                    Create Draft Opening Stock
                </Button>
                <Button
                    onClick={() => handleSave('posted')}
                    variant="primary"
                    disabled={saving}
                >
                    <Rocket className="w-4 h-4 mr-1" />
                    Create Opening Stock
                </Button>
            </div>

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
