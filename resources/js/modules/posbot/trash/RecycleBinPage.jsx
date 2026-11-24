import React, { useEffect, useState, useCallback, useMemo } from 'react';
import axios from 'axios';
import {
    useToast, DataTable, useCurrencyFormatter, useDateFormatter, useT,
    Modal, KpiCard, useServerTable,
} from '../../../components/shared';
import {
    Trash2, RotateCcw, ShoppingCart, Package, Users, Truck, FileText,
    FileClock, CreditCard, Wallet, Undo2, ArrowLeftRight, SlidersHorizontal,
    PackageOpen, PackagePlus, Search, AlertTriangle,
} from 'lucide-react';

const TYPE_TABS = [
    { key: 'sales',              label: t('Sales'),              icon: ShoppingCart,      numberCol: 'invoice_no',     dateCol: 'sale_date',        nameCol: null },
    { key: 'products',           label: t('Products'),           icon: Package,           numberCol: 'sku',            dateCol: null,               nameCol: 'name' },
    { key: 'customers',          label: t('Customers'),          icon: Users,             numberCol: 'code',           dateCol: null,               nameCol: 'name' },
    { key: 'suppliers',          label: t('Suppliers'),          icon: Truck,             numberCol: 'code',           dateCol: null,               nameCol: 'name' },
    { key: 'quotations',         label: t('Quotations'),         icon: FileText,          numberCol: 'quote_number',    dateCol: 'quote_date',       nameCol: null },
    { key: 'proformas',          label: t('Proformas'),          icon: FileClock,         numberCol: 'proforma_number', dateCol: 'proforma_date',    nameCol: null },
    { key: 'purchases',          label: t('Purchases'),          icon: CreditCard,        numberCol: 'po_number',       dateCol: 'order_date',       nameCol: null },
    { key: 'expenses',           label: t('Expenses'),           icon: Wallet,            numberCol: 'expense_number',  dateCol: 'expense_date',     nameCol: null },
    { key: 'sales_returns',      label: t('Sales Returns'),      icon: Undo2,             numberCol: 'return_number',   dateCol: 'return_date',      nameCol: null },
    { key: 'stock_transfers',    label: t('Stock Transfers'),   icon: ArrowLeftRight,    numberCol: 'transfer_number', dateCol: 'dispatch_date',    nameCol: null },
    { key: 'stock_adjustments',  label: t('Stock Adjustments'),  icon: SlidersHorizontal, numberCol: 'reference_no',    dateCol: 'adjustment_date',  nameCol: null },
    { key: 'grns',               label: t('GRNs'),              icon: PackageOpen,       numberCol: 'grn_number',      dateCol: 'received_date',    nameCol: null },
    { key: 'opening_stock',      label: t('Opening Stock'),     icon: PackagePlus,       numberCol: 'reference_no',    dateCol: 'entry_date',       nameCol: null },
];

const TYPE_SINGULAR = {
    sales: 'Sale', products: 'Product', customers: 'Customer', suppliers: 'Supplier',
    quotations: 'Quotation', proformas: 'Proforma', purchases: 'Purchase', expenses: 'Expense',
    sales_returns: 'Sales Return', stock_transfers: 'Stock Transfer', stock_adjustments: 'Stock Adjustment',
    grns: 'GRN', opening_stock: 'Opening Stock',
};

export default function RecycleBinPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate, formatDateTime } = useDateFormatter();

    const canRestore = permissions.includes('recycle_bin.restore');
    const canForceDelete = permissions.includes('recycle_bin.delete');

    const [activeType, setActiveType] = useState('sales');
    const [counts, setCounts] = useState({});

    const [restoreItem, setRestoreItem] = useState(null);
    const [restoring, setRestoring] = useState(false);
    const [deleteItem, setDeleteItem] = useState(null);
    const [deleting, setDeleting] = useState(false);

    const baseParams = useMemo(() => ({ type: activeType }), [activeType]);
    const table = useServerTable('api/trash', {
        baseParams,
        defaultSort: 'deleted_at',
        defaultDir: 'desc',
        defaultPageSize: 15,
    });

    const fetchCounts = useCallback(async () => {
        try {
            const res = await axios.get('api/trash/counts');
            setCounts(res.data.data || {});
        } catch {
            // silent
        }
    }, []);

    useEffect(() => {
        fetchCounts();
    }, [fetchCounts]);

    useEffect(() => {
        table.setPage(1);
    }, [activeType, table.setPage]);

    const totalTrashed = useMemo(() =>
        Object.values(counts).reduce((sum, c) => sum + c, 0), [counts]);

    const handleRestore = async () => {
        if (!restoreItem) return;
        setRestoring(true);
        try {
            await axios.post(`api/trash/${activeType}/${restoreItem.id}/restore`);
            toast.success(t('Record restored successfully'));
            setRestoreItem(null);
            table.refresh();
            fetchCounts();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to restore record'));
        } finally {
            setRestoring(false);
        }
    };

    const handleForceDelete = async () => {
        if (!deleteItem) return;
        setDeleting(true);
        try {
            await axios.delete(`api/trash/${activeType}/${deleteItem.id}`);
            toast.success(t('Record permanently deleted'));
            setDeleteItem(null);
            table.refresh();
            fetchCounts();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete record'));
        } finally {
            setDeleting(false);
        }
    };

    const currentTab = TYPE_TABS.find((t) => t.key === activeType) || TYPE_TABS[0];

    const columns = useMemo(() => {
        const cols = [];

        // Number column
        cols.push({
            key: currentTab.numberCol,
            label: t(TYPE_SINGULAR[activeType] || currentTab.label),
            render: (row) => (
                <span className="font-medium text-slate-700 dark:text-slate-200">
                    {row[currentTab.numberCol] || `#${row.id}`}
                </span>
            ),
        });

        // Name column (for products, customers, suppliers)
        if (currentTab.nameCol) {
            cols.push({
                key: currentTab.nameCol,
                label: t('Name'),
                render: (row) => (
                    <span className="text-slate-600 dark:text-slate-300">{row[currentTab.nameCol]}</span>
                ),
            });
        }

        // Date column
        if (currentTab.dateCol) {
            cols.push({
                key: currentTab.dateCol,
                label: t('Date'),
                format: 'date',
            });
        }

        // Amount column (for sales, quotations, proformas, purchases, expenses, returns)
        if (['sales', 'quotations', 'proformas', 'purchases', 'expenses', 'sales_returns'].includes(activeType)) {
            cols.push({
                key: 'grand_total',
                label: t('Amount'),
                align: 'right',
                render: (row) => (
                    <span className="font-medium text-slate-700 dark:text-slate-200">
                        {formatCurrency(row.grand_total || row.amount || 0)}
                    </span>
                ),
            });
        }

        // Status column
        if (['sales', 'quotations', 'proformas', 'purchases', 'expenses', 'sales_returns', 'stock_transfers', 'stock_adjustments', 'opening_stock'].includes(activeType)) {
            cols.push({
                key: 'status',
                label: t('Status'),
                render: (row) => (
                    <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-slate-100 text-slate-600 dark:bg-slate-700/30 dark:text-slate-400 capitalize">
                        {row.status ? t(row.status) : '—'}
                    </span>
                ),
            });
        }

        // Deleted at column
        cols.push({
            key: 'deleted_at',
            label: t('Deleted On'),
            format: 'datetime',
        });

        // Actions
        cols.push({
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            align: 'right',
            render: (row) => (
                <div className="flex items-center justify-end gap-1.5">
                    {canRestore && (
                        <button
                            onClick={() => setRestoreItem(row)}
                            className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-green-700 dark:text-green-400 bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 rounded-lg hover:bg-green-100 dark:hover:bg-green-900/30 transition"
                            title={t('Restore')}
                        >
                            <RotateCcw className="w-3.5 h-3.5" />
                            {t('Restore')}
                        </button>
                    )}
                    {canForceDelete && (
                        <button
                            onClick={() => setDeleteItem(row)}
                            className="inline-flex items-center gap-1 px-2.5 py-1.5 text-xs font-medium text-red-700 dark:text-red-400 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg hover:bg-red-100 dark:hover:bg-red-900/30 transition"
                            title={t('Delete Permanently')}
                        >
                            <Trash2 className="w-3.5 h-3.5" />
                            {t('Delete')}
                        </button>
                    )}
                </div>
            ),
        });

        return cols;
    }, [activeType, currentTab, formatCurrency, t]);

    return (
        <div className="space-y-5">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div>
                    <h1 className="text-2xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <Trash2 className="w-6 h-6 text-indigo-500" />
                        {t('Recycle Bin')}
                    </h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400 mt-1">
                        {t('Restore or permanently delete deleted records.')}
                    </p>
                </div>
            </div>

            {/* KPI Cards */}
            <div className="grid grid-cols-2 md:grid-cols-4 lg:grid-cols-6 gap-3">
                <KpiCard
                    title={t('Total Deleted')}
                    value={totalTrashed}
                    icon={Trash2}
                    color="text-slate-600 dark:text-slate-300"
                    bg="bg-slate-100 dark:bg-slate-800"
                />
                {TYPE_TABS.slice(0, 5).map((tab) => {
                    const Icon = tab.icon;
                    const count = counts[tab.key] || 0;
                    return (
                        <KpiCard
                            key={tab.key}
                            title={t(tab.label)}
                            value={count}
                            icon={Icon}
                            color="text-indigo-500"
                            bg="bg-indigo-50 dark:bg-indigo-900/20"
                        />
                    );
                })}
            </div>

            {/* Type Tabs */}
            <div className="flex flex-wrap gap-2">
                {TYPE_TABS.map((tab) => {
                    const Icon = tab.icon;
                    const isActive = activeType === tab.key;
                    const count = counts[tab.key] || 0;
                    return (
                        <button
                            key={tab.key}
                            onClick={() => setActiveType(tab.key)}
                            className={`inline-flex items-center gap-2 px-3 py-2 text-sm font-medium rounded-lg border transition ${
                                isActive
                                    ? 'bg-indigo-600 text-white border-indigo-600'
                                    : 'bg-white dark:bg-slate-900 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-700 hover:bg-slate-50 dark:hover:bg-slate-800'
                            }`}
                        >
                            <Icon className="w-4 h-4" />
                            {t(tab.label)}
                            {count > 0 && (
                                <span className={`inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 text-xs font-bold rounded-full ${
                                    isActive
                                        ? 'bg-white/20 text-white'
                                        : 'bg-slate-100 dark:bg-slate-800 text-slate-600 dark:text-slate-400'
                                }`}>
                                    {count}
                                </span>
                            )}
                        </button>
                    );
                })}
            </div>

            {/* Data Table */}
            <DataTable
                {...table.tableProps}
                columns={columns}
                searchPlaceholder={t('Search {type}...', { type: t(currentTab.label) })}
                exportable={false}
                emptyMessage={t('No deleted {type} found.', { type: t(currentTab.label) })}
                title={t('{type} ({count})', { type: t(currentTab.label), count: table.meta.total })}
            />

            {/* Restore Confirmation Modal */}
            <Modal
                isOpen={!!restoreItem}
                onClose={() => setRestoreItem(null)}
                title={t('Restore Record')}
                size="md"
            >
                <div className="space-y-4">
                    <div className="flex items-start gap-3 p-4 bg-green-50 dark:bg-green-900/20 border border-green-200 dark:border-green-800 rounded-lg">
                        <RotateCcw className="w-5 h-5 text-green-600 dark:text-green-400 flex-shrink-0 mt-0.5" />
                        <div>
                            <p className="text-sm font-medium text-green-800 dark:text-green-300">
                                {t('Are you sure you want to restore this record?')}
                            </p>
                            <p className="text-xs text-green-700 dark:text-green-400 mt-1">
                                {t(TYPE_SINGULAR[activeType] || currentTab.label)}: {restoreItem?.[currentTab.numberCol] || `#${restoreItem?.id}`}
                                {currentTab.nameCol && restoreItem?.[currentTab.nameCol] && (
                                    <> — {restoreItem[currentTab.nameCol]}</>
                                )}
                            </p>
                            <p className="text-xs text-green-700 dark:text-green-400 mt-1">
                                {t('The record will be moved back to its original listing.')}
                            </p>
                        </div>
                    </div>
                    <div className="flex justify-end gap-2">
                        <button
                            onClick={() => setRestoreItem(null)}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            {t('Cancel')}
                        </button>
                        <button
                            onClick={handleRestore}
                            disabled={restoring}
                            className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium text-white bg-green-600 rounded-lg hover:bg-green-700 disabled:opacity-50 disabled:cursor-not-allowed transition"
                        >
                            <RotateCcw className="w-4 h-4" />
                            {restoring ? t('Restoring...') : t('Restore')}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Force Delete Confirmation Modal */}
            <Modal
                isOpen={!!deleteItem}
                onClose={() => setDeleteItem(null)}
                title={t('Delete Permanently')}
                size="md"
            >
                <div className="space-y-4">
                    <div className="flex items-start gap-3 p-4 bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800 rounded-lg">
                        <AlertTriangle className="w-5 h-5 text-red-600 dark:text-red-400 flex-shrink-0 mt-0.5" />
                        <div>
                            <p className="text-sm font-medium text-red-800 dark:text-red-300">
                                {t('Warning: This action cannot be undone!')}
                            </p>
                            <p className="text-xs text-red-700 dark:text-red-400 mt-1">
                                {t(TYPE_SINGULAR[activeType] || currentTab.label)}: {deleteItem?.[currentTab.numberCol] || `#${deleteItem?.id}`}
                                {currentTab.nameCol && deleteItem?.[currentTab.nameCol] && (
                                    <> — {deleteItem[currentTab.nameCol]}</>
                                )}
                            </p>
                            <p className="text-xs text-red-700 dark:text-red-400 mt-1">
                                {t('The record and all its related data will be permanently deleted from the system.')}
                            </p>
                        </div>
                    </div>
                    <div className="flex justify-end gap-2">
                        <button
                            onClick={() => setDeleteItem(null)}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            {t('Cancel')}
                        </button>
                        <button
                            onClick={handleForceDelete}
                            disabled={deleting}
                            className="inline-flex items-center gap-1.5 px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700 disabled:opacity-50 disabled:cursor-not-allowed transition"
                        >
                            <Trash2 className="w-4 h-4" />
                            {deleting ? t('Deleting...') : t('Delete Permanently')}
                        </button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}
