import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { EMPLOYEE_FILTER, useT } from '../../../../components/shared';
import { Pencil, Trash2, Plus, Check, X, Eye, GitCompare, Send } from 'lucide-react';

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
    plan_pending: 'Plan Pending',
    plan_approved: 'Plan Approved',
    executing: 'Executing',
    execution_pending: 'Execution Pending',
    completed: 'Completed',
    rejected: 'Rejected',
};

function stripHtml(html) {
    if (!html) return '';
    if (typeof window === 'undefined') return String(html);
    const tmp = document.createElement('div');
    tmp.innerHTML = html;
    return (tmp.textContent || tmp.innerText || '').trim();
}

function getExecutionProgress(plan) {
    const days = plan.days || [];
    if (days.length === 0) return { completed: 0, total: 0, pct: 0 };
    // Per-visit granularity — each entry (visit) counts independently, so one
    // missing field on one visit only deducts that visit, not its whole day.
    const isEntryComplete = (entry) => !!(entry.actual_location && entry.actual_area && entry.actual_priority && stripHtml(entry.actual_description));
    const total = days.length;
    const completed = days.filter(isEntryComplete).length;
    return { completed, total, pct: total > 0 ? Math.round((completed / total) * 100) : 0 };
}

export default function WeeklyPlanTable({ table, onEdit, onDelete, onAdd, onView, onChanges, onApprovePlan, onRejectPlan, onApproveExecution, onRejectExecution, onSubmitReview, permissions = [], currentUserId = null }) {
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
            label: t('View Changes'),
            icon: GitCompare,
            variant: 'info',
            show: (row) => ['executing', 'execution_pending'].includes(row.status),
            onClick: (row) => onChanges?.(row),
        },
        {
            label: t('Submit for Approval'),
            icon: Send,
            variant: 'info',
            show: (row) => ['draft', 'rejected'].includes(row.status) && permissions.includes('weekly_plan.edit'),
            onClick: (row) => onSubmitReview?.(row),
        },
        {
            label: t('Approve Plan'),
            icon: Check,
            variant: 'success',
            // SoD — the creator can't decide on their own plan (server 403s too).
            show: (row) => row.status === 'plan_pending' && permissions.includes('weekly_plan.approve') && Number(row.created_by) !== Number(currentUserId),
            onClick: (row) => onApprovePlan?.(row),
        },
        {
            label: t('Reject Plan'),
            icon: X,
            danger: true,
            show: (row) => row.status === 'plan_pending' && permissions.includes('weekly_plan.approve') && Number(row.created_by) !== Number(currentUserId),
            onClick: (row) => onRejectPlan?.(row),
        },
        {
            label: t('Approve Execution'),
            icon: Check,
            variant: 'success',
            show: (row) => row.status === 'execution_pending' && permissions.includes('weekly_plan.approve'),
            onClick: (row) => onApproveExecution?.(row),
        },
        {
            label: t('Reject Execution'),
            icon: X,
            danger: true,
            show: (row) => row.status === 'execution_pending' && permissions.includes('weekly_plan.approve'),
            onClick: (row) => onRejectExecution?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            show: (row) => ['draft', 'rejected'].includes(row.status) && permissions.includes('weekly_plan.edit'),
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: (row) => row.status !== 'completed' && permissions.includes('weekly_plan.delete'),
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
            key: 'title',
            label: t('Title'),
            sortable: true,
            render: (row) => row.title || <span className="text-gray-400">—</span>,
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
            key: 'execution_progress',
            label: t('Execution'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => {
                if (!['executing', 'execution_pending', 'completed'].includes(row.status)) {
                    return <span className="text-gray-400 text-xs">—</span>;
                }
                const { completed, total, pct } = getExecutionProgress(row);
                return (
                    <div className="flex items-center gap-2 min-w-[100px]" title={t('{completed} of {total} visits fully logged', { completed, total })}>
                        <div className="flex-1 bg-gray-200 dark:bg-slate-700 rounded-full h-2 overflow-hidden">
                            <div
                                className={`h-full rounded-full transition-all ${pct === 100 ? 'bg-emerald-500' : 'bg-cyan-500'}`}
                                style={{ width: `${pct}%` }}
                            />
                        </div>
                        <span className="text-xs text-gray-500 dark:text-slate-400 whitespace-nowrap">{completed}/{total}</span>
                    </div>
                );
            },
        },
        {
            key: 'plan_approver',
            label: t('Plan Approver'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => row.plan_approver?.name || (row.plan_approved_at ? t('Approved') : '-'),
        },
        {
            key: 'execution_approver',
            label: t('Execution Approver'),
            sortable: false,
            hideOnMobile: true,
            render: (row) => row.execution_approver?.name || (row.execution_approved_at ? t('Approved') : '-'),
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
                title={t('Weekly Plans')}
                columns={columns}
                {...table.tableProps}
                searchable
                exportable
                exportFilename="weekly-plans"
                filters={[EMPLOYEE_FILTER]}
                actions={
                    permissions.includes('weekly_plan.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">{t('New Weekly Plan')}</Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete weekly plan?')}
                    message={t('Are you sure you want to delete this weekly plan for {name}?', { name: `${itemToDelete.employee?.first_name} ${itemToDelete.employee?.last_name}` })}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
