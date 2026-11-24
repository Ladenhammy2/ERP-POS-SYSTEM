import React, { useState } from 'react';
import DataTable from '../../components/shared/DataTable';
import DeleteConfirmation from '../../components/shared/DeleteConfirmation';
import Button from '../../components/shared/Button';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import { useT } from '../../components/shared';
import { Pencil, Trash2, Plus, Eye, AlertCircle, UserCheck, Undo2, RotateCcw } from 'lucide-react';

const statusStyles = {
    draft: 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300',
    plan_pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    plan_approved: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
    executing: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-300',
    execution_pending: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300',
    completed: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    rejected: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
};

const statusLabels = {
    draft: 'Draft',
    plan_pending: 'Pending Review',
    plan_approved: 'Plan Approved — Execute',
    executing: 'Executing',
    execution_pending: 'Execution Submitted',
    completed: 'Completed',
    rejected: 'Rejected',
};

export default function MyWeeklyPlanTable({ plans, onNew, onEdit, onExecute, onView, onDelete, onWithdrawSubmission, onWithdrawExecution, loading }) {
    const t = useT();
    const { formatDateWithDay } = useDateFormatter();
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);

    const requestDelete = (item) => setItemToDelete(item);

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const closeConfirm = () => setItemToDelete(null);

    const rowActions = [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onView?.(row),
        },
        {
            label: t('Edit Plan'),
            icon: Pencil,
            show: (row) => ['draft', 'rejected'].includes(row.status) && !row.is_assigned,
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Execute'),
            icon: Pencil,
            variant: 'info',
            show: (row) => ['plan_approved', 'executing'].includes(row.status),
            onClick: (row) => onExecute?.(row),
        },
        {
            label: t('Withdraw Submission'),
            icon: Undo2,
            variant: 'info',
            show: (row) => row.status === 'plan_pending',
            onClick: (row) => onWithdrawSubmission?.(row),
        },
        {
            label: t('Withdraw Execution'),
            icon: Undo2,
            variant: 'info',
            show: (row) => row.status === 'execution_pending',
            onClick: (row) => onWithdrawExecution?.(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: (row) => ['draft', 'plan_pending', 'rejected', 'plan_approved', 'executing'].includes(row.status) && !row.is_assigned,
            disabled: (row) => deleting === row.id,
            onClick: (row) => requestDelete(row),
        },
    ];

    const columns = [
        {
            key: 'title',
            label: t('Title'),
            sortable: true,
            isTitle: true,
            render: (row) => (
                <div className="flex items-center gap-2">
                    {row.is_assigned && (
                        <span className="inline-flex items-center gap-1 text-xs text-indigo-600 dark:text-indigo-400" title={t('Assigned by admin')}>
                            <UserCheck className="w-3.5 h-3.5" />
                        </span>
                    )}
                    {row.title || <span className="text-gray-400">{t('Untitled')}</span>}
                </div>
            ),
        },
        {
            key: 'week_start_date',
            label: t('Week Start'),
            sortable: true,
            render: (row) => formatDateWithDay(row.week_start_date) || row.week_start_date,
        },
        {
            key: 'week_end_date',
            label: t('Week End'),
            sortable: true,
            render: (row) => formatDateWithDay(row.week_end_date) || row.week_end_date,
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${statusStyles[row.status] || statusStyles.draft}`}>
                    {t(statusLabels[row.status] || row.status)}
                </span>
            ),
        },
        {
            key: 'rejection',
            label: t('Rejection'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => {
                const reason = row.plan_rejection_reason || row.execution_rejection_reason;
                if (!reason) return <span className="text-gray-400">—</span>;
                return (
                    <span className="inline-flex items-center gap-1 text-xs text-red-600 dark:text-red-400" title={reason}>
                        <AlertCircle className="w-3.5 h-3.5" />
                        <span className="max-w-[200px] truncate">{reason}</span>
                    </span>
                );
            },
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
                title={t('My Weekly Plans')}
                columns={columns}
                data={plans}
                loading={loading}
                exportFilename="my-weekly-plans"
                emptyMessage="You haven't created any weekly plans yet."
                actions={
                    <Button onClick={onNew} icon={Plus} variant="primary">{t('New Weekly Plan')}</Button>
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete weekly plan?')}
                    message={t('Are you sure you want to delete this weekly plan{status}? This action cannot be undone.', { status: itemToDelete?.status && itemToDelete.status !== 'draft' ? ` (${t(itemToDelete.status.replace('_', ' '))})` : '' })}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
