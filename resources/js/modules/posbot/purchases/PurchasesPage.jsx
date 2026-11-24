import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, useT, DataTable, useCurrencyFormatter, useCompanySettings,
    useDateFormatter, useColumnPresets, DateRangePicker, DeleteConfirmation, PaymentViewModal,
    PaymentFormModal, ADDED_BY_FILTER, BRANCH_FILTER, PAYMENT_METHOD_FILTER, SUPPLIER_FILTER, useServerTable,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import ReceivePurchaseOrderPage from './ReceivePurchaseOrderPage';
import PurchaseOrderViewModal from './PurchaseOrderViewModal';
import CompletedPurchaseViewModal from './CompletedPurchaseViewModal';
import {
    Plus, Eye, Pencil, Trash2, Truck, PackageCheck, ClipboardList, CreditCard, Receipt,
} from 'lucide-react';



const STATUS_META = {
    PENDING: { label: t('Pending'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    ORDERED: { label: t('Ordered'), cls: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400' },
    PARTIALLY_RECEIVED: { label: t('Partially Received'), cls: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-400' },
    FULLY_RECEIVED: { label: t('Fully Received'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: t('Unpaid'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-400' },
    PARTIALLY_PAID: { label: t('Partially Paid'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: t('Paid'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const STATUS_OPTIONS = Object.entries(STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));

const TABS = [
    { key: 'orders', label: t('Purchase Orders'), icon: ClipboardList, permission: 'purchases.order.manage' },
    { key: 'receive', label: t('Receive Purchase'), icon: Truck, permission: 'purchases.receive.manage' },
    { key: 'completed', label: t('Completed Purchases'), icon: PackageCheck, permission: 'purchases.completed.manage' },
];

export default function PurchasesPage({ onAdd, onView, onViewCompleted, onEdit, initialTab = 'orders', permissions = [] }) {
    const [activeTab, setActiveTab] = useState(initialTab);


    const canCreateOrders = permissions.includes('purchases.order.create');
    const canViewOrders = permissions.includes('purchases.order.view');
    const canEditOrders = permissions.includes('purchases.order.edit');
    const canDeleteOrders = permissions.includes('purchases.order.delete');
    const canPaymentOrders = permissions.includes('purchases.order.payment');

    const canReceiveStock = permissions.includes('purchases.receive.create');


    const canViewCompleted = permissions.includes('purchases.completed.view');

    const canEditCompleted = permissions.includes('purchases.completed.edit');
    const canDeleteCompleted = permissions.includes('purchases.completed.delete');

    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || permissions.includes(tab.permission));
    }, [permissions]);
    const [dateRange, setDateRange] = useState({ start: '', end: '' });
    const [itemToDelete, setItemToDelete] = useState(null);
    const [receivingPOId, setReceivingPOId] = useState(null);
    const [paymentPO, setPaymentPO] = useState(null);
    const [paymentSummary, setPaymentSummary] = useState(null);
    const [savingPayment, setSavingPayment] = useState(false);
    const { requestId: paymentRequestId, rotateRequestId: rotatePaymentRequestId, guard: paymentGuard } = useIdempotentSubmit();
    const [viewOrderId, setViewOrderId] = useState(null);
    const [viewCompletedId, setViewCompletedId] = useState(null);
    const [viewPaymentPO, setViewPaymentPO] = useState(null);
    const [viewPaymentRecords, setViewPaymentRecords] = useState([]);
    const [viewPaymentSummary, setViewPaymentSummary] = useState(null);
    const [loadingViewPayments, setLoadingViewPayments] = useState(false);
    const toast = useToast();
    const t = useT();
    const { formatCurrency, formatAmount } = useCurrencyFormatter();
    const { settings, timezone, company } = useCompanySettings();
    const { formatDate, toDateInputValue } = useDateFormatter();
    const { grandTotalColumn, cashPaidColumn, balanceDueColumn } = useColumnPresets();
    const currencyCode = settings?.default_currency_code || '';
    const companyName = company?.name || t('Main Company');

    const todayInTimezone = useCallback(() => toDateInputValue(new Date()), [toDateInputValue]);

    // Server-side table: current page only. Orders tab preserves existing
    // behavior (all purchase orders), Completed tab narrows server-side with
    // `completed_only=1`. `with_counts` returns grouped badge totals.
    const ordersTable = useServerTable('api/purchase-orders', {
        baseParams: {
            with_counts: 1,
            ...(activeTab === 'completed' ? { completed_only: 1 } : {}),
            ...(dateRange.start ? { date_from: dateRange.start } : {}),
            ...(dateRange.end ? { date_to: dateRange.end } : {}),
        },
        defaultSort: 'created_at',
    });
    const fetchOrders = ordersTable.refresh;
    const loading = ordersTable.loading;
    const filterValues = ordersTable.filterValues;
    const setFilterValues = ordersTable.onFilterChange;
    const statusCounts = ordersTable.extra?.status_counts || {};
    const totalOrderCount = Object.values(statusCounts).reduce((sum, val) => sum + Number(val || 0), 0);
    const completedCount = ['FULLY_RECEIVED', 'PARTIALLY_RECEIVED', 'CANCELLED'].reduce((sum, key) => sum + Number(statusCounts[key] || 0), 0);

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/purchase-orders/${itemToDelete.id}`);
            toast.success(t('Purchase order deleted'));
            setItemToDelete(null);
            fetchOrders();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete purchase order'));
            setItemToDelete(null);
        }
    };

    const handleReceiveFromList = (po) => {
        setReceivingPOId(po.id);
        setActiveTab('receive');
    };

    const handleReceiveComplete = () => {
        setReceivingPOId(null);
        fetchOrders();
        setActiveTab('completed');
    };

    const handleReceiveCancel = () => {
        setReceivingPOId(null);
        setActiveTab('orders');
    };

    const orders = ordersTable.rows;

    const tableFilters = useMemo(() => [
        {
            key: 'status',
            label: t('Status'),
            options: STATUS_OPTIONS,
            accessor: (row) => row.status,
        },
        SUPPLIER_FILTER,
        PAYMENT_METHOD_FILTER,
        BRANCH_FILTER,
        ADDED_BY_FILTER,
    ], []);

    const completedFilters = useMemo(() => [
        {
            key: 'status',
            label: t('Status'),
            options: STATUS_OPTIONS.filter((o) =>
                o.value === 'FULLY_RECEIVED' ||
                o.value === 'PARTIALLY_RECEIVED' ||
                o.value === 'CANCELLED'
            ),
            accessor: (row) => row.status,
        },
        SUPPLIER_FILTER,
        PAYMENT_METHOD_FILTER,
        BRANCH_FILTER,
        ADDED_BY_FILTER,
    ], []);

    const columns = useMemo(() => [
        {
            key: 'po_number',
            label: t('PO Number'),
            sortable: true,
            isTitle: true,
            render: (row) => (
                <span className="font-medium text-indigo-600 dark:text-indigo-400">{row.po_number}</span>
            ),
            exportValue: (row) => row.po_number,
        },
        {
            key: 'supplier',
            label: t('Supplier'),
            sortable: true,
            render: (row) => (
                <div className="flex flex-col">
                    <span className="font-medium text-slate-700 dark:text-slate-200">{row.supplier?.name || '—'}</span>
                    <span className="text-xs text-slate-400">{row.supplier?.code}</span>
                </div>
            ),
            exportValue: (row) => row.supplier?.name || '',
        },
        {
            key: 'branch',
            label: t('Branch'),
            sortable: false,
            hideOnMobile: true,
            exportValue: (row) => row.branch?.name || companyName,
            render: (row) => (
                <span className="text-sm text-slate-700 dark:text-slate-200">{row.branch?.name || companyName}</span>
            ),
        },
        {
            key: 'order_date',
            label: t('Order Date'),
            sortable: true,
            render: (row) => (
                <span className="text-xs text-slate-600 dark:text-slate-400">{formatDate(row.order_date)}</span>
            ),
            exportValue: (row) => formatDate(row.order_date),
        },
        {
            key: 'expected_date',
            label: t('Expected'),
            sortable: true,
            hideOnMobile: true,
            render: (row) => (
                <span className="text-xs text-slate-600 dark:text-slate-400">{formatDate(row.expected_date) || '—'}</span>
            ),
            exportValue: (row) => formatDate(row.expected_date) || '',
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => {
                const meta = STATUS_META[row.status] || { label: row.status, cls: 'bg-slate-100 text-slate-600' };
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
            exportValue: (row) => STATUS_META[row.status]?.label || row.status,
        },
        {
            key: 'payment_methods',
            label: t('Method'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => {
                const methods = row.payment_methods || [];
                if (methods.length === 0) {
                    return <span className="text-xs text-slate-400">—</span>;
                }
                return (
                    <div className="flex flex-wrap gap-1">
                        {methods.map((m) => (
                            <span key={m} className="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-slate-100 text-slate-600 dark:bg-slate-700/40 dark:text-slate-300">
                                {m.replace('_', ' ')}
                            </span>
                        ))}
                    </div>
                );
            },
            exportValue: (row) => (row.payment_methods || []).join(', '),
        },
        {
            key: 'payment_status',
            label: t('Payment'),
            sortable: true,
            render: (row) => {
                const meta = PAYMENT_STATUS_META[row.payment_status] || { label: row.payment_status, cls: 'bg-slate-100 text-slate-600' };
                return (
                    <span className={`inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
            exportValue: (row) => PAYMENT_STATUS_META[row.payment_status]?.label || row.payment_status,
        },
        {
            key: 'items_count',
            label: t('Items'),
            sortable: false,
            className: 'text-center',
            hideOnMobile: true,
            render: (row) => <span className="text-sm text-slate-600 dark:text-slate-400">{row.items?.length || 0}</span>,
            exportValue: (row) => row.items?.length || 0,
        },
        {
            key: 'remaining_qty',
            label: t('Remaining Qty'),
            sortable: false,
            className: 'text-right',
            hideOnMobile: true,
            render: (row) => {
                const remaining = (row.items || []).reduce((sum, item) => {
                    const ordered = parseFloat(item.ordered_qty) || 0;
                    const received = parseFloat(item.received_qty) || 0;
                    return sum + Math.max(0, ordered - received);
                }, 0);
                if (remaining <= 0) {
                    return <span className="text-sm text-green-600 dark:text-green-400 font-medium">0</span>;
                }
                return <span className="text-sm font-medium text-amber-600 dark:text-amber-400">{formatAmount(remaining)}</span>;
            },
            exportValue: (row) => {
                const remaining = (row.items || []).reduce((sum, item) => {
                    const ordered = parseFloat(item.ordered_qty) || 0;
                    const received = parseFloat(item.received_qty) || 0;
                    return sum + Math.max(0, ordered - received);
                }, 0);
                return remaining;
            },
        },
        {
            key: 'grand_total',
            label: t('Grand Total'),
            sortable: true,
            className: 'text-right',
            render: (row) => {
                if (row.status === 'PARTIALLY_RECEIVED') {
                    return (
                        <div className="flex flex-col items-end">
                            <span className="text-xs text-slate-400 line-through">{formatCurrency(row.grand_total, currencyCode)}</span>
                            <span className="text-sm font-bold text-amber-600 dark:text-amber-400">{formatCurrency(row.received_grand_total, currencyCode)}</span>
                        </div>
                    );
                }
                return (
                    <span className="text-sm font-bold text-slate-700 dark:text-slate-200">
                        {formatCurrency(row.grand_total, currencyCode)}
                    </span>
                );
            },
            exportValue: (row) => row.status === 'PARTIALLY_RECEIVED'
                ? formatCurrency(row.received_grand_total, currencyCode)
                : formatCurrency(row.grand_total, currencyCode),
        },
    ], [formatCurrency, formatAmount, currencyCode, companyName, formatDate]);

    const completedColumns = useMemo(() => {
        const baseByKey = Object.fromEntries(columns.map((c) => [c.key, c]));
        return [
            {
                ...baseByKey.po_number,
                label: t('GRN / PO'),
                exportValue: (row) => {
                    const grns = (row.grns || []).map((g) => g.grn_number);
                    return grns.length > 0 ? `${grns.join(', ')} (PO ${row.po_number})` : row.po_number;
                },
                render: (row) => {
                    const grns = row.grns || [];
                    if (grns.length === 0) {
                        return <span className="font-medium text-indigo-600 dark:text-indigo-400">{row.po_number}</span>;
                    }
                    return (
                        <div className="flex flex-col">
                            {grns.map((g) => (
                                <span key={g.id} className="font-medium text-emerald-600 dark:text-emerald-400 whitespace-nowrap">
                                    {g.grn_number}
                                </span>
                            ))}
                            <span className="text-[11px] text-slate-400" title={t('Purchase Order this GRN was received against')}>
                                {row.po_number}
                            </span>
                        </div>
                    );
                },
            },
            baseByKey.supplier,
            baseByKey.branch,
            {
                key: 'grand_total',
                label: t('Grand Total'),
                sortable: true,
                className: 'text-right whitespace-nowrap',
                exportValue: (row) => row.status === 'PARTIALLY_RECEIVED'
                    ? formatCurrency(row.received_grand_total, currencyCode)
                    : formatCurrency(row.grand_total, currencyCode),
                render: (row) => {
                    if (row.status === 'PARTIALLY_RECEIVED') {
                        return (
                            <div className="flex flex-col items-end">
                                <span className="text-xs text-slate-400 line-through">{formatCurrency(row.grand_total, currencyCode)}</span>
                                <span className="text-sm font-bold text-green-600 dark:text-green-400">{formatCurrency(row.received_grand_total, currencyCode)}</span>
                            </div>
                        );
                    }
                    return (
                        <span className="text-sm font-bold text-slate-700 dark:text-slate-200">
                            {formatCurrency(row.grand_total, currencyCode)}
                        </span>
                    );
                },
            },
            cashPaidColumn({ key: 'total_paid' }),
            {
                key: 'balance_due',
                label: t('Balance Due'),
                sortable: true,
                className: 'text-right whitespace-nowrap',
                exportValue: (row) => row.status === 'PARTIALLY_RECEIVED'
                    ? formatCurrency(row.received_balance_due, currencyCode)
                    : formatCurrency(row.balance_due, currencyCode),
                render: (row) => {
                    const due = row.status === 'PARTIALLY_RECEIVED'
                        ? (parseFloat(row.received_balance_due) || 0)
                        : (parseFloat(row.balance_due) || 0);
                    return (
                        <span className={`font-medium ${due > 0 ? 'text-red-600 dark:text-red-400' : 'text-slate-400'}`}>
                            {formatCurrency(due, currencyCode)}
                        </span>
                    );
                },
            },
            baseByKey.payment_status,
            baseByKey.items_count,
            {
                key: 'created_at',
                label: t('Added On'),
                sortable: true,
                hideOnMobile: true,
                render: (row) => (
                    <span className="text-xs text-slate-600 dark:text-slate-400">{formatDate(row.created_at)}</span>
                ),
                exportValue: (row) => formatDate(row.created_at),
            },
        ];
    }, [columns, formatCurrency, currencyCode, formatDate, cashPaidColumn]);

    const activeRowActions = useMemo(() => [
        { icon: Eye, label: t('View'), onClick: (row) => onView?.(row), show: () => canViewOrders },
        ...(onEdit ? [{ icon: Pencil, label: t('Edit'), variant: 'indigo', onClick: (row) => onEdit?.(row), show: (row) => canEditOrders && (row.status === 'PENDING' || row.status === 'ORDERED') }] : []),
        { icon: Truck, label: t('Receive'), onClick: (row) => handleReceiveFromList(row), show: (row) => canReceiveStock && (row.status === 'ORDERED' || row.status === 'PARTIALLY_RECEIVED') },
        { icon: Trash2, label: t('Delete'), danger: true, onClick: (row) => setItemToDelete(row), show: () => canDeleteOrders },
    ], [onView, onEdit, canViewOrders, canEditOrders, canReceiveStock, canDeleteOrders]);

    const handleOpenPayment = useCallback(async (po) => {
        setPaymentPO(po);
        try {
            const res = await axios.get(`api/purchase-orders/${po.id}/payments`);
            setPaymentSummary(res.data.summary || null);
        } catch {
            setPaymentSummary(null);
        }
    }, []);

    const handleClosePayment = useCallback(() => {
        setPaymentPO(null);
        setPaymentSummary(null);
    }, []);

    const handleOpenViewPayment = useCallback(async (po) => {
        setViewPaymentPO(po);
        setLoadingViewPayments(true);
        setViewPaymentRecords([]);
        setViewPaymentSummary(null);
        try {
            const res = await axios.get(`api/purchase-orders/${po.id}/payments`);
            setViewPaymentRecords(res.data.data || []);
            setViewPaymentSummary(res.data.summary || null);
        } catch {
            toast.error(t('Failed to load payment records'));
        } finally {
            setLoadingViewPayments(false);
        }
    }, [toast]);

    const handleCloseViewPayment = useCallback(() => {
        setViewPaymentPO(null);
        setViewPaymentRecords([]);
        setViewPaymentSummary(null);
    }, []);

    const refreshViewPaymentData = useCallback(async (poId) => {
        try {
            const res = await axios.get(`api/purchase-orders/${poId}/payments`);
            setViewPaymentRecords(res.data.data || []);
            setViewPaymentSummary(res.data.summary || null);
        } catch {
            // silent
        }
    }, []);

    const handleEditPayment = useCallback(async (paymentId, paymentData) => {
        if (!viewPaymentPO) return;
        try {
            await axios.put(`api/purchase-orders/${viewPaymentPO.id}/payments/${paymentId}`, paymentData);
            toast.success(t('Payment updated successfully'));
            await refreshViewPaymentData(viewPaymentPO.id);
            fetchOrders();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update payment'));
            throw err;
        }
    }, [viewPaymentPO, toast, refreshViewPaymentData, fetchOrders]);

    const handleDeletePayment = useCallback(async (paymentId) => {
        if (!viewPaymentPO) return;
        try {
            await axios.delete(`api/purchase-orders/${viewPaymentPO.id}/payments/${paymentId}`);
            toast.success(t('Payment deleted successfully'));
            await refreshViewPaymentData(viewPaymentPO.id);
            fetchOrders();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete payment'));
            throw err;
        }
    }, [viewPaymentPO, toast, refreshViewPaymentData, fetchOrders]);

    const handleSavePayment = useCallback((formData) => paymentGuard(async () => {
        if (!paymentPO) return;
        const amount = parseFloat(formData.amount);
        if (!amount || amount <= 0) {
            toast.error(t('Please enter a valid payment amount'));
            return;
        }
        setSavingPayment(true);
        try {
            await axios.post(`api/purchase-orders/${paymentPO.id}/payments`, {
                ...formData,
                client_request_id: paymentRequestId(),
            });
            toast.success(t('Payment recorded successfully'));
            rotatePaymentRequestId();
            handleClosePayment();
            fetchOrders();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to record payment'));
        } finally {
            setSavingPayment(false);
        }
    }), [paymentPO, toast, handleClosePayment, fetchOrders, paymentGuard, paymentRequestId, rotatePaymentRequestId]);

    const completedRowActions = useMemo(() => [
        { icon: Eye, label: t('View'), onClick: (row) => onViewCompleted?.(row), show: () => canViewCompleted },
        ...(onEdit ? [{ icon: Pencil, label: t('Edit'), variant: 'indigo', onClick: (row) => onEdit?.(row), show: (row) => canEditCompleted && (row.status === 'PENDING' || row.status === 'ORDERED') }] : []),
        { icon: Truck, label: t('Receive More'), onClick: (row) => handleReceiveFromList(row), show: (row) => canReceiveStock && row.status === 'PARTIALLY_RECEIVED' },
        { icon: Receipt, label: t('View Payment'), onClick: (row) => handleOpenViewPayment(row), show: (row) => canPaymentOrders && parseFloat(row.total_paid) > 0 },
        {
            icon: CreditCard,
            label: t('Payment'),
            onClick: (row) => handleOpenPayment(row),
            show: (row) => canPaymentOrders && parseFloat(row.status === 'PARTIALLY_RECEIVED' ? row.received_balance_due : row.balance_due) > 0,
        },
        { icon: Trash2, label: t('Delete'), danger: true, onClick: (row) => setItemToDelete(row), show: () => canDeleteCompleted },
    ], [onViewCompleted, onEdit, canViewCompleted, canEditCompleted, canReceiveStock, canPaymentOrders, canDeleteCompleted, handleOpenPayment, handleOpenViewPayment, handleReceiveFromList]);

    const dataTableActions = useMemo(() => (
        <DateRangePicker
            startDate={dateRange.start}
            endDate={dateRange.end}
            onChange={(start, end) => setDateRange({ start, end })}
        />
    ), [dateRange]);

    const activeTotals = useMemo(() => ({
        grand_total: (rows) => <span className="font-bold text-slate-700 dark:text-slate-200">{formatCurrency(rows.reduce((sum, row) => {
            const amount = row.status === 'PARTIALLY_RECEIVED' ? row.received_grand_total : row.grand_total;
            return sum + (parseFloat(amount) || 0);
        }, 0), currencyCode)}</span>,
    }), [formatCurrency, currencyCode]);

    const completedTotals = useMemo(() => ({
        grand_total: (rows) => <span className="font-bold text-slate-700 dark:text-slate-200">{formatCurrency(rows.reduce((sum, row) => {
            const amount = row.status === 'PARTIALLY_RECEIVED' ? row.received_grand_total : row.grand_total;
            return sum + (parseFloat(amount) || 0);
        }, 0), currencyCode)}</span>,
        total_paid: (rows) => <span className="font-bold text-green-600 dark:text-green-400">{formatCurrency(rows.reduce((sum, row) => sum + (parseFloat(row.total_paid) || 0), 0), currencyCode)}</span>,
        balance_due: (rows) => <span className="font-bold text-amber-600 dark:text-amber-400">{formatCurrency(rows.reduce((sum, row) => {
            const amount = row.status === 'PARTIALLY_RECEIVED' ? row.received_balance_due : row.balance_due;
            return sum + (parseFloat(amount) || 0);
        }, 0), currencyCode)}</span>,
    }), [formatCurrency, currencyCode]);

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Purchases')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage purchase orders, receive inventory, and track completed purchases.')}</p>
                </div>
                {onAdd && activeTab === 'orders' && canCreateOrders && (
                    <button
                        onClick={onAdd}
                        className="inline-flex items-center gap-1.5 px-3 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"
                    >
                        <Plus className="w-4 h-4" />
                        {t('Create Purchase Order')}
                    </button>
                )}
            </div>

            {/* Tabs */}
            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1">
                    {visibleTabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        const count = tab.key === 'orders'
                            ? totalOrderCount
                            : tab.key === 'completed'
                            ? completedCount
                            : null;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => {
                                    if (tab.key === 'receive') setReceivingPOId(null);
                                    setActiveTab(tab.key);
                                }}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {t(tab.label)}
                                {count !== null && (
                                    <span className={`ml-1 inline-flex items-center justify-center px-1.5 py-0.5 text-xs font-medium rounded-full ${
                                        isActive
                                            ? 'bg-indigo-100 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-400'
                                            : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                                    }`}>
                                        {count}
                                    </span>
                                )}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {/* Tab Content */}
            {activeTab === 'orders' && (
                <DataTable
                    title={t('All Purchase Orders')}
                    columns={columns}
                    {...ordersTable.tableProps}
                    searchable
                    searchPlaceholder="Search PO, GRN, or supplier..."
                    exportable
                    exportFilename="purchase-orders"
                    permissions={permissions}
                    filters={tableFilters}
                    rowActions={activeRowActions}
                    onRowClick={(row) => setViewOrderId(row.id)}
                    actions={dataTableActions}
                    totals={activeTotals}
                    showAddedOn={false}
                    emptyMessage={t('No purchase orders found. Create one to get started.')}
                />
            )}

            {activeTab === 'receive' && (
                <ReceivePurchaseOrderPage
                    purchaseOrderId={receivingPOId}
                    onCancel={handleReceiveCancel}
                    onComplete={handleReceiveComplete}
                    onEdit={(po) => {
                        handleReceiveCancel();
                        onEdit?.(po);
                    }}
                />
            )}

            {activeTab === 'completed' && (
                <DataTable
                    title={t('Completed Purchases')}
                    columns={completedColumns}
                    {...ordersTable.tableProps}
                    searchable
                    searchPlaceholder="Search PO, GRN, or supplier..."
                    exportable
                    exportFilename="completed-purchases"
                    permissions={permissions}
                    filters={completedFilters}
                    rowActions={completedRowActions}
                    onRowClick={(row) => setViewCompletedId(row.id)}
                    actions={dataTableActions}
                    totals={completedTotals}
                    showAddedOn={false}
                    emptyMessage={t('No completed purchases yet. Receive stock against an order to see it here.')}
                />
            )}

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                onCancel={() => setItemToDelete(null)}
                onConfirm={handleDelete}
                title={t('Delete Purchase Order')}
                message={t('Are you sure you want to delete "{no}"? If this purchase has received stock, all received records and stock will be reversed. This action cannot be undone.', { no: itemToDelete?.po_number })}
                confirmText="Delete"
            />

            <PaymentFormModal
                isOpen={!!paymentPO}
                onClose={handleClosePayment}
                title={t('Add Payment — {no}', { no: paymentPO?.po_number || '' })}
                company={company}
                document={paymentPO}
                summary={paymentSummary ? {
                    grand_total: paymentSummary.grand_total,
                    total_paid: paymentSummary.total_paid,
                    balance_due: paymentSummary.balance_due,
                    payment_status: paymentSummary.payment_status,
                } : null}
                currencyCode={currencyCode}
                config={{
                    partyLabel: 'Supplier',
                    partyField: 'supplier',
                    documentLabel: 'Purchase Order',
                    documentNumberField: 'po_number',
                    dateField: 'order_date',
                    dateLabel: 'Order Date',
                    branchField: null,
                }}
                onSave={handleSavePayment}
                saving={savingPayment}
                defaultDate={todayInTimezone()}
            />

            {/* View Payment Modal */}
            <PaymentViewModal
                isOpen={!!viewPaymentPO}
                onClose={handleCloseViewPayment}
                title={t('Payment Records — {no}', { no: viewPaymentPO?.po_number || '' })}
                company={company}
                document={viewPaymentPO}
                payments={viewPaymentRecords}
                summary={viewPaymentSummary}
                loading={loadingViewPayments}
                currencyCode={currencyCode}
                config={{
                    partyLabel: 'Supplier',
                    partyField: 'supplier',
                    documentLabel: 'Purchase Order',
                    documentNumberField: 'po_number',
                    dateField: 'order_date',
                    dateLabel: 'Order Date',
                    branchField: null,
                }}
                onEditPayment={handleEditPayment}
                onDeletePayment={handleDeletePayment}
            />

            {/* Row-click view modals */}
            <PurchaseOrderViewModal
                isOpen={!!viewOrderId}
                onClose={() => setViewOrderId(null)}
                purchaseOrderId={viewOrderId}
                permissions={permissions}
            />
            <CompletedPurchaseViewModal
                isOpen={!!viewCompletedId}
                onClose={() => setViewCompletedId(null)}
                purchaseOrderId={viewCompletedId}
                permissions={permissions}
            />
        </div>
    );
}
