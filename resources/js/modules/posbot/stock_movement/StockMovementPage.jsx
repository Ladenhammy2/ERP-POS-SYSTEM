import React, { useEffect, useState, useCallback, useMemo } from 'react';
import axios from 'axios';
import {
    useToast, DataTable, useCurrencyFormatter, useCompanySettings, useT,
    useDateFormatter, DateRangePicker, FormSection, AsyncSelect, useServerTable,
} from '../../../components/shared';
import {
    ArrowDownToLine, ArrowUpFromLine, Scale, Boxes,
    Eye, X, Package,
} from 'lucide-react';

const MOVEMENT_TYPE_META = {
    OPENING_STOCK: { label: t('Opening Stock'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400', inflow: true },
    PURCHASE_RECEIPT: { label: t('Purchase Receipt'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400', inflow: true },
    POS_SALE: { label: t('POS Sale'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400', inflow: false },
    CUSTOMER_RETURN: { label: t('Customer Return'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400', inflow: true },
    SUPPLIER_RETURN: { label: t('Supplier Return'), cls: 'bg-orange-100 text-orange-700 dark:bg-orange-900/30 dark:text-orange-400', inflow: false },
    ADJUSTMENT_ADD: { label: t('Adjustment (+)'), cls: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/30 dark:text-emerald-400', inflow: true },
    ADJUSTMENT_SUBTRACT: { label: t('Adjustment (-)'), cls: 'bg-rose-100 text-rose-700 dark:bg-rose-900/30 dark:text-rose-400', inflow: false },
    TRANSFER_IN: { label: t('Transfer In'), cls: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-400', inflow: true },
    TRANSFER_OUT: { label: t('Transfer Out'), cls: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400', inflow: false },
};

const MOVEMENT_TYPE_OPTIONS = Object.entries(MOVEMENT_TYPE_META).map(([value, meta]) => ({
    value,
    label: meta.label,
}));

function SummaryCard({ icon: Icon, label, value, colorCls }) {
    const t = useT();
    return (
        <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4 flex items-center gap-3">
            <div className={`w-10 h-10 rounded-lg flex items-center justify-center ${colorCls}`}>
                <Icon className="w-5 h-5" />
            </div>
            <div>
                <div className="text-xs text-slate-400">{t(label)}</div>
                <div className="text-lg font-bold text-slate-800 dark:text-white">{value}</div>
            </div>
        </div>
    );
}

export default function StockMovementPage({ productId: propProductId, onCancel }) {
    const [summary, setSummary] = useState({ total_inflow: 0, total_outflow: 0, net_change: 0, current_balance: 0, transaction_count: 0 });
    const [selectedMovement, setSelectedMovement] = useState(null);
    const [showDetail, setShowDetail] = useState(false);
    const [productInfo, setProductInfo] = useState(null);
    const [selectedLocationId, setSelectedLocationId] = useState('');

    const [dateRange, setDateRange] = useState({ start: '', end: '' });

    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings } = useCompanySettings();
    const { formatDateTime } = useDateFormatter();
    const currencyCode = settings?.default_currency_code || '';

    const movementsTable = useServerTable('api/stock-movements', {
        baseParams: {
            ...(propProductId ? { product_id: propProductId } : {}),
            ...(dateRange.start ? { date_from: dateRange.start } : {}),
            ...(dateRange.end ? { date_to: dateRange.end } : {}),
            ...(selectedLocationId !== '' ? { branch_id: selectedLocationId } : {}),
        },
        defaultSort: 'created_at',
    });
    const loading = movementsTable.loading;
    const filterValues = movementsTable.filterValues;
    const setFilterValues = movementsTable.onFilterChange;

    useEffect(() => {
        axios.get('api/stock-movements/summary', { params: movementsTable.queryParams })
            .then((res) => setSummary(res.data.data || { total_inflow: 0, total_outflow: 0, net_change: 0, current_balance: 0, transaction_count: 0 }))
            .catch(() => setSummary({ total_inflow: 0, total_outflow: 0, net_change: 0, current_balance: 0, transaction_count: 0 }));
    }, [movementsTable.queryKey]);

    useEffect(() => {
        if (propProductId) {
            axios.get(`api/products/${propProductId}`)
                .then((res) => setProductInfo(res.data.data))
                .catch(() => setProductInfo(null));
        } else {
            setProductInfo(null);
        }
    }, [propProductId]);

    const handleViewDetail = async (movement) => {
        try {
            const res = await axios.get(`api/stock-movements/${movement.id}`);
            setSelectedMovement(res.data.data);
            setShowDetail(true);
        } catch {
            toast.error(t('Failed to load movement details'));
        }
    };

    const columns = useMemo(() => {
        const cols = [
        {
            key: 'created_at',
            label: t('Date & Time'),
            sortable: true,
            className: 'whitespace-nowrap',
            render: (row) => (
                <span className="text-xs text-slate-600 dark:text-slate-400">
                    {formatDateTime(row.created_at) || '—'}
                </span>
            ),
            exportValue: (row) => formatDateTime(row.created_at) || '',
        },
        ];

        if (!propProductId) {
            cols.push({
                key: 'product',
                label: t('Product'),
                sortable: true,
                render: (row) => (
                    <div className="flex flex-col">
                        <span className="font-medium text-slate-700 dark:text-slate-200">{row.product?.name || '—'}</span>
                        <span className="text-xs text-slate-400">{row.product?.sku}</span>
                    </div>
                ),
                exportValue: (row) => `${row.product?.name || ''} (${row.product?.sku || ''})`,
            });
        }

        cols.push(
        {
            key: 'branch_id',
            label: t('Location'),
            sortable: true,
            render: (row) => {
                if (row.branch_id === null || row.branch_id === undefined) {
                    return <span className="text-xs font-medium text-indigo-600 dark:text-indigo-400">{t('Head Office')}</span>;
                }
                return <span className="text-xs text-slate-600 dark:text-slate-400">{row.branch_name || t('Branch #{id}', { id: row.branch_id })}</span>;
            },
            exportValue: (row) => row.branch_id === null || row.branch_id === undefined ? t('Head Office') : (row.branch_name || t('Branch #{id}', { id: row.branch_id })),
        },
        {
            key: 'movement_type',
            label: t('Type'),
            sortable: true,
            render: (row) => {
                const meta = MOVEMENT_TYPE_META[row.movement_type] || { label: row.movement_type, cls: 'bg-slate-100 text-slate-600' };
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
            exportValue: (row) => t(MOVEMENT_TYPE_META[row.movement_type]?.label || row.movement_type),
        },
        {
            key: 'reference_no',
            label: t('Reference #'),
            sortable: true,
            render: (row) => (
                <div className="flex flex-col">
                    <span className="text-sm font-medium text-indigo-600 dark:text-indigo-400">{row.reference_no}</span>
                    {row.related_no && (
                        <span className="text-[11px] text-slate-400" title={t('The business document behind this movement')}>
                            {row.related_no}
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'party_name',
            label: t('Party'),
            sortable: true,
            render: (row) => row.party_name || <span className="text-slate-400">{t('N/A')}</span>,
            exportValue: (row) => row.party_name || t('N/A'),
        },
        {
            key: 'batch',
            label: t('Batch / Lot'),
            sortable: false,
            render: (row) => row.batch?.batch_number ? (
                <span className="text-xs text-slate-600 dark:text-slate-400">{row.batch.batch_number}</span>
            ) : <span className="text-slate-400">—</span>,
            exportValue: (row) => row.batch?.batch_number || '',
        },
        {
            key: 'original_qty',
            label: t('Old Qty'),
            sortable: true,
            className: 'text-right',
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-400">{formatAmount(row.original_qty)}</span>,
            exportValue: (row) => row.original_qty,
        },
        {
            key: 'quantity_delta',
            label: t('Change'),
            sortable: true,
            className: 'text-right',
            render: (row) => {
                const delta = Number(row.quantity_delta);
                const isPositive = delta > 0;
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-bold ${
                        isPositive
                            ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                            : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400'
                    }`}>
                        {isPositive ? '+' : ''}{formatAmount(delta)}
                    </span>
                );
            },
            exportValue: (row) => row.quantity_delta,
        },
        {
            key: 'new_qty',
            label: t('New Qty'),
            sortable: true,
            className: 'text-right',
            render: (row) => <span className="text-sm font-medium text-slate-700 dark:text-slate-300">{formatAmount(row.new_qty)}</span>,
            exportValue: (row) => row.new_qty,
        },
        {
            key: 'unit_cost',
            label: t('Unit Cost'),
            sortable: true,
            className: 'text-right',
            render: (row) => row.unit_cost ? (
                <span className="text-xs text-slate-600 dark:text-slate-400">{formatCurrency(row.unit_cost, currencyCode)}</span>
            ) : <span className="text-slate-400">—</span>,
            exportValue: (row) => row.unit_cost ? formatCurrency(row.unit_cost, currencyCode) : '',
        },
        {
            key: 'user_name',
            label: t('User'),
            sortable: true,
            render: (row) => <span className="text-xs text-slate-600 dark:text-slate-400">{row.user_name || '—'}</span>,
            exportValue: (row) => row.user_name || '',
        },
        );
        return cols;
    }, [formatCurrency, formatAmount, currencyCode, propProductId, t]);

    const tableFilters = useMemo(() => [
        {
            key: 'movement_type',
            label: t('Movement Type'),
            options: MOVEMENT_TYPE_OPTIONS,
            accessor: (row) => row.movement_type,
        },
    ], []);

    const rowActions = useMemo(() => [
        { icon: Eye, label: t('View Details'), onClick: (row) => handleViewDetail(row) },
    ], []);

    const dataTableActions = useMemo(() => (
        <div className="flex items-center gap-3 flex-wrap">
            <AsyncSelect
                endpoint="api/branches/search"
                resolveEndpoint={(id) => `api/branches/${id}`}
                valueKey="id"
                itemLabel={(b) => b.name || `#${b.id}`}
                itemSublabel={(b) => b.code || null}
                placeholder={t('All Locations')}
                value={selectedLocationId}
                onChange={(val) => setSelectedLocationId(val || '')}
                className="min-w-[180px]"
            />
            <DateRangePicker
                startDate={dateRange.start}
                endDate={dateRange.end}
                onChange={(start, end) => setDateRange({ start, end })}
            />
        </div>
    ), [dateRange, selectedLocationId]);

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">
                        {productInfo ? t('Stock Card — {name}', { name: productInfo.name }) : t('Stock Movement & Audit Log')}
                    </h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">
                        {productInfo
                            ? t('Complete movement history for {sku}', { sku: productInfo.sku || t('this product') })
                            : t('Track line-by-line historical inventory changes across all channels')}
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    {onCancel && (
                        <button
                            onClick={onCancel}
                            className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-slate-600 dark:text-slate-300 bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-700"
                        >
                            <X className="w-4 h-4" />
                            {t('Back')}
                        </button>
                    )}
                </div>
            </div>

            {/* Product Info Banner */}
            {productInfo && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-4">
                    <div className="flex items-center gap-4">
                        <div className="w-12 h-12 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                            <Package className="w-6 h-6 text-slate-500 dark:text-slate-400" />
                        </div>
                        <div className="flex-1 grid grid-cols-2 md:grid-cols-4 gap-4">
                            <div>
                                <div className="text-xs text-slate-400">{t('Product Name')}</div>
                                <div className="text-sm font-medium text-slate-700 dark:text-slate-200">{productInfo.name}</div>
                            </div>
                            <div>
                                <div className="text-xs text-slate-400">{t('SKU')}</div>
                                <div className="text-sm text-slate-700 dark:text-slate-200">{productInfo.sku || '—'}</div>
                            </div>
                            <div>
                                <div className="text-xs text-slate-400">{t('Current Stock')}</div>
                                <div className="text-sm font-bold text-indigo-600 dark:text-indigo-400">
                                    {t('{n} units', { n: productInfo.master_product_stock ? formatAmount(productInfo.master_product_stock.quantity) : '0' })}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-slate-400">{t('Track Stock')}</div>
                                <div className="text-sm text-slate-700 dark:text-slate-200">{productInfo.track_stock ? t('Yes') : t('No')}</div>
                            </div>
                        </div>
                    </div>
                </div>
            )}

            {/* Summary Cards */}
            <FormSection title={t('Summary')} icon={Boxes}>
                <div className="grid grid-cols-1 md:grid-cols-4 gap-4">
                    <SummaryCard
                        icon={ArrowDownToLine}
                        label="Total Inflow (+)"
                        value={`+${formatAmount(summary.total_inflow)} ${t('units')}`}
                        colorCls="bg-green-100 text-green-600 dark:bg-green-900/30 dark:text-green-400"
                    />
                    <SummaryCard
                        icon={ArrowUpFromLine}
                        label="Total Outflow (-)"
                        value={`-${formatAmount(summary.total_outflow)} ${t('units')}`}
                        colorCls="bg-red-100 text-red-600 dark:bg-red-900/30 dark:text-red-400"
                    />
                    <SummaryCard
                        icon={Scale}
                        label="Net Quantity Change"
                        value={`${summary.net_change >= 0 ? '+' : ''}${formatAmount(summary.net_change)} ${t('units')}`}
                        colorCls="bg-indigo-100 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400"
                    />
                    <SummaryCard
                        icon={Boxes}
                        label="Current Live Balance"
                        value={`${formatAmount(summary.current_balance)} ${t('units')}`}
                        colorCls="bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400"
                    />
                </div>
            </FormSection>

            {/* Movements Table */}
            <DataTable
                title={t('Movement History')}
                mobileView="table"
                columns={columns}
                {...movementsTable.tableProps}
                searchable
                searchPlaceholder={propProductId ? 'Search reference #...' : 'Search by product, reference, party...'}
                exportable
                exportFilename="stock-movements"
                filters={tableFilters}
                rowActions={rowActions}
                actions={dataTableActions}
                showAddedOn={false}
                emptyMessage={t('No stock movements found for the selected filters.')}
            />

            {/* Detail Drawer */}
            {showDetail && selectedMovement && (
                <div className="fixed inset-0 z-50 flex justify-end">
                    <div
                        className="absolute inset-0 bg-black/40"
                        onClick={() => setShowDetail(false)}
                    />
                    <div className="relative w-full max-w-md bg-white dark:bg-slate-900 shadow-xl overflow-y-auto">
                        <div className="sticky top-0 bg-white dark:bg-slate-900 border-b border-slate-200 dark:border-slate-800 px-5 py-4 flex items-center justify-between">
                            <h3 className="font-bold text-slate-800 dark:text-white flex items-center gap-2">
                                <Package className="w-5 h-5 text-indigo-500" />
                                {t('Movement Details')}
                            </h3>
                            <button
                                onClick={() => setShowDetail(false)}
                                className="text-slate-400 hover:text-slate-600"
                            >
                                <X className="w-5 h-5" />
                            </button>
                        </div>
                        <div className="p-5 space-y-4">
                            <div className="grid grid-cols-2 gap-3">
                                <div>
                                    <div className="text-xs text-slate-400">{t('Date & Time')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200">{formatDateTime(selectedMovement.created_at) || '—'}</div>
                                </div>
                                <div>
                                    <div className="text-xs text-slate-400">{t('Movement Type')}</div>
                                    <div className="text-sm">
                                        {(() => {
                                            const meta = MOVEMENT_TYPE_META[selectedMovement.movement_type] || { label: selectedMovement.movement_type, cls: 'bg-slate-100 text-slate-600' };
                                            return (
                                                <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                                                    {t(meta.label)}
                                                </span>
                                            );
                                        })()}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-slate-400">{t('Reference #')}</div>
                                    <div className="text-sm font-medium text-indigo-600 dark:text-indigo-400">{selectedMovement.reference_no}</div>
                                    {selectedMovement.related_no && (
                                        <div className="text-xs text-slate-400">{selectedMovement.related_no}</div>
                                    )}
                                </div>
                                <div>
                                    <div className="text-xs text-slate-400">{t('Reference Type')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200">{selectedMovement.reference_type}</div>
                                </div>
                                <div>
                                    <div className="text-xs text-slate-400">{t('Product')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200">{selectedMovement.product?.name}</div>
                                    <div className="text-xs text-slate-400">{selectedMovement.product?.sku}</div>
                                </div>
                                <div>
                                    <div className="text-xs text-slate-400">{t('Batch / Lot')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200">{selectedMovement.batch?.batch_number || t('N/A')}</div>
                                </div>
                                <div>
                                    <div className="text-xs text-slate-400">{t('Party')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200">{selectedMovement.party_name || t('N/A')}</div>
                                </div>
                                <div>
                                    <div className="text-xs text-slate-400">{t('Location')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200">
                                        {selectedMovement.branch_id === null || selectedMovement.branch_id === undefined
                                            ? t('Head Office')
                                            : (selectedMovement.branch?.name || t('Branch #{id}', { id: selectedMovement.branch_id }))}
                                    </div>
                                </div>
                                <div>
                                    <div className="text-xs text-slate-400">{t('User')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200">{selectedMovement.user_name || '—'}</div>
                                </div>
                            </div>

                            <div className="grid grid-cols-3 gap-3 pt-3 border-t border-slate-100 dark:border-slate-800">
                                <div className="text-center">
                                    <div className="text-xs text-slate-400">{t('Original Qty')}</div>
                                    <div className="text-lg font-bold text-slate-700 dark:text-slate-300">{formatAmount(selectedMovement.original_qty)}</div>
                                </div>
                                <div className="text-center">
                                    <div className="text-xs text-slate-400">{t('Change')}</div>
                                    <div className={`text-lg font-bold ${Number(selectedMovement.quantity_delta) > 0 ? 'text-green-600' : 'text-red-600'}`}>
                                        {Number(selectedMovement.quantity_delta) > 0 ? '+' : ''}{formatAmount(selectedMovement.quantity_delta)}
                                    </div>
                                </div>
                                <div className="text-center">
                                    <div className="text-xs text-slate-400">{t('New Qty')}</div>
                                    <div className="text-lg font-bold text-slate-700 dark:text-slate-300">{formatAmount(selectedMovement.new_qty)}</div>
                                </div>
                            </div>

                            {selectedMovement.unit_cost && (
                                <div>
                                    <div className="text-xs text-slate-400">{t('Unit Cost')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200">{formatCurrency(selectedMovement.unit_cost, currencyCode)}</div>
                                </div>
                            )}

                            {selectedMovement.notes && (
                                <div>
                                    <div className="text-xs text-slate-400">{t('Notes')}</div>
                                    <div className="text-sm text-slate-700 dark:text-slate-200 bg-slate-50 dark:bg-slate-800 rounded-lg p-3">{selectedMovement.notes}</div>
                                </div>
                            )}
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
