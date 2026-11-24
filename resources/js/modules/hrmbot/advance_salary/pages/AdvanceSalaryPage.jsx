import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { DataTable, Modal, DeleteConfirmation, useCurrencyFormatter, useServerTable, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { StatusBadge, statusConfig } from '../advanceSalaryStatus';
import { useEnabledModules } from '../../../../navigation/enabledModules';
import { Check, X, Pause, Eye, Wallet, Clock, User, FileText, Trash2 } from 'lucide-react';

export default function AdvanceSalaryPage({ permissions = [] }) {
    const { formatCurrency } = useCurrencyFormatter();
    const { formatDateTime } = useDateFormatter();
    const t = useT();
    const [activeTab, setActiveTab] = useState('all');
    const [actionModal, setActionModal] = useState(null);
    const [actionRemarks, setActionRemarks] = useState('');
    const [actionAccountId, setActionAccountId] = useState('');
    const [actionLoading, setActionLoading] = useState(false);
    const [viewingRequest, setViewingRequest] = useState(null);
    const [deletingRequest, setDeletingRequest] = useState(null);
    const [deleting, setDeleting] = useState(false);
    const [paymentAccounts, setPaymentAccounts] = useState([]);
    const enabledModules = useEnabledModules();
    const accountingEnabled = enabledModules?.includes('Accounting') ?? false;
    const toast = useToast();
    const table = useServerTable('api/advance-salary-requests', {
        baseParams: activeTab === 'all' ? {} : { status: activeTab },
        defaultSort: 'created_at',
        defaultDir: 'desc',
    });

    useEffect(() => {
        if (accountingEnabled) {
            axios.get('accounting/api/payment-accounts')
                .then((res) => setPaymentAccounts(res.data.data || []))
                .catch(() => setPaymentAccounts([]));
        }
    }, [accountingEnabled]);

    const statusCounts = table.extra.status_counts || {};
    const counts = {
        all: Object.values(statusCounts).reduce((sum, count) => sum + Number(count || 0), 0),
        pending: statusCounts.pending || 0,
        approved: statusCounts.approved || 0,
        rejected: statusCounts.rejected || 0,
        stalled: statusCounts.stalled || 0,
    };

    const tabs = [
        { key: 'all', label: t('All'), count: counts.all },
        { key: 'pending', label: t('Pending'), count: counts.pending },
        { key: 'approved', label: t('Approved'), count: counts.approved },
        { key: 'rejected', label: t('Rejected'), count: counts.rejected },
        { key: 'stalled', label: t('Stalled'), count: counts.stalled },
    ];

    const handleApprove = async () => {
        if (!actionModal) return;
        setActionLoading(true);
        try {
            await axios.post(`api/advance-salary-requests/${actionModal.id}/approve`, {
                admin_remarks: actionRemarks || undefined,
                payment_account_id: actionAccountId || undefined,
            });
            toast.success(t('Request approved. Deduction added to payslip.'));
            setActionModal(null);
            setActionRemarks('');
            setActionAccountId('');
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleReject = async () => {
        if (!actionModal || !actionRemarks.trim()) {
            toast.error(t('A reason is required to reject the request'));
            return;
        }
        setActionLoading(true);
        try {
            await axios.post(`api/advance-salary-requests/${actionModal.id}/reject`, {
                admin_remarks: actionRemarks,
            });
            toast.success(t('Request rejected'));
            setActionModal(null);
            setActionRemarks('');
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleStall = async () => {
        if (!actionModal) return;
        setActionLoading(true);
        try {
            await axios.post(`api/advance-salary-requests/${actionModal.id}/stall`, {
                admin_remarks: actionRemarks || undefined,
            });
            toast.success(t('Request stalled'));
            setActionModal(null);
            setActionRemarks('');
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to stall'));
        } finally {
            setActionLoading(false);
        }
    };

    // Opens instantly with the row's data, then refreshes from show() —
    // the fetch both loads the freshest state and writes the `viewed`
    // audit row that inline-only rendering never triggered.
    const handleView = (row) => {
        setViewingRequest(row);
        axios.get(`api/advance-salary-requests/${row.id}`)
            .then((res) => setViewingRequest(res.data.data))
            .catch(() => {});
    };

    const handleDelete = async () => {
        if (!deletingRequest) return;
        setDeleting(true);
        try {
            await axios.delete(`api/advance-salary-requests/${deletingRequest.id}`);
            toast.success(t('Request deleted'));
            setDeletingRequest(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        } finally {
            setDeleting(false);
        }
    };

    const formatMonth = (monthStr) => {
        if (!monthStr) return '—';
        const [year, month] = monthStr.split('-');
        const date = new Date(year, month - 1);
        return new Intl.DateTimeFormat(undefined, { month: 'long', year: 'numeric' }).format(date);
    };

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            isTitle: true,
            render: (row) => (
                <div className="flex items-center gap-2">
                    <div className="w-8 h-8 rounded-full bg-indigo-100 dark:bg-indigo-900/40 flex items-center justify-center text-xs font-semibold text-indigo-600 dark:text-indigo-300">
                        {(row.employee?.first_name?.charAt(0) || '?')}
                    </div>
                    <div>
                        <div className="text-sm font-medium text-gray-700 dark:text-slate-200">
                            {row.employee ? `${row.employee.first_name} ${row.employee.last_name}` : '—'}
                        </div>
                        <div className="text-xs text-gray-400">{row.employee?.employee_number || ''}</div>
                    </div>
                </div>
            ),
        },
        {
            key: 'amount',
            label: t('Amount'),
            render: (row) => (
                <span className="text-sm font-semibold text-gray-700 dark:text-slate-200">
                    {formatCurrency(row.amount, row.currency_code)}
                </span>
            ),
        },
        {
            key: 'requested_month',
            label: t('Month'),
            render: (row) => <span className="text-sm text-gray-600 dark:text-slate-300">{formatMonth(row.requested_month)}</span>,
        },
        {
            key: 'reason',
            label: t('Reason'),
            hideOnMobile: true,
            render: (row) => <span className="text-sm text-gray-600 dark:text-slate-300 truncate max-w-xs block">{row.reason}</span>,
        },
        {
            key: 'status',
            label: t('Status'),
            render: (row) => <StatusBadge status={row.status} />,
        },
        {
            key: 'created_at',
            label: t('Requested'),
            hideOnMobile: true,
            render: (row) => <span className="text-xs text-gray-400">{formatDateTime(row.created_at) || '—'}</span>,
        },
        {
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            render: (row) => <DataTable.ActionMenu actions={rowActions} row={row} />,
        },
    ];

    const rowActions = (row) => {
        const actions = [
            { label: t('View'), icon: Eye, onClick: () => handleView(row) },
        ];

        if ((row.status === 'pending' || row.status === 'stalled') && permissions.includes('advance_salary.approve')) {
            actions.push({ label: t('Approve'), icon: Check, onClick: () => { setActionModal(row); setActionRemarks(''); }, variant: 'success' });
            actions.push({ label: t('Reject'), icon: X, onClick: () => { setActionModal(row); setActionRemarks(''); }, variant: 'danger' });
            actions.push({ label: t('Stall'), icon: Pause, onClick: () => { setActionModal(row); setActionRemarks(row.admin_remarks || ''); }, variant: 'info' });
        }

        if (row.status !== 'approved' && permissions.includes('advance_salary.approve')) {
            actions.push({ label: t('Delete'), icon: Trash2, onClick: () => setDeletingRequest(row), variant: 'danger' });
        }

        return actions;
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Wallet className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Advance Salary Requests')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Review and manage employee advance salary requests.')}</p>
                </div>
            </div>

            {/* Tabs */}
            <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800 overflow-x-auto">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        onClick={() => setActiveTab(tab.key)}
                        className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px flex items-center gap-2 whitespace-nowrap ${
                            activeTab === tab.key
                                ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                        }`}
                    >
                        {t(tab.label)}
                        {tab.count > 0 && (
                            <span className={`inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 text-xs font-semibold rounded-full ${
                                activeTab === tab.key
                                    ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300'
                                    : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                            }`}>
                                {tab.count}
                            </span>
                        )}
                    </button>
                ))}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                searchable
                exportable
                exportFilename="advance-salary-requests"
            />

            {/* Action Modal (Approve/Reject/Stall) */}
            {!!actionModal && (
                <Modal
                    isOpen={!!actionModal}
                    onClose={() => { setActionModal(null); setActionRemarks(''); }}
                    title={['pending', 'stalled'].includes(actionModal.status) ? t('Process Advance Salary Request') : t('Update Advance Salary Request')}
                    size="md"
                >
                    <div className="space-y-4">
                        <div className="bg-gray-50 dark:bg-slate-800 rounded-lg p-4 space-y-2">
                            <div className="flex items-center gap-2 text-sm">
                                <User className="w-4 h-4 text-gray-400" />
                                <span className="text-gray-700 dark:text-slate-300 font-medium">
                                    {actionModal.employee ? `${actionModal.employee.first_name} ${actionModal.employee.last_name}` : '—'}
                                </span>
                            </div>
                            <div className="flex items-center gap-2 text-sm">
                                <Wallet className="w-4 h-4 text-gray-400" />
                                <span className="text-gray-700 dark:text-slate-300">
                                    {formatCurrency(actionModal.amount, actionModal.currency_code)}
                                    {(actionModal.installments || 1) > 1 && (
                                        <span className="text-gray-400">
                                            {' '}(in {actionModal.installments} {t('installments of')} {formatCurrency(Math.round(actionModal.amount / actionModal.installments * 100) / 100, actionModal.currency_code)})
                                        </span>
                                    )}
                                </span>
                            </div>
                            <div className="flex items-center gap-2 text-sm">
                                <Clock className="w-4 h-4 text-gray-400" />
                                <span className="text-gray-700 dark:text-slate-300">{formatMonth(actionModal.requested_month)}</span>
                            </div>
                            <div className="flex items-start gap-2 text-sm">
                                <FileText className="w-4 h-4 text-gray-400 mt-0.5" />
                                <span className="text-gray-600 dark:text-slate-400">{actionModal.reason}</span>
                            </div>
                        </div>

                        {['pending', 'stalled'].includes(actionModal.status) && paymentAccounts.length > 0 && (
                            <div>
                                <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">
                                    {t('Pay From Account')}
                                </label>
                                <select
                                    value={actionAccountId}
                                    onChange={(e) => setActionAccountId(e.target.value)}
                                    className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none"
                                >
                                    <option value="">{t('Default cash account')}</option>
                                    {paymentAccounts.map((a) => (
                                        <option key={a.id} value={a.id}>{a.account_number} — {a.name}</option>
                                    ))}
                                </select>
                                <p className="text-xs text-gray-400 mt-1">{t('The disbursement posts Dr Employee Advances / Cr this account.')}</p>
                            </div>
                        )}

                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">
                                {t('Admin Remarks')} {['pending', 'stalled'].includes(actionModal.status) && t('(required for rejection)')}
                            </label>
                            <textarea
                                value={actionRemarks}
                                onChange={(e) => setActionRemarks(e.target.value)}
                                rows={3}
                                className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none"
                                placeholder={t('Enter remarks...')}
                            />
                        </div>

                        <div className="flex flex-wrap gap-3">
                            <button
                                onClick={handleApprove}
                                disabled={actionLoading}
                                className="px-4 py-2 bg-green-600 text-white rounded-lg text-sm font-medium hover:bg-green-700 disabled:opacity-50 flex items-center gap-2"
                            >
                                <Check className="w-4 h-4" /> {t('Approve')}
                            </button>
                            <button
                                onClick={handleStall}
                                disabled={actionLoading}
                                className="px-4 py-2 bg-blue-600 text-white rounded-lg text-sm font-medium hover:bg-blue-700 disabled:opacity-50 flex items-center gap-2"
                            >
                                <Pause className="w-4 h-4" /> {t('Stall')}
                            </button>
                            <button
                                onClick={handleReject}
                                disabled={actionLoading}
                                className="px-4 py-2 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-700 disabled:opacity-50 flex items-center gap-2"
                            >
                                <X className="w-4 h-4" /> {t('Reject')}
                            </button>
                            <button
                                onClick={() => { setActionModal(null); setActionRemarks(''); }}
                                className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                            >
                                {t('Cancel')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

            {/* View Modal */}
            {!!viewingRequest && (
                <Modal
                    isOpen={!!viewingRequest}
                    onClose={() => setViewingRequest(null)}
                    title={t('Advance Salary Request Details')}
                    size="md"
                >
                    <div className="space-y-3">
                        <div className="grid grid-cols-2 gap-4">
                            <div>
                                <div className="text-xs text-gray-400">{t('Employee')}</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">
                                    {viewingRequest.employee ? `${viewingRequest.employee.first_name} ${viewingRequest.employee.last_name}` : '—'}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('Status')}</div>
                                <div className="mt-1"><StatusBadge status={viewingRequest.status} /></div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('Amount')}</div>
                                <div className="text-sm font-semibold text-gray-700 dark:text-slate-300">
                                    {formatCurrency(viewingRequest.amount, viewingRequest.currency_code)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('Requested Month')}</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">{formatMonth(viewingRequest.requested_month)}</div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-400">{t('Installments')}</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">
                                    {(viewingRequest.installments || 1) > 1
                                        ? `${viewingRequest.installments} × ${formatCurrency(Math.round(viewingRequest.amount / viewingRequest.installments * 100) / 100, viewingRequest.currency_code)}`
                                        : t('1 (full amount)')}
                                </div>
                            </div>
                        </div>
                        <div>
                            <div className="text-xs text-gray-400">{t('Reason')}</div>
                            <div className="text-sm text-gray-700 dark:text-slate-300">{viewingRequest.reason}</div>
                        </div>
                        {viewingRequest.admin_remarks && (
                            <div>
                                <div className="text-xs text-gray-400">{t('Admin Remarks')}</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">{viewingRequest.admin_remarks}</div>
                            </div>
                        )}
                        {viewingRequest.processor && (
                            <div>
                                <div className="text-xs text-gray-400">{t('Processed By')}</div>
                                <div className="text-sm text-gray-700 dark:text-slate-300">{viewingRequest.processor.name}</div>
                            </div>
                        )}
                        <div>
                            <div className="text-xs text-gray-400">{t('Requested On')}</div>
                            <div className="text-sm text-gray-700 dark:text-slate-300">{formatDateTime(viewingRequest.created_at) || '—'}</div>
                        </div>
                    </div>
                </Modal>
            )}

            {!!deletingRequest && (
                <DeleteConfirmation
                    isOpen={!!deletingRequest}
                    title={t('Delete advance salary request?')}
                    message={t('This permanently removes the {status} request for {month}. This cannot be undone.', { status: t(deletingRequest.status), month: formatMonth(deletingRequest.requested_month) })}
                    onConfirm={handleDelete}
                    onCancel={() => setDeletingRequest(null)}
                    loading={deleting}
                />
            )}
        </div>
    );
}
