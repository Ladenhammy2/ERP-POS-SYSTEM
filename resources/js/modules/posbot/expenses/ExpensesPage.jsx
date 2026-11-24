import React, { useEffect, useState, useMemo, useCallback } from 'react';
import axios from 'axios';
import {
    useToast, useT, DataTable, useCurrencyFormatter, useDateFormatter,
    useCompanySettings, KpiCard, Modal, Button,
    PaymentFormModal, PaymentViewModal, DateRangePicker, BRANCH_FILTER, useServerTable,
} from '../../../components/shared';
import { useIdempotentSubmit } from '../../../components/shared/useIdempotentSubmit';
import {
    Plus, Eye, Pencil, Printer, Wallet, XCircle, Send,
    CheckCircle, Ban, DollarSign, AlertCircle, Tag, CreditCard, Receipt,
} from 'lucide-react';
import ExpenseCategoriesPage from './ExpenseCategoriesPage';

const TABS = [
    { key: 'all', label: t('All Expenses'), icon: Wallet, permission: 'expense.view' },
    { key: 'categories', label: t('Categories'), icon: Tag, permission: 'expense.manage_categories' },
];

const STATUS_META = {
    DRAFT: { label: t('Draft'), cls: 'bg-slate-100 text-slate-600 dark:bg-slate-700/30 dark:text-slate-400' },
    SUBMITTED: { label: t('Submitted'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PENDING_APPROVAL: { label: t('Pending'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    APPROVED: { label: t('Approved'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
    REJECTED: { label: t('Rejected'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    CANCELLED: { label: t('Cancelled'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
};

const PAYMENT_STATUS_META = {
    UNPAID: { label: t('Unpaid'), cls: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400' },
    PARTIALLY_PAID: { label: t('Partial'), cls: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400' },
    PAID: { label: t('Paid'), cls: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' },
};

const STATUS_OPTIONS = Object.entries(STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));
const PAYMENT_STATUS_OPTIONS = Object.entries(PAYMENT_STATUS_META).map(([value, meta]) => ({ value, label: meta.label }));

const PAYMENT_METHOD_LABELS = {
    CASH: 'Cash',
    BANK_TRANSFER: 'Bank Transfer',
    CHEQUE: 'Cheque',
    MOBILE_MONEY: 'Mobile Money',
    CASH_UNLINKED: 'Cash (Unlinked)',
};

/**
 * Build a "party" object that the shared PaymentFormModal / PaymentViewModal
 * can render. Expenses use either a free-text payee_name or an optional
 * supplier link, so we synthesize a minimal party shape.
 */
function buildParty(expense) {
    if (expense.supplier) {
        return {
            name: expense.supplier.name,
            code: expense.supplier.code,
            phone: expense.supplier.phone,
            email: expense.supplier.email,
            address: expense.supplier.address,
        };
    }
    return {
        name: expense.payee_name || '—',
        code: null,
        phone: null,
        email: null,
        address: null,
    };
}

export default function ExpensesPage({ onAdd, onEdit, onView, permissions = [], initialTab = 'all' }) {
    const [activeTab, setActiveTab] = useState(initialTab);
    const [kpis, setKpis] = useState({ todayTotal: 0, weekTotal: 0, monthTotal: 0, totalPaid: 0, totalOutstanding: 0 });
    const [cancelItem, setCancelItem] = useState(null);
    const [cancelling, setCancelling] = useState(false);
    const [rejectItem, setRejectItem] = useState(null);
    const [rejecting, setRejecting] = useState(false);

    // Payment form modal state (shared PaymentFormModal)
    const [paymentExpense, setPaymentExpense] = useState(null);
    const [paymentSummary, setPaymentSummary] = useState(null);
    const [savingPayment, setSavingPayment] = useState(false);
    const { requestId: paymentRequestId, rotateRequestId: rotatePaymentRequestId, guard: paymentGuard } = useIdempotentSubmit();

    // Payment view modal state (shared PaymentViewModal)
    const [viewPaymentExpense, setViewPaymentExpense] = useState(null);
    const [viewPaymentRecords, setViewPaymentRecords] = useState([]);
    const [viewPaymentSummary, setViewPaymentSummary] = useState(null);
    const [loadingViewPayments, setLoadingViewPayments] = useState(false);

    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDate, toDateInputValue } = useDateFormatter();
    const { settings, company } = useCompanySettings();
    const currencyCode = settings?.default_currency_code || '';

    const canView = permissions.includes('expense.view');
    const canCreate = permissions.includes('expense.create');
    const canEdit = permissions.includes('expense.edit');
    const canDelete = permissions.includes('expense.delete');
    const canPrint = permissions.includes('expense.view');
    const canApprove = permissions.includes('expense.approve');
    const canCancel = permissions.includes('expense.cancel');
    const canPay = permissions.includes('expense.pay');
    const canManageCategories = permissions.includes('expense.manage_categories');

    const visibleTabs = useMemo(() => {
        return TABS.filter((tab) => !tab.permission || permissions.includes(tab.permission));
    }, [permissions]);

    const todayInTimezone = useCallback(() => toDateInputValue(new Date()), [toDateInputValue]);

    const expensesTable = useServerTable('api/expenses', {
        baseParams: {},
        defaultSort: 'created_at',
    });
    const fetchExpenses = expensesTable.refresh;
    const loading = expensesTable.loading;
    const filterValues = expensesTable.filterValues;
    const setFilterValues = expensesTable.onFilterChange;
    const summaryParams = {
        ...expensesTable.queryParams,
        ...(filterValues.date_from ? { date_from: filterValues.date_from } : {}),
        ...(filterValues.date_to ? { date_to: filterValues.date_to } : {}),
    };

    useEffect(() => {
        if (activeTab !== 'all') return;
        axios.get('api/expenses/summary', { params: summaryParams })
            .then((res) => setKpis(res.data.data || { todayTotal: 0, weekTotal: 0, monthTotal: 0, totalPaid: 0, totalOutstanding: 0 }))
            .catch(() => setKpis({ todayTotal: 0, weekTotal: 0, monthTotal: 0, totalPaid: 0, totalOutstanding: 0 }));
    }, [activeTab, expensesTable.queryKey, filterValues.date_from, filterValues.date_to]);

    const handlePrint = useCallback((expense) => {
        window.open(`api/expenses/${expense.id}/pdf`, '_blank');
    }, []);

    const handleSubmit = useCallback(async (expense) => {
        try {
            await axios.post(`api/expenses/${expense.id}/submit`);
            toast.success(t('Expense submitted for approval'));
            fetchExpenses();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to submit expense'));
        }
    }, [toast, fetchExpenses]);

    const handleApprove = useCallback(async (expense) => {
        try {
            await axios.post(`api/expenses/${expense.id}/approve`);
            toast.success(t('Expense approved'));
            fetchExpenses();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve expense'));
        }
    }, [toast, fetchExpenses]);

    const handleCancel = async () => {
        if (!cancelItem) return;
        setCancelling(true);
        try {
            await axios.post(`api/expenses/${cancelItem.id}/cancel`, {
                cancellation_reason: cancelItem.cancellation_reason,
            });
            toast.success(t('Expense cancelled'));
            setCancelItem(null);
            fetchExpenses();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to cancel expense'));
        } finally {
            setCancelling(false);
        }
    };

    const handleReject = async () => {
        if (!rejectItem) return;
        setRejecting(true);
        try {
            await axios.post(`api/expenses/${rejectItem.id}/reject`, {
                rejection_reason: rejectItem.rejection_reason,
            });
            toast.success(t('Expense rejected'));
            setRejectItem(null);
            fetchExpenses();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject expense'));
        } finally {
            setRejecting(false);
        }
    };

    // ─── Payment form modal handlers ───
    const handleOpenPayment = useCallback(async (expense) => {
        // Attach the synthesized party so the shared modal can render it
        setPaymentExpense({ ...expense, party: buildParty(expense) });
        try {
            const res = await axios.get(`api/expenses/${expense.id}/payments`);
            setPaymentSummary(res.data.summary || null);
        } catch {
            setPaymentSummary(null);
        }
    }, []);

    const handleClosePayment = useCallback(() => {
        setPaymentExpense(null);
        setPaymentSummary(null);
    }, []);

    const handleSavePayment = useCallback((formData) => paymentGuard(async () => {
        if (!paymentExpense) return;
        const amount = parseFloat(formData.amount);
        if (!amount || amount <= 0) {
            toast.error(t('Please enter a valid payment amount'));
            return;
        }
        setSavingPayment(true);
        try {
            await axios.post(`api/expenses/${paymentExpense.id}/payments`, {
                ...formData,
                client_request_id: paymentRequestId(),
            });
            toast.success(t('Payment recorded successfully'));
            rotatePaymentRequestId();
            handleClosePayment();
            fetchExpenses();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to record payment'));
        } finally {
            setSavingPayment(false);
        }
    }), [paymentExpense, toast, handleClosePayment, fetchExpenses, paymentGuard, paymentRequestId, rotatePaymentRequestId]);

    // ─── Payment view modal handlers ───
    const handleOpenViewPayment = useCallback(async (expense) => {
        setViewPaymentExpense({ ...expense, party: buildParty(expense) });
        setLoadingViewPayments(true);
        try {
            const res = await axios.get(`api/expenses/${expense.id}/payments`);
            setViewPaymentRecords(res.data.data || []);
            setViewPaymentSummary(res.data.summary || null);
        } catch {
            setViewPaymentRecords([]);
            setViewPaymentSummary(null);
        } finally {
            setLoadingViewPayments(false);
        }
    }, []);

    const handleCloseViewPayment = useCallback(() => {
        setViewPaymentExpense(null);
        setViewPaymentRecords([]);
        setViewPaymentSummary(null);
    }, []);

    const handleEditPayment = useCallback(async (payment, newData) => {
        if (!viewPaymentExpense) return;
        try {
            await axios.put(
                `api/expenses/${viewPaymentExpense.id}/payments/${payment.id}`,
                newData
            );
            toast.success(t('Payment updated successfully'));
            // Refresh view payment data
            const res = await axios.get(`api/expenses/${viewPaymentExpense.id}/payments`);
            setViewPaymentRecords(res.data.data || []);
            setViewPaymentSummary(res.data.summary || null);
            fetchExpenses();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update payment'));
            throw err;
        }
    }, [viewPaymentExpense, toast, fetchExpenses]);

    const handleDeletePayment = useCallback(async (payment) => {
        if (!viewPaymentExpense) return;
        try {
            await axios.delete(
                `api/expenses/${viewPaymentExpense.id}/payments/${payment.id}`
            );
            toast.success(t('Payment deleted successfully'));
            // Refresh view payment data
            const res = await axios.get(`api/expenses/${viewPaymentExpense.id}/payments`);
            setViewPaymentRecords(res.data.data || []);
            setViewPaymentSummary(res.data.summary || null);
            fetchExpenses();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete payment'));
            throw err;
        }
    }, [viewPaymentExpense, toast, fetchExpenses]);

    const columns = useMemo(() => [
        {
            key: 'expense_number',
            label: t('Expense #'),
            className: 'text-left',
            render: (row) => (
                <span className="font-medium text-slate-700 dark:text-slate-200">{row.expense_number}</span>
            ),
        },
        {
            key: 'expense_date',
            label: t('Date'),
            format: 'date',
            render: (row) => <span className="text-slate-600 dark:text-slate-300">{formatDate(row.expense_date)}</span>,
        },
        {
            key: 'category',
            label: t('Category'),
            render: (row) => (
                <span className="text-slate-600 dark:text-slate-300">
                    {row.category?.name || row.category || t('N/A')}
                </span>
            ),
        },
        {
            key: 'description',
            label: t('Description'),
            className: 'text-left',
            render: (row) => (
                <div className="max-w-xs truncate text-slate-600 dark:text-slate-300" title={row.description}>
                    {row.description}
                </div>
            ),
        },
        {
            key: 'payee_name',
            label: t('Payee'),
            render: (row) => (
                <span className="text-slate-600 dark:text-slate-300">
                    {row.payee_name || row.supplier?.name || t('N/A')}
                </span>
            ),
        },
        {
            key: 'amount',
            label: t('Amount'),
            align: 'right',
            render: (row) => (
                <span className="font-semibold text-slate-700 dark:text-slate-200">
                    {formatCurrency(row.amount)}
                </span>
            ),
        },
        {
            key: 'status',
            label: t('Status'),
            render: (row) => {
                const meta = STATUS_META[row.status] || STATUS_META.DRAFT;
                return (
                    <span className={`inline-flex px-2 py-1 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
        },
        {
            key: 'payment_methods',
            label: t('Method'),
            render: (row) => {
                const methods = row.payment_methods || [];
                if (methods.length === 0) {
                    return <span className="text-xs text-slate-400">—</span>;
                }
                return (
                    <div className="flex flex-wrap gap-1">
                        {methods.map((m) => (
                            <span key={m} className="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-slate-100 text-slate-600 dark:bg-slate-700/40 dark:text-slate-300">
                                {t(PAYMENT_METHOD_LABELS[m] || m)}
                            </span>
                        ))}
                    </div>
                );
            },
        },
        {
            key: 'payment_status',
            label: t('Payment'),
            render: (row) => {
                const meta = PAYMENT_STATUS_META[row.payment_status] || PAYMENT_STATUS_META.UNPAID;
                return (
                    <span className={`inline-flex px-2 py-1 rounded-full text-xs font-medium ${meta.cls}`}>
                        {t(meta.label)}
                    </span>
                );
            },
        },
    ], [formatCurrency, formatDate]);

    const rowActions = useMemo(() => {
        const actions = [
            {
                label: t('View'),
                icon: Eye,
                show: () => canView,
                onClick: (row) => onView?.(row),
            },
            {
                label: t('Print'),
                icon: Printer,
                show: () => canPrint,
                onClick: (row) => handlePrint(row),
            },
        ];

        actions.push({
            label: t('Edit'),
            icon: Pencil,
            onClick: (row) => onEdit?.(row),
            show: (row) => row.status === 'DRAFT' && canEdit,
        });

        actions.push({
            label: t('Submit'),
            icon: Send,
            onClick: (row) => handleSubmit(row),
            show: (row) => row.status === 'DRAFT' && canEdit,
        });

        actions.push({
            label: t('Approve'),
            icon: CheckCircle,
            onClick: (row) => handleApprove(row),
            show: (row) => ['SUBMITTED', 'PENDING_APPROVAL'].includes(row.status) && canApprove,
        });

        actions.push({
            label: t('Reject'),
            icon: Ban,
            onClick: (row) => setRejectItem({ ...row, rejection_reason: '' }),
            show: (row) => ['SUBMITTED', 'PENDING_APPROVAL'].includes(row.status) && canApprove,
        });

        actions.push({
            label: t('Cancel'),
            icon: XCircle,
            onClick: (row) => setCancelItem({ ...row, cancellation_reason: '' }),
            show: (row) => row.status !== 'CANCELLED' && canCancel,
        });

        actions.push({
            label: t('View Payments'),
            icon: Receipt,
            onClick: (row) => handleOpenViewPayment(row),
            show: (row) => parseFloat(row.amount_paid) > 0 && canView,
        });

        actions.push({
            label: t('Add Payment'),
            icon: CreditCard,
            onClick: (row) => handleOpenPayment(row),
            show: (row) => row.status === 'APPROVED' && parseFloat(row.balance_due) > 0 && canPay,
        });

        return actions;
    }, [onView, onEdit, handlePrint, handleSubmit, handleApprove, handleOpenPayment, handleOpenViewPayment, canView, canPrint, canEdit, canApprove, canCancel, canPay]);

    const filters = useMemo(() => [
        {
            key: 'status',
            label: t('Status'),
            options: STATUS_OPTIONS,
        },
        {
            key: 'payment_status',
            label: t('Payment'),
            options: PAYMENT_STATUS_OPTIONS,
        },
        {
            key: 'category_id',
            label: t('Category'),
            asyncOptions: {
                endpoint: 'api/expense-categories/search',
                resolveEndpoint: (id) => `api/expense-categories/${id}/lookup`,
                valueKey: 'id',
                labelKey: 'name',
                serverSearch: true,
            },
        },
        BRANCH_FILTER,
    ], []);

    const dataTableActions = useMemo(() => (
        <DateRangePicker
            startDate={filterValues.date_from || ''}
            endDate={filterValues.date_to || ''}
            onChange={(start, end) => setFilterValues((prev) => ({
                ...prev,
                date_from: start || '',
                date_to: end || '',
            }))}
        />
    ), [filterValues.date_from, filterValues.date_to]);

    // Shared PaymentFormModal / PaymentViewModal config for expenses.
    // The party is synthesized as `party` on the document object so the
    // shared modal can render it via partyField: 'party'.
    const paymentModalConfig = {
        partyLabel: 'Payee',
        partyField: 'party',
        documentLabel: 'Expense',
        documentNumberField: 'expense_number',
        dateField: 'expense_date',
        dateLabel: 'Expense Date',
        branchField: 'branch',
    };

    return (
        <div className="space-y-6">
            {/* Page Header */}
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <Wallet className="w-5 h-5" />
                        {t('Expenses')}
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        {t('Track and manage business operating expenses, approvals, and payments.')}
                    </p>
                </div>
                {activeTab === 'all' && canCreate && (
                    <Button variant="primary" size="sm" onClick={() => onAdd?.()} icon={Plus}>
                        {t('New Expense')}
                    </Button>
                )}
            </div>

            {/* Tabs */}
            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex gap-1 overflow-x-auto">
                    {visibleTabs.map((tab) => {
                        const Icon = tab.icon;
                        const isActive = activeTab === tab.key;
                        return (
                            <button
                                key={tab.key}
                                onClick={() => setActiveTab(tab.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}
                            >
                                <Icon className="w-4 h-4" />
                                {t(tab.label)}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {/* All Expenses Tab */}
            {activeTab === 'all' && (
                <>
                    {/* KPI Cards */}
                    <div className="grid grid-cols-2 lg:grid-cols-5 gap-4">
                        <KpiCard
                            title={t('Today')}
                            value={formatCurrency(kpis.todayTotal)}
                            icon={Wallet}
                            color="indigo"
                            loading={loading}
                        />
                        <KpiCard
                            title={t('This Week')}
                            value={formatCurrency(kpis.weekTotal)}
                            icon={DollarSign}
                            color="blue"
                            loading={loading}
                        />
                        <KpiCard
                            title={t('This Month')}
                            value={formatCurrency(kpis.monthTotal)}
                            icon={Wallet}
                            color="purple"
                            loading={loading}
                        />
                        <KpiCard
                            title={t('Total Paid')}
                            value={formatCurrency(kpis.totalPaid)}
                            icon={CheckCircle}
                            color="green"
                            loading={loading}
                        />
                        <KpiCard
                            title={t('Outstanding')}
                            value={formatCurrency(kpis.totalOutstanding)}
                            icon={AlertCircle}
                            color="red"
                            loading={loading}
                        />
                    </div>

                    {/* Expenses Table */}
                    <DataTable
                        title={t('Expenses')}
                        columns={columns}
                        {...expensesTable.tableProps}
                        rowActions={rowActions}
                        filters={filters}
                        searchPlaceholder={t('Search expense #, description, payee, reference...')}
                        exportFilename="expenses"
                        permissions={permissions}
                        actions={dataTableActions}
                    />
                </>
            )}

            {/* Categories Tab */}
            {activeTab === 'categories' && canManageCategories && (
                <ExpenseCategoriesPage embedded permissions={permissions} />
            )}

            {/* Cancel Modal */}
            <Modal
                isOpen={!!cancelItem}
                onClose={() => setCancelItem(null)}
                title={t('Cancel Expense')}
                size="sm"
            >
                {cancelItem && (
                    <div className="space-y-4">
                        <p className="text-sm text-slate-600 dark:text-slate-300">
                            {t('Are you sure you want to cancel expense {no}? This action cannot be undone.', { no: cancelItem.expense_number })}
                        </p>
                        <div>
                            <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                                {t('Cancellation Reason')} <span className="text-red-500">*</span>
                            </label>
                            <textarea
                                className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-red-500"
                                rows={3}
                                value={cancelItem.cancellation_reason}
                                onChange={(e) => setCancelItem({ ...cancelItem, cancellation_reason: e.target.value })}
                                placeholder={t('Enter the reason for cancellation...')}
                            />
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button variant="danger_outline" size="sm" onClick={() => setCancelItem(null)}>
                                {t('Close')}
                            </Button>
                            <Button
                                variant="danger"
                                size="sm"
                                onClick={handleCancel}
                                disabled={!cancelItem.cancellation_reason || cancelling}
                            >
                                {cancelling ? t('Cancelling...') : t('Cancel Expense')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            {/* Reject Modal */}
            <Modal
                isOpen={!!rejectItem}
                onClose={() => setRejectItem(null)}
                title={t('Reject Expense')}
                size="sm"
            >
                {rejectItem && (
                    <div className="space-y-4">
                        <p className="text-sm text-slate-600 dark:text-slate-300">
                            {t('Reject expense {no}?', { no: rejectItem.expense_number })}
                        </p>
                        <div>
                            <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">
                                {t('Rejection Reason')} <span className="text-red-500">*</span>
                            </label>
                            <textarea
                                className="w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-red-500"
                                rows={3}
                                value={rejectItem.rejection_reason}
                                onChange={(e) => setRejectItem({ ...rejectItem, rejection_reason: e.target.value })}
                                placeholder={t('Enter the reason for rejection...')}
                            />
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button variant="danger_outline" size="sm" onClick={() => setRejectItem(null)}>
                                {t('Close')}
                            </Button>
                            <Button
                                variant="danger"
                                size="sm"
                                onClick={handleReject}
                                disabled={!rejectItem.rejection_reason || rejecting}
                            >
                                {rejecting ? t('Rejecting...') : t('Reject Expense')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            {/* Payment Form Modal (shared component — same as sales/purchases) */}
            <PaymentFormModal
                isOpen={!!paymentExpense}
                onClose={handleClosePayment}
                title={t('Add Payment — {no}', { no: paymentExpense?.expense_number || '' })}
                company={company}
                document={paymentExpense}
                summary={paymentSummary ? {
                    grand_total: paymentSummary.grand_total,
                    total_paid: paymentSummary.amount_paid,
                    balance_due: paymentSummary.balance_due,
                    payment_status: paymentSummary.payment_status,
                } : null}
                currencyCode={currencyCode}
                config={paymentModalConfig}
                onSave={handleSavePayment}
                saving={savingPayment}
                defaultDate={todayInTimezone()}
            />

            {/* Payment View Modal (shared component — same as sales/purchases) */}
            <PaymentViewModal
                isOpen={!!viewPaymentExpense}
                onClose={handleCloseViewPayment}
                title={t('Payment Records — {no}', { no: viewPaymentExpense?.expense_number || '' })}
                company={company}
                document={viewPaymentExpense}
                payments={viewPaymentRecords}
                summary={viewPaymentSummary ? {
                    grand_total: viewPaymentSummary.grand_total,
                    total_paid: viewPaymentSummary.amount_paid,
                    balance_due: viewPaymentSummary.balance_due,
                    payment_status: viewPaymentSummary.payment_status,
                } : null}
                loading={loadingViewPayments}
                currencyCode={currencyCode}
                config={paymentModalConfig}
                onEditPayment={handleEditPayment}
                onDeletePayment={handleDeletePayment}
            />
        </div>
    );
}
