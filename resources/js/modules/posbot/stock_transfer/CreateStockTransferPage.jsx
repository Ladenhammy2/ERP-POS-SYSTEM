import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, useT, Button, FormContainer, FormSection, FormLabel, CartTable, useCurrencyFormatter, useCompanySettings, useDateFormatter, DateChooser, AsyncSelect, sanitizeInteger, blockNonIntegerKeys,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import { toastLoadError } from '../../../lib/loadError';
import {
    Save, Rocket, Hash, Calendar, Truck, FileText, Package, MapPin, GitBranch,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';
const inputClsRo = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-slate-100 dark:bg-slate-800 text-sm text-slate-500 dark:text-slate-400 cursor-not-allowed';

function emptyRow() {
    return {
        product_id: '',
        product_name: '',
        product_sku: '',
        source_batch_id: '',
        batch_label: '',
        batch_number: '',
        mfg_date: '',
        expiry_date: '',
        available_qty: 0,
        total_qty: 0,
        track_stock: false,
        lot_batch_tracking: false,
        expiry_tracking: false,
        batches: [],
        quantity: '',
        unit_cost: '',
    };
}

function calcLine(row) {
    const qty = parseFloat(row.quantity) || 0;
    const unitCost = parseFloat(row.unit_cost) || 0;
    const totalValue = qty * unitCost;
    return { totalValue };
}

export default function CreateStockTransferPage({ transferId, onCancel }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency, toFixed } = useCurrencyFormatter();
    const { settings, timezone } = useCompanySettings();
    const { formatDate, toDateInputValue } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';
    const isEditMode = !!transferId;

    const [loading, setLoading] = useState(!!transferId);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [transferNo, setTransferNo] = useState('');
    const [sourceBranchId, setSourceBranchId] = useState('');
    const [sourceBranchName, setSourceBranchName] = useState('');
    const [destinationBranchId, setDestinationBranchId] = useState('');
    const [destinationBranchName, setDestinationBranchName] = useState('');
    const [dispatchDate, setDispatchDate] = useState(() => toDateInputValue(new Date()));
    const [carrierName, setCarrierName] = useState('');
    const [referenceNo, setReferenceNo] = useState('');
    const [notes, setNotes] = useState('');
    const [rows, setRows] = useState([]);
    const [existingStatus, setExistingStatus] = useState(null);

    const todayInTimezone = useCallback(() => toDateInputValue(new Date()), [toDateInputValue]);

    // Fetch transfer number on mount
    useEffect(() => {
        const fetchInitial = async () => {
            try {
                const noRes = await axios.get('api/stock-transfers/next-transfer-no');
                if (!transferId) setTransferNo(noRes.data.data?.transfer_number || '');
            } catch (err) {
                toastLoadError(toast, err, t('Failed to load initial data'));
            }
        };
        fetchInitial();
    }, [toast, transferId]);

    // If editing, load the transfer
    useEffect(() => {
        if (!transferId) return;
        const fetchTransfer = async () => {
            setLoading(true);
            try {
                const res = await axios.get(`api/stock-transfers/${transferId}`);
                const t = res.data.data;
                setTransferNo(t.transfer_number);
                setSourceBranchId(String(t.source_branch_id));
                setDestinationBranchId(String(t.destination_branch_id));
                setDispatchDate(t.dispatch_date);
                setCarrierName(t.carrier_name || '');
                setReferenceNo(t.reference_no || '');
                setNotes(t.notes || '');
                setExistingStatus(t.status);
                const items = t.items || [];
                // Rehydrate each product's source batches + available qty
                // (the draft's frozen rows alone can't validate edits).
                const productIds = [...new Set(items.map((i) => i.product_id).filter(Boolean))];
                let productInfo = {};
                if (productIds.length > 0) {
                    try {
                        const pRes = await axios.get('api/stock-transfers/search-products', {
                            params: { source_branch_id: t.source_branch_id ?? 0, product_ids: productIds },
                        });
                        (pRes.data.data || []).forEach((p) => { productInfo[p.id] = p; });
                    } catch { /* rows stay unbatched — backend still validates */ }
                }
                setRows(items.map((item) => {
                    const info = productInfo[item.product_id] || {};
                    const batches = info.batches || [];
                    // An item with split rows was saved under Auto (FEFO) —
                    // hydrate it back to Auto rather than pinning the
                    // first lot, or a re-save would collapse the split.
                    const isAuto = (item.batch_splits || []).length > 0;
                    const picked = isAuto ? '' : (item.source_batch_id ? String(item.source_batch_id) : '');
                    const pickedBatch = batches.find((b) => String(b.id) === picked);
                    return {
                        product_id: item.product_id,
                        product_name: item.product?.name || '',
                        product_sku: item.product?.sku || '',
                        source_batch_id: picked,
                        batch_label: isAuto ? 'Auto (FEFO)' : (item.batch_number || ''),
                        batch_number: item.batch_number || '',
                        mfg_date: item.mfg_date || '',
                        expiry_date: item.expiry_date || '',
                        available_qty: isAuto ? (info.available_qty ?? 0) : (pickedBatch ? pickedBatch.current_quantity : (info.available_qty ?? 0)),
                        total_qty: info.available_qty ?? 0,
                        track_stock: !!item.product?.track_stock,
                        lot_batch_tracking: !!item.product?.lot_batch_tracking,
                        expiry_tracking: !!item.product?.expiry_tracking,
                        batches,
                        quantity: String(item.quantity_transferred),
                        unit_cost: String(item.unit_cost),
                    };
                }));
            } catch {
                toast.error(t('Failed to load transfer'));
            } finally {
                setLoading(false);
            }
        };
        fetchTransfer();
    }, [transferId, toast]);

    const handleProductSelect = useCallback((product) => {
        const isTracked = !!product.track_stock && (!!product.lot_batch_tracking || !!product.expiry_tracking);
        const hasBatches = isTracked && (product.batches?.length || 0) > 0;
        const newRow = {
            product_id: product.id,
            product_name: product.name,
            product_sku: product.sku || '',
            // Tracked products default to Auto (FEFO) — the backend splits
            // the line across lots at save; a specific lot stays pickable.
            source_batch_id: '',
            batch_label: hasBatches ? 'Auto (FEFO)' : '',
            batch_number: '',
            mfg_date: '',
            expiry_date: '',
            available_qty: product.available_qty,
            total_qty: product.available_qty,
            track_stock: !!product.track_stock,
            lot_batch_tracking: !!product.lot_batch_tracking,
            expiry_tracking: !!product.expiry_tracking,
            batches: product.batches || [],
            quantity: '1',
            unit_cost: String(product.cost_price || '0'),
        };

        return newRow;
    }, []);

    const cartColumns = useMemo(() => [
        {
            key: 'product',
            label: t('Product'),
            className: 'text-left',
            cellClassName: 'text-left',
            width: '240px',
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
            key: 'batch',
            label: t('Batch # (Exp)'),
            className: 'text-left',
            cellClassName: 'text-left',
            width: '180px',
            render: (row, updateRow) => {
                if (row.batches && row.batches.length > 0) {
                    return (
                        <select
                            value={row.source_batch_id}
                            onChange={(e) => {
                                const val = e.target.value;
                                const batch = row.batches.find((b) => String(b.id) === val);
                                updateRow('source_batch_id', val);
                                if (batch) {
                                    updateRow('batch_number', batch.batch_number);
                                    updateRow('mfg_date', batch.mfg_date || '');
                                    updateRow('expiry_date', batch.expiry_date || '');
                                    updateRow('unit_cost', String(batch.unit_cost));
                                    updateRow('available_qty', batch.current_quantity);
                                    updateRow('batch_label', `${batch.batch_number} (${batch.expiry_date || 'N/A'})`);
                                } else {
                                    updateRow('batch_number', '');
                                    updateRow('mfg_date', '');
                                    updateRow('expiry_date', '');
                                    updateRow('available_qty', row.total_qty ?? row.available_qty);
                                    updateRow('batch_label', 'Auto (FEFO)');
                                }
                            }}
                            className="w-full px-2 py-1.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-xs text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                        >
                            <option value="">{t('Auto (FEFO)')}</option>
                            {row.batches.map((b) => (
                                <option key={b.id} value={b.id}>
                                    {b.batch_number} ({b.expiry_date || t('N/A')}) — {b.current_quantity} {t('avail')}
                                </option>
                            ))}
                        </select>
                    );
                }
                return <span className="text-xs text-slate-400">{row.batch_number || 'N/A'}</span>;
            },
        },
        {
            key: 'available_qty',
            label: t('Avail'),
            className: 'text-right',
            cellClassName: 'text-right',
            width: '60px',
            render: (row) => (
                <span className="text-xs text-slate-500">{row.track_stock ? row.available_qty : 'N/A'}</span>
            ),
        },
        {
            key: 'quantity',
            label: t('Transfer Qty'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '90px',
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
            key: 'unit_cost',
            label: t('Unit Cost'),
            className: 'text-center',
            cellClassName: 'text-center',
            width: '110px',
            render: (row, updateRow, idx, inputCls) => (
                <input
                    type="number"
                    step="0.01"
                    min="0"
                    value={row.unit_cost}
                    onChange={(e) => updateRow('unit_cost', e.target.value)}
                    className={inputCls + ' text-center'}
                    placeholder="0.00"
                />
            ),
        },
        {
            key: 'total_value',
            label: t('Total Value'),
            className: 'text-right',
            cellClassName: 'text-right',
            width: '120px',
            render: (row) => {
                const { totalValue } = calcLine(row);
                return <span className="font-medium text-slate-700 dark:text-slate-200">{formatCurrency(totalValue, currencyCode)}</span>;
            },
        },
    ], [formatCurrency, currencyCode]);

    const summary = useMemo(() => {
        let totalItems = rows.filter((r) => r.product_id).length;
        let totalQuantity = 0;
        let totalValue = 0;
        rows.forEach((row) => {
            if (!row.product_id) return;
            const { totalValue: lineValue } = calcLine(row);
            totalQuantity += parseFloat(row.quantity) || 0;
            totalValue += lineValue;
        });
        return { totalItems, totalQuantity, totalValue };
    }, [rows]);

    const sourceBranch = { name: sourceBranchName };
    const destinationBranch = { name: destinationBranchName };

    const validate = () => {
        if (!sourceBranchId) {
            toast.error(t('Please select a source location'));
            return false;
        }
        if (!destinationBranchId) {
            toast.error(t('Please select a destination location'));
            return false;
        }
        if (String(sourceBranchId) === String(destinationBranchId)) {
            toast.error(t('Source and destination cannot be the same'));
            return false;
        }
        const validRows = rows.filter((r) => r.product_id);
        if (validRows.length === 0) {
            toast.error(t('Please add at least one item'));
            return false;
        }
        for (let i = 0; i < rows.length; i++) {
            const row = rows[i];
            if (!row.product_id) continue;
            const qty = parseFloat(row.quantity);
            if (!qty || qty <= 0) {
                toast.error(t('Row {n}: Enter a valid quantity', { n: i + 1 }));
                return false;
            }
            if (row.track_stock && qty > row.available_qty) {
                toast.error(t('Row {n}: Quantity exceeds available stock ({qty})', { n: i + 1, qty: row.available_qty }));
                return false;
            }
        }
        return true;
    };

    const buildPayload = (status) => ({
        client_request_id: requestId(),
        source_branch_id: parseInt(sourceBranchId),
        destination_branch_id: parseInt(destinationBranchId),
        dispatch_date: dispatchDate,
        carrier_name: carrierName,
        reference_no: referenceNo,
        notes,
        status,
        items: rows.filter((r) => r.product_id).map((row) => ({
            product_id: parseInt(row.product_id),
            source_batch_id: row.source_batch_id ? parseInt(row.source_batch_id) : null,
            quantity: parseFloat(row.quantity),
            unit_cost: parseFloat(row.unit_cost) || 0,
            batch_number: row.batch_number || null,
            mfg_date: row.mfg_date || null,
            expiry_date: row.expiry_date || null,
        })),
    });

    const handleSaveDraft = () => guard(async () => {
        if (!validate()) return;
        setSaving(true);
        try {
            const payload = buildPayload('DRAFT');
            if (transferId) {
                await axios.put(`api/stock-transfers/${transferId}`, payload);
                toast.success(t('Transfer draft updated successfully'));
            } else {
                await axios.post('api/stock-transfers', payload);
                toast.success(t('Transfer draft saved successfully'));
            }
            rotateRequestId();
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save transfer'));
        } finally {
            setSaving(false);
        }
    });

    const handleDispatch = () => guard(async () => {
        if (!validate()) return;
        setSaving(true);
        try {
            const payload = buildPayload('IN_TRANSIT');
            if (transferId) {
                await axios.put(`api/stock-transfers/${transferId}`, payload);
                toast.success(t('Transfer dispatched. Stock moved to transit.'));
            } else {
                await axios.post('api/stock-transfers', payload);
                toast.success(t('Transfer created and dispatched. Stock moved to transit.'));
            }
            rotateRequestId();
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to dispatch transfer'));
        } finally {
            setSaving(false);
        }
    });

    return (
        <FormContainer
            title={isEditMode ? t('Edit Stock Transfer — {no}', { no: transferNo }) : t('Create Inter-Branch Stock Transfer')}
            description={t('Transfer physical stock between internal company locations. Validates source balances and requires destination acceptance.')}
            onBack={onCancel}
            backLabel={t('Back to Stock Transfers')}
            loading={loading}
        >
            {/* Header Meta */}
            <div className="grid grid-cols-1 md:grid-cols-4 gap-4 mb-6">
                <div>
                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                        <Hash className="w-3 h-3" /> {t('Transfer Number')}
                    </label>
                    <input
                        value={transferNo}
                        readOnly
                        className={inputClsRo + ' mt-1.5'}
                    />
                </div>
                <div>
                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                        <Calendar className="w-3 h-3" /> {t('Transfer Date')}
                    </label>
                    <DateChooser
                        value={dispatchDate}
                        onChange={(val) => setDispatchDate(val)}
                        name="dispatch_date"
                        placeholder={t('Select date')}
                        buttonClassName={inputCls + ' mt-1.5'}
                    />
                </div>
                <div>
                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                        <MapPin className="w-3 h-3" /> {t('Source Location')}
                    </label>
                    <div className="mt-1.5">
                        <AsyncSelect
                            value={sourceBranchId}
                            onChange={(val, item) => { setSourceBranchId(val); setSourceBranchName(item?.name || ''); setRows([]); }}
                            endpoint="api/branches/search"
                            resolveEndpoint={(id) => `api/branches/${id}`}
                            valueKey="id"
                            itemLabel={(b) => b.name || `#${b.id}`}
                            itemSublabel={(b) => b.code || null}
                            icon={GitBranch}
                            placeholder={t('Select source branch...')}
                            disabled={!!transferId && existingStatus !== 'DRAFT'}
                        />
                    </div>
                </div>
                <div>
                    <label className="text-xs font-medium text-slate-500 dark:text-slate-400 flex items-center gap-1">
                        <MapPin className="w-3 h-3" /> {t('Destination Branch')}
                    </label>
                    <div className="mt-1.5">
                        <AsyncSelect
                            value={destinationBranchId}
                            onChange={(val, item) => { setDestinationBranchId(val); setDestinationBranchName(item?.name || ''); }}
                            endpoint="api/branches/search"
                            resolveEndpoint={(id) => `api/branches/${id}`}
                            valueKey="id"
                            itemLabel={(b) => b.name || `#${b.id}`}
                            itemSublabel={(b) => b.code || null}
                            icon={GitBranch}
                            placeholder={t('Select destination branch...')}
                            searchParams={sourceBranchId ? { exclude_id: sourceBranchId } : {}}
                        />
                    </div>
                </div>
            </div>

            {/* Line Items via CartTable */}
            <div className="mb-6">
                <CartTable
                    title={t('Item & Batch Selection')}
                    titleIcon={Package}
                    columns={cartColumns}
                    rows={rows}
                    onRowsChange={setRows}
                    searchEndpoint="api/stock-transfers/search-products"
                    searchParams={sourceBranchId ? { source_branch_id: sourceBranchId } : {}}
                    searchPlaceholder={sourceBranchId ? t('Search product by name, SKU, or barcode...') : t('Select a source branch first...')}
                    resultLabel={(p) => p.name}
                    resultSublabel={(p) => [
                        p.sku ? `SKU: ${p.sku}` : '',
                        t('Stock: {v}', { v: p.available_qty }),
                    ].filter(Boolean).join(' • ')}
                    onProductSelect={handleProductSelect}
                    emptyRow={emptyRow}
                    addRowLabel={t('Add Blank Row')}
                    minRows={0}
                    mergeDuplicates={false}
                />
            </div>

            {/* Dispatch Details + Notes */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                <FormSection title={t('Dispatch Details')} columns={2}>
                    <div>
                        <FormLabel>{t('Driver / Carrier Name')}</FormLabel>
                        <input
                            type="text"
                            value={carrierName}
                            onChange={(e) => setCarrierName(e.target.value)}
                            placeholder={t('e.g. John Mulei (Internal Van)')}
                            className={inputCls + ' mt-1.5'}
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Reference / Waybill No.')}</FormLabel>
                        <input
                            type="text"
                            value={referenceNo}
                            onChange={(e) => setReferenceNo(e.target.value)}
                            placeholder={t('External waybill or gate pass number')}
                            className={inputCls + ' mt-1.5'}
                        />
                    </div>
                </FormSection>

                <FormSection title={t('Notes / Reason')} columns={1}>
                    <div>
                        <textarea
                            value={notes}
                            onChange={(e) => setNotes(e.target.value)}
                            rows={3}
                            placeholder={t('e.g. Monthly stock replenishment')}
                            className={inputCls}
                        />
                    </div>
                </FormSection>
            </div>

            {/* Transfer Summary */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6 mb-6">
                <FormSection title={t('Transfer Summary')} columns={1}>
                    <div className="space-y-2.5 mt-1">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t('Total Items Selected:')}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{summary.totalItems} items</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t('Total Units Transferred:')}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{toFixed(summary.totalQuantity)} units</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t('Source Location:')}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{sourceBranch?.name || '—'}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t('Destination Branch:')}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{destinationBranch?.name || '—'}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t('Transfer Status:')}</span>
                            <span className="font-medium text-blue-600 dark:text-blue-400">{t(existingStatus || 'DRAFT')}</span>
                        </div>
                    </div>
                </FormSection>

                <FormSection title={t('Total Transfer Value')} columns={1}>
                    <div className="space-y-3 mt-1">
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t('Total Items:')}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{summary.totalItems}</span>
                        </div>
                        <div className="flex justify-between text-sm">
                            <span className="text-slate-500 dark:text-slate-400">{t('Total Quantity:')}</span>
                            <span className="font-medium text-slate-700 dark:text-slate-200">{toFixed(summary.totalQuantity)}</span>
                        </div>
                        <div className="flex justify-between py-2 border-t border-slate-100 dark:border-slate-800">
                            <span className="text-sm font-medium text-slate-600 dark:text-slate-300">{t('Total Transfer Inventory Value')}</span>
                            <span className="text-lg font-bold text-indigo-600 dark:text-indigo-400">{formatCurrency(summary.totalValue, currencyCode)}</span>
                        </div>
                    </div>
                </FormSection>
            </div>

            {/* Action Buttons */}
            <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                <Button variant="danger_outline" onClick={onCancel}>{t('Cancel')}</Button>
                <Button variant="secondary" onClick={handleSaveDraft} disabled={saving}>
                    <Save className="w-4 h-4 mr-1.5" />
                    {saving ? t('Saving...') : isEditMode ? t('Update Draft Stock Transfer') : t('Create Draft Stock Transfer')}
                </Button>
                <Button variant="primary" onClick={handleDispatch} disabled={saving}>
                    <Rocket className="w-4 h-4 mr-1.5" />
                    {saving ? t('Dispatching...') : isEditMode ? t('Update Stock Transfer') : t('Create Stock Transfer')}
                </Button>
            </div>
        </FormContainer>
    );
}
