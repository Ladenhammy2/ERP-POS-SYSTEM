import React, { useState } from 'react';
import { DataTable, BRANCH_FILTER, EMPLOYEE_FILTER } from '../../../../components/shared';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Modal from '../../../../components/shared/Modal';
import Button from '../../../../components/shared/Button';
import { Pencil, Trash2, Plus, Check, X, Ban } from 'lucide-react';
import { useT } from '../../../../components/shared';

export default function LeaveRequestTable({ table, onEdit, onDelete, onAdd, onApprove, onReject, onCancel, permissions = [] }) {
    const t = useT();
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [itemToCancel, setItemToCancel] = useState(null);
    const [cancelling, setCancelling] = useState(null);
    const [rejecting, setRejecting] = useState(null);
    const [rejectionReason, setRejectionReason] = useState('');
    const [actionLoading, setActionLoading] = useState(false);

    const requestDelete = (item) => setItemToDelete(item);

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const closeConfirm = () => setItemToDelete(null);

    const handleRejectSubmit = async () => {
        setActionLoading(true);
        await onReject?.(rejecting, rejectionReason);
        setActionLoading(false);
        setRejecting(null);
        setRejectionReason('');
    };

    const closeReject = () => {
        setRejecting(null);
        setRejectionReason('');
    };

    const handleConfirmCancel = async () => {
        if (!itemToCancel) return;
        setCancelling(itemToCancel.id);
        await onCancel?.(itemToCancel);
        setCancelling(null);
        setItemToCancel(null);
    };

    const rowActions = [
        {
            label: t('Approve'),
            icon: Check,
            variant: 'success',
            show: (row) => row.status === 'pending' && permissions.includes('leave.approve'),
            disabled: actionLoading,
            onClick: (row) => onApprove?.(row),
        },
        {
            label: t('Reject'),
            icon: X,
            danger: true,
            show: (row) => row.status === 'pending' && permissions.includes('leave.approve'),
            disabled: actionLoading,
            onClick: (row) => {
                setRejecting(row);
                setRejectionReason('');
            },
        },
        {
            label: t('Cancel'),
            icon: Ban,
            danger: true,
            show: (row) => row.status === 'approved' && permissions.includes('leave.approve'),
            disabled: (row) => cancelling === row.id,
            onClick: (row) => setItemToCancel(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            show: (row) => row.status === 'pending' && permissions.includes('leave.manage'),
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: permissions.includes('leave.manage'),
            disabled: (row) => deleting === row.id,
            onClick: (row) => requestDelete(row),
        },
    ];

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            sortable: true,
            isTitle: true,
            render: (row) => (
                <div>
                    <div className="font-medium text-gray-800 dark:text-slate-200">
                        {row.employee ? `${row.employee.first_name} ${row.employee.last_name}` : '-'}
                    </div>
                    <div className="text-xs text-gray-500 dark:text-slate-400">
                        {row.employee?.employee_number}
                    </div>
                </div>
            ),
        },
        {
            key: 'leave_type',
            label: t('Leave Type'),
            sortable: true,
            render: (row) => row.leave_type?.name || '-',
        },
        {
            key: 'start_date',
            label: t('Start Date'),
            sortable: true,
        },
        {
            key: 'end_date',
            label: t('End Date'),
            sortable: true,
        },
        {
            key: 'total_days',
            label: t('Days'),
            sortable: true,
            render: (row) => (
                <span className="text-sm font-medium text-gray-700 dark:text-slate-300">
                    {parseFloat(row.total_days || 0).toFixed(1)}
                    {row.day_part && row.day_part !== 'full' && (
                        <span className="ml-1 text-xs text-gray-400 dark:text-slate-500">
                            ({row.day_part === 'first_half' ? 'AM' : 'PM'})
                        </span>
                    )}
                </span>
            ),
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => {
                const styles = {
                    pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
                    approved: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
                    rejected: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
                    cancelled: 'bg-gray-100 text-gray-600 dark:bg-slate-800 dark:text-slate-400',
                };
                return (
                    <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${styles[row.status] || styles.pending}`}>
                        {t(row.status)}
                    </span>
                );
            },
        },
        {
            key: 'approved_by',
            label: t('Approved By'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => row.approver?.name || (row.approved_at ? t('Approved') : '-'),
        },
        {
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            render: (row) => <DataTable.ActionMenu actions={rowActions} row={row} />,
        },
    ];

    return (
        <>
            <DataTable
                title={t('Leave Requests')}
                columns={columns}
                {...table.tableProps}
                searchable={true}
                exportFilename="leave-requests"
                filters={[
                    BRANCH_FILTER,
                    EMPLOYEE_FILTER,
                    {
                        key: 'leave_type_id',
                        label: t('Leave Type'),
                        asyncOptions: {
                            endpoint: 'api/leave-types/search',
                            valueKey: 'id',
                            labelKey: 'name',
                            subLabelKey: 'code',
                            serverSearch: true,
                            // The filter matches historical requests too —
                            // inactive types stay selectable here.
                            params: { include_inactive: 1 },
                            resolveEndpoint: (id) => `api/leave-types/${id}`,
                        },
                    },
                    {
                        key: 'status',
                        label: t('Status'),
                        options: [
                            { label: t('Pending'), value: 'pending' },
                            { label: t('Approved'), value: 'approved' },
                            { label: t('Rejected'), value: 'rejected' },
                            { label: t('Cancelled'), value: 'cancelled' },
                        ],
                    },
                ]}
                actions={
                    permissions.includes('leave.request') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">{t('New Request')}</Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete leave request?')}
                    message={t('Are you sure you want to delete this leave request?')}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
            {!!itemToCancel && (
                <DeleteConfirmation
                    isOpen={!!itemToCancel}
                    title={t('Cancel approved leave?')}
                    message={t('This reverses the approval: the days are returned to the employee\'s balance and any unpaid-leave deduction is removed from draft payslips.')}
                    onConfirm={handleConfirmCancel}
                    onCancel={() => setItemToCancel(null)}
                    loading={cancelling === itemToCancel?.id}
                />
            )}
            {!!rejecting && (
                <Modal
                    isOpen={!!rejecting}
                    onClose={closeReject}
                    title={t('Reject Leave Request')}
                    size="md"
                >
                    <div className="space-y-4">
                        <p className="text-sm text-gray-600 dark:text-slate-400">
                            {t('Rejecting leave request for')} <span className="font-medium">{rejecting.employee?.first_name} {rejecting.employee?.last_name}</span> ({rejecting.leave_type?.name})
                        </p>
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Rejection Reason (optional)')}</label>
                            <textarea
                                value={rejectionReason}
                                onChange={(e) => setRejectionReason(e.target.value)}
                                rows={3}
                                className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none"
                                placeholder={t('Reason for rejection...')}
                            />
                        </div>
                        <div className="flex justify-end gap-3">
                            <button type="button" onClick={closeReject} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                {t('Cancel')}
                            </button>
                            <button type="button" onClick={handleRejectSubmit} disabled={actionLoading} className="px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700 disabled:opacity-50 transition">
                                {actionLoading ? t('Rejecting...') : t('Reject')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </>
    );
}
