import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, useT, Button, FormContainer, FormSection, CartTable,
    useCompanySettings, useDateFormatter, useCurrencyFormatter, DateChooser, AsyncSelect, sanitizeInteger, blockNonIntegerKeys,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import {
    SlidersHorizontal, Save, Rocket,
    Calendar, Hash, FileText, Package, GitBranch,
    ArrowUpCircle, ArrowDownCircle,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

const REASON_OPTIONS = [
    { value: 'DAMAGED', label: t('Damaged') },
    { value: 'EXPIRED', label: t('Expired') },
    { value: 'FOUND', label: t('Found Stock') },
    { value: 'SHRINKAGE', label: t('Shrinkage/Theft') },
    { value: 'INTERNAL_USE', label: t('Internal Use') },
    { value: 'CORRECTION', label: t('Data Entry Correction') },
];

function emptyRow() {
    return {
        product_id: '',
        product_name: '',
        batch_id: '',
        current_quantity: 0,
        direction: 'ADD',
        adjusted_quantity: '',
        new_quantity: 0,
        reason: 'CORRECTION',
        notes: '',
        batches: [],
        unit_cost: 0,
    };
}

export default function StockAdjustmentPage({ adjustmentId, onBack }) {
    const toast = useToast();
    const t = useT();
    const { company } = useCompanySettings();
    const { toDateInputValue } = useDateFormatter();
    const { formatAmount } = useCurrencyFormatter();
    const companyName = company?.name || t('Main Company');
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [referenceNo, setReferenceNo] = useState('');
    const [adjustmentDate, setAdjustmentDate] = useState(() => toDateInputValue(new Date()));
    const [notes, setNotes] = useState('');
    const [rows, setRows] = useState([]);
    const [editingHeaderId, setEditingHeaderId] = useState(adjustmentId || null);
    const [existingHeaders, setExistingHeaders] = useState([]);
    const [branchId, setBranchId] = useState('');

    const fetchInitialData = useCallback(async () => {
        try {
            if (adjustmentId) {
                // Editing a specific adjustment from the listing page.
                const [refRes, detailRes] = await Promise.all([
                    axios.get('api/stock-adjustments/next-reference'),
                    axios.get(`api/stock-adjustments/${adjustmentId}`),
                ]);
                setReferenceNo(refRes.data.data.reference_no);

                const header = detailRes.data.data;
                if (header) {
                    setEditingHeaderId(header.id);
                    setReferenceNo(header.reference_no);
                    setBranchId(header.branch_id ? String(header.branch_id) : '0');
                    setAdjustmentDate(header.adjustment_date ? String(header.adjustment_date).split('T')[0] : toDateInputValue(new Date()));
                    setNotes(header.notes || '');
                    setRows((header.items || []).map((item) => ({
                        product_id: item.product_id,
                        product_name: item.product?.name || '',
                        batch_id: item.batch_id || '',
                        current_quantity: parseFloat(item.current_quantity) || 0,
                        direction: item.direction,
                        adjusted_quantity: String(item.adjusted_quantity ?? ''),
                        new_quantity: parseFloat(item.new_quantity) || 0,
                        reason: item.reason,
                        notes: item.notes || '',
                        batches: [],
                        unit_cost: parseFloat(item.unit_cost) || 0,
                    })));
                }
            } else {
                const [refRes, existingRes, branchRes] = await Promise.all([
                    axios.get('api/stock-adjustments/next-reference'),
                    axios.get('api/stock-adjustments', { params: { status: 'draft' } }),
                    axios.get('api/branches/search'),
                ]);
                setReferenceNo(refRes.data.data.reference_no);
                // Default to the session working location; '0' (Head Office)
                // when none is pinned and the user has company-level access.
                setBranchId(
                    branchRes.data.current_id ? String(branchRes.data.current_id)
                        : branchRes.data.has_company_access ? '0' : ''
                );

                const headers = existingRes.data.data || [];
                setExistingHeaders(headers);

                const draftHeader = headers[0];
                if (draftHeader && draftHeader.items?.length > 0) {
                    setEditingHeaderId(draftHeader.id);
                    setReferenceNo(draftHeader.reference_no);
                    setBranchId(draftHeader.branch_id ? String(draftHeader.branch_id) : '0');
                    setAdjustmentDate(draftHeader.adjustment_date ? draftHeader.adjustment_date.split('T')[0] : toDateInputValue(new Date()));
                    setNotes(draftHeader.notes || '');
                    setRows(draftHeader.items.map((item) => ({
                        product_id: item.product_id,
                        product_name: item.product?.name || '',
                        batch_id: item.batch_id || '',
                        current_quantity: parseFloat(item.current_quantity) || 0,
                        direction: item.direction,
                        adjusted_quantity: String(item.adjusted_quantity ?? ''),
                        new_quantity: parseFloat(item.new_quantity) || 0,
                        reason: item.reason,
                        notes: item.notes || '',
                        batches: [],
                        unit_cost: parseFloat(item.unit_cost) || 0,
                    })));
                }
            }
        } catch {
            toast.error(t('Failed to load stock adjustment data'));
        } finally {
            setLoading(false);
        }
    }, [adjustmentId]);

    useEffect(() => {
        fetchInitialData();
    }, [fetchInitialData]);

    // Value basis mirrors the P&L report: the bound batch's own intake
    // cost when one is picked, otherwise the product's current cost.
    const rowUnitCost = useCallback((row) => {
        const batch = row.batch_id ? row.batches?.find((b) => String(b.id) === String(row.batch_id)) : null;
        return parseFloat(batch?.unit_cost ?? row.unit_cost) || 0;
    }, []);

    const rowLineValue = useCallback((row) => (parseFloat(row.adjusted_quantity) || 0) * rowUnitCost(row), [rowUnitCost]);

    const totals = useMemo(() => {
        let totalIncrease = 0;
        let totalDecrease = 0;
        let valueIncrease = 0;
        let valueDecrease = 0;
        rows.forEach((r) => {
            const qty = parseFloat(r.adjusted_quantity) || 0;
            const val = qty * (r.batch_id
                ? (parseFloat(r.batches?.find((b) => String(b.id) === String(r.batch_id))?.unit_cost) || 0)
                : (parseFloat(r.unit_cost) || 0));
            if (r.direction === 'ADD') { totalIncrease += qty; valueIncrease += val; }
            else { totalDecrease += qty; valueDecrease += val; }
        });
        return {
            lineCount: rows.length,
            totalIncrease,
            totalDecrease,
            net: totalIncrease - totalDecrease,
            valueIncrease,
            valueDecrease,
            netValue: valueIncrease - valueDecrease,
        };
    }, [rows]);

    const handleProductSelect = useCallback(async (product) => {
        try {
            const stockRes = await axios.get('api/stock-adjustments/product-stock', {
                params: { product_id: product.id, branch_id: branchId || null },
            });
            const stockData = stockRes.data.data;
            return {
                product_id: product.id,
                product_name: product.name,
                batch_id: '',
                current_quantity: stockData.current_stock,
                direction: 'ADD',
                adjusted_quantity: '',
                new_quantity: stockData.current_stock,
                reason: 'CORRECTION',
                notes: '',
                batches: stockData.batches || [],
                unit_cost: parseFloat(stockData.cost_price) || 0,
            };
        } catch {
            toast.error(t('Failed to fetch product stock'));
            return null;
        }
    }, [toast, branchId]);

    // Stock figures and batch lists are per-location — when the branch
    // changes, refetch each row's stock so current_quantity isn't stale.
    const handleBranchChange = useCallback(async (val) => {
        setBranchId(val);
        const productIds = [...new Set(rows.map((r) => parseInt(r.product_id)).filter((id) => id > 0))];
        if (productIds.length === 0) return;
        try {
            const results = await Promise.all(productIds.map((pid) =>
                axios.get('api/stock-adjustments/product-stock', {
                    params: { product_id: pid, branch_id: val === '' ? undefined : val },
                }).then((res) => [pid, res.data.data]).catch(() => null)
            ));
            const byId = new Map(results.filter(Boolean));
            setRows((prev) => prev.map((r) => {
                const stock = byId.get(parseInt(r.product_id));
                if (!r.product_id || !stock) return r;
                const batches = stock.batches || [];
                const batchStillValid = r.batch_id && batches.some((b) => String(b.id) === String(r.batch_id));
                const adjusted = parseFloat(r.adjusted_quantity);
                const delta = isNaN(adjusted) ? 0 : (r.direction === 'SUBTRACT' ? -adjusted : adjusted);
                return {
                    ...r,
                    current_quantity: stock.current_stock,
                    new_quantity: stock.current_stock + delta,
                    batches,
                    batch_id: batchStillValid ? r.batch_id : '',
                    unit_cost: parseFloat(stock.cost_price) || r.unit_cost,
                };
            }));
        } catch {
            // Keep stale figures on failure — the backend re-derives stock anyway.
        }
    }, [rows]);

    const cartColumns = useMemo(() => [
        {
            key: 'product_name',
            label: t('Product'),
            render: (row) => (
                <div className="flex flex-col">
                    <span className="font-medium text-slate-700 dark:text-slate-200">{row.product_name || '—'}</span>
                    {row.product_id && (
                        <span className="text-xs text-slate-400">{t('ID: {id}', { id: row.product_id })}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'batch_id',
            label: t('Batch / Lot'),
            className: 'text-left',
            width: '12rem',
            render: (row, update) => (
                <select
                    value={row.batch_id}
                    onChange={(e) => update('batch_id', e.target.value)}
                    disabled={!row.batches || row.batches.length === 0}
                    className={inputCls}
                >
                    <option value="">{t('— None —')}</option>
                    {row.batches?.map((b) => (
                        <option key={b.id} value={b.id}>
                            {b.batch_number} ({b.current_quantity}){b.expiry_date ? ` · ${t('exp')} ${String(b.expiry_date).slice(0, 10)}` : ''}
                        </option>
                    ))}
                </select>
            ),
        },
        {
            key: 'current_quantity',
            label: t('Current'),
            className: 'text-right',
            width: '5rem',
            render: (row) => (
                <span className="text-slate-600 dark:text-slate-300 font-medium">{row.current_quantity}</span>
            ),
        },
        {
            key: 'direction',
            label: t('Direction'),
            className: 'text-center',
            width: '7rem',
            render: (row, update) => (
                <div className="flex items-center rounded-lg border border-slate-200 dark:border-slate-700 overflow-hidden">
                    <button
                        type="button"
                        onClick={() => {
                            update('direction', 'ADD');
                            const adjQty = parseFloat(row.adjusted_quantity) || 0;
                            update('new_quantity', row.current_quantity + adjQty);
                        }}
                        className={`flex-1 px-2 py-1.5 text-xs font-medium flex items-center justify-center gap-1 ${
                            row.direction === 'ADD'
                                ? 'bg-green-500 text-white'
                                : 'bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700'
                        }`}
                    >
                        <ArrowUpCircle className="w-3.5 h-3.5" /> {t('Add')}
                    </button>
                    <button
                        type="button"
                        onClick={() => {
                            update('direction', 'SUBTRACT');
                            const adjQty = parseFloat(row.adjusted_quantity) || 0;
                            update('new_quantity', row.current_quantity - adjQty);
                        }}
                        className={`flex-1 px-2 py-1.5 text-xs font-medium flex items-center justify-center gap-1 ${
                            row.direction === 'SUBTRACT'
                                ? 'bg-red-500 text-white'
                                : 'bg-white dark:bg-slate-800 text-slate-500 hover:bg-slate-50 dark:hover:bg-slate-700'
                        }`}
                    >
                        <ArrowDownCircle className="w-3.5 h-3.5" /> {t('Sub')}
                    </button>
                </div>
            ),
        },
        {
            key: 'adjusted_quantity',
            label: t('Adj Qty'),
            className: 'text-right',
            width: '6rem',
            render: (row, update) => (
                <input
                    type="number"
                    step="1"
                    min="0"
                    value={row.adjusted_quantity}
                    onKeyDown={blockNonIntegerKeys}
                    onChange={(e) => { const val = sanitizeInteger(e.target.value); update('adjusted_quantity', val); const adjQty = parseInt(val) || 0; update('new_quantity', row.direction === 'ADD' ? row.current_quantity + adjQty : row.current_quantity - adjQty); }}
                    placeholder="0"
                    className={inputCls + ' text-right'}
                />
            ),
        },
        {
            key: 'new_quantity',
            label: t('New Qty'),
            className: 'text-right',
            width: '5rem',
            render: (row) => (
                <span className={`font-medium whitespace-nowrap ${row.new_quantity < 0 ? 'text-red-500' : 'text-slate-700 dark:text-slate-300'}`}>
                    {row.new_quantity}
                </span>
            ),
        },
        {
            key: 'line_value',
            label: t('Adj Value'),
            className: 'text-right',
            width: '7rem',
            render: (row) => (
                <span className="text-slate-600 dark:text-slate-300 font-medium whitespace-nowrap">
                    {formatAmount(rowLineValue(row))}
                </span>
            ),
        },
        {
            key: 'reason',
            label: t('Reason'),
            className: 'text-left',
            width: '12rem',
            render: (row, update) => (
                <select
                    value={row.reason}
                    onChange={(e) => update('reason', e.target.value)}
                    className={inputCls}
                >
                    {REASON_OPTIONS.map((opt) => (
                        <option key={opt.value} value={opt.value}>{t(opt.label)}</option>
                    ))}
                </select>
            ),
        },
        {
            key: 'notes',
            label: t('Notes'),
            render: (row, update) => (
                <input
                    value={row.notes}
                    onChange={(e) => update('notes', e.target.value)}
                    placeholder={t('Line notes...')}
                    className={inputCls}
                />
            ),
        },
    ], [rowLineValue, formatAmount]);

    const validate = () => {
        if (!adjustmentDate) {
            toast.error(t('Adjustment date is required'));
            return false;
        }
        if (rows.length === 0) {
            toast.error(t('Please add at least one item'));
            return false;
        }
        for (let i = 0; i < rows.length; i++) {
            const r = rows[i];
            if (!r.product_id) {
                toast.error(t('Row {n}: Missing product', { n: i + 1 }));
                return false;
            }
            if (!r.adjusted_quantity || parseFloat(r.adjusted_quantity) <= 0) {
                toast.error(t('Row {n}: Adjustment quantity must be greater than 0', { n: i + 1 }));
                return false;
            }
            if (r.direction === 'SUBTRACT' && r.current_quantity - parseFloat(r.adjusted_quantity) < 0) {
                toast.error(t('Row {n}: Cannot subtract more than current stock ({qty})', { n: i + 1, qty: r.current_quantity }));
                return false;
            }
        }
        return true;
    };

    const buildPayload = (status) => ({
        client_request_id: requestId(),
        branch_id: branchId ? parseInt(branchId) : null,
        adjustment_date: adjustmentDate,
        notes: notes || null,
        status,
        items: rows.filter((r) => r.product_id).map((r) => ({
            product_id: r.product_id,
            batch_id: r.batch_id || null,
            direction: r.direction,
            adjusted_quantity: parseFloat(r.adjusted_quantity) || 0,
            reason: r.reason,
            notes: r.notes || null,
        })),
    });

    const handleSave = (status) => guard(async () => {
        if (!validate()) return;
        setSaving(true);
        try {
            const payload = buildPayload(status);
            let res;
            if (editingHeaderId) {
                res = await axios.put(`api/stock-adjustments/${editingHeaderId}`, payload);
            } else {
                res = await axios.post('api/stock-adjustments', payload);
            }
            toast.success(status === 'posted'
                ? t('Stock adjustment posted successfully')
                : t('Stock adjustment saved as draft'));
            rotateRequestId();
            if (status === 'posted') {
                setRows([]);
                setNotes('');
                setEditingHeaderId(null);
                if (onBack) {
                    onBack();
                    return;
                }
                await fetchInitialData();
            } else {
                setEditingHeaderId(res.data.data.id);
            }
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save stock adjustment'));
        } finally {
            setSaving(false);
        }
    });

    if (loading) {
        return (
            <div className="flex items-center justify-center py-20">
                <div className="text-slate-400 text-sm">{t('Loading stock adjustment...')}</div>
            </div>
        );
    }

    return (
        <FormContainer
            title={t('Stock Adjustment Entry')}
            description={t('Record inventory quantity corrections and physical stock reconciliations')}
            onBack={onBack}
            backLabel={t('Back to Adjustments')}
        >
            {/* Header Meta */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5 mb-6">
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                            <Hash className="w-3 h-3" /> {t('Reference #')}
                        </label>
                        <input
                            value={referenceNo}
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
                            <Calendar className="w-3 h-3" /> {t('Adjustment Date')}
                        </label>
                        <DateChooser
                            value={adjustmentDate}
                            onChange={(val) => setAdjustmentDate(val)}
                            name="adjustment_date"
                            placeholder={t('Select date')}
                            buttonClassName={inputCls + ' mt-1.5'}
                        />
                    </div>
                </div>
                {existingHeaders.length > 0 && (
                    <div className="mt-3 flex items-center gap-2 flex-wrap">
                        <span className="text-xs text-slate-400">{t('Draft entries:')}</span>
                        {existingHeaders.map((h) => (
                            <span
                                key={h.id}
                                className="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400"
                            >
                                {h.reference_no}
                            </span>
                        ))}
                    </div>
                )}
            </div>

            {/* Adjustment Cart Table */}
            <div className="mb-6">
                <CartTable
                    title={t('Adjustment Items')}
                    titleIcon={Package}
                    columns={cartColumns}
                    rows={rows}
                    onRowsChange={setRows}
                    onProductSelect={handleProductSelect}
                    emptyRow={emptyRow}
                    addRowLabel={t('Add Blank Row')}
                    searchPlaceholder={t('Search product by name, SKU, or barcode to add to adjustment...')}
                    resultLabel={(p) => p.name}
                    resultSublabel={(p) => p.sku}
                    minRows={0}
                    mergeDuplicates={false}
                />
            </div>

            {/* Summary Footer */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mt-6">
                <FormSection title={t('Audit Notes')}>
                    <textarea
                        value={notes}
                        onChange={(e) => setNotes(e.target.value)}
                        rows={4}
                        placeholder={t('Routine monthly shelf audit count. Broken bottle discarded on aisle 3...')}
                        className={inputCls + ' mt-2 resize-none'}
                    />
                </FormSection>

                <FormSection title={t('Summary')}>
                    <div className="space-y-3 mt-2">
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Line Items')}</span>
                            <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{totals.lineCount}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Stock Increase')}</span>
                            <span className="text-sm font-medium text-green-600 dark:text-green-400">+{formatAmount(totals.totalIncrease)} {t('units')}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Total Stock Decrease')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatAmount(totals.totalDecrease)} {t('units')}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Net Stock Adjustment')}</span>
                            <span className={`text-sm font-medium ${totals.net >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                                {totals.net >= 0 ? '+' : ''}{formatAmount(totals.net)} {t('units')}
                            </span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Value Added')}</span>
                            <span className="text-sm font-medium text-green-600 dark:text-green-400">+{formatAmount(totals.valueIncrease)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2 border-b border-slate-100 dark:border-slate-800">
                            <span className="text-sm text-slate-500 dark:text-slate-400">{t('Value Written Off')}</span>
                            <span className="text-sm font-medium text-red-600 dark:text-red-400">-{formatAmount(totals.valueDecrease)}</span>
                        </div>
                        <div className="flex items-center justify-between py-2">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Net Adjustment Value')}</span>
                            <span className={`text-lg font-bold ${totals.netValue >= 0 ? 'text-green-600 dark:text-green-400' : 'text-red-600 dark:text-red-400'}`}>
                                {totals.netValue >= 0 ? '+' : ''}{formatAmount(totals.netValue)}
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
                    onClick={onBack}
                    disabled={saving}
                >
                    {t('Cancel')}
                </Button>
                <Button
                    onClick={() => handleSave('draft')}
                    variant="secondary"
                    disabled={saving}
                >
                    <Save className="w-4 h-4 mr-1" />
                    {editingHeaderId ? t('Update Draft Stock Adjustment') : t('Create Draft Stock Adjustment')}
                </Button>
                <Button
                    onClick={() => handleSave('posted')}
                    variant="primary"
                    disabled={saving}
                >
                    <Rocket className="w-4 h-4 mr-1" />
                    {editingHeaderId ? t('Update Stock Adjustment') : t('Create Stock Adjustment')}
                </Button>
            </div>
        </FormContainer>
    );
}
