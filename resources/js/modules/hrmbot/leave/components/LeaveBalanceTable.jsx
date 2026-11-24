import React, { useState } from 'react';
import axios from 'axios';
import { DataTable, BRANCH_FILTER, EMPLOYEE_FILTER } from '../../../../components/shared';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import Modal from '../../../../components/shared/Modal';
import { Pencil, Trash2, Plus, Users } from 'lucide-react';
import { useT } from '../../../../components/shared';

export default function LeaveBalanceTable({ table, onEdit, onDelete, onAdd, onBulkAllocated, permissions = [] }) {
    const t = useT();
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [showBulkModal, setShowBulkModal] = useState(false);
    const [bulkYear, setBulkYear] = useState(String(new Date().getFullYear()));
    const [bulkLoading, setBulkLoading] = useState(false);

    const requestDelete = (item) => setItemToDelete(item);

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const closeConfirm = () => setItemToDelete(null);

    const handleBulkAllocate = async () => {
        setBulkLoading(true);
        try {
            const res = await axios.post('api/leave-balances/bulk-allocate', { year: Number(bulkYear) });
            // Use toast via callback — the parent handles the toast
            onBulkAllocated?.(res.data);
            setShowBulkModal(false);
        } catch (err) {
            onBulkAllocated?.({ error: err.response?.data?.message || t('Bulk allocation failed') });
        } finally {
            setBulkLoading(false);
        }
    };

    const rowActions = [
        {
            label: t('Edit'),
            icon: Pencil,
            show: permissions.includes('leave.assign'),
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Remove'),
            icon: Trash2,
            danger: true,
            // Hidden when pending/approved requests rely on the balance —
            // the server 422s the same way as a backstop.
            show: (row) => permissions.includes('leave.assign') && !Number(row.live_requests_count),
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
            key: 'year',
            label: t('Year'),
            sortable: true,
        },
        {
            key: 'allocated_days',
            label: t('Allocated'),
            sortable: true,
            render: (row) => parseFloat(row.allocated_days || 0).toFixed(1),
        },
        {
            key: 'used_days',
            label: t('Used'),
            sortable: true,
            render: (row) => parseFloat(row.used_days || 0).toFixed(1),
        },
        {
            key: 'pending_days',
            label: t('Pending'),
            sortable: false,
            render: (row) => {
                const pending = parseFloat(row.pending_days || 0);
                const colorClass = pending > 0
                    ? 'text-amber-600 dark:text-amber-400'
                    : 'text-gray-500 dark:text-slate-400';
                return <span className={`font-medium ${colorClass}`}>{pending.toFixed(1)}</span>;
            },
        },
        {
            key: 'remaining_days',
            label: t('Remaining'),
            sortable: false,
            render: (row) => {
                const remaining = parseFloat(row.allocated_days || 0) - parseFloat(row.used_days || 0) + parseFloat(row.carried_forward_days || 0);
                const colorClass = remaining > 0
                    ? 'text-green-600 dark:text-green-400'
                    : remaining < 0
                    ? 'text-red-600 dark:text-red-400'
                    : 'text-gray-600 dark:text-slate-400';
                return <span className={`font-medium ${colorClass}`}>{remaining.toFixed(1)}</span>;
            },
        },
        {
            key: 'available_days',
            label: t('Available'),
            sortable: false,
            render: (row) => {
                const available = parseFloat(row.available_days ?? (row.remaining_days - (row.pending_days || 0)));
                const colorClass = available > 0
                    ? 'text-indigo-600 dark:text-indigo-400'
                    : available < 0
                    ? 'text-red-600 dark:text-red-400'
                    : 'text-gray-600 dark:text-slate-400';
                return <span className={`font-bold ${colorClass}`}>{available.toFixed(1)}</span>;
            },
        },
        {
            key: 'carried_forward_days',
            label: t('Carried Forward'),
            sortable: true,
            hideOnMobile: true,
            render: (row) => parseFloat(row.carried_forward_days || 0).toFixed(1),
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
                title={t('Leave Balances')}
                columns={columns}
                {...table.tableProps}
                searchable={true}
                exportFilename="leave-balances"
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
                            // The filter matches historical balances too —
                            // inactive types stay selectable here.
                            params: { include_inactive: 1 },
                            resolveEndpoint: (id) => `api/leave-types/${id}`,
                        },
                    },
                ]}
                actions={
                    permissions.includes('leave.assign') && (
                        <div className="flex items-center gap-2">
                            <Button onClick={() => setShowBulkModal(true)} icon={Users} variant="secondary">{t('Bulk Allocate')}</Button>
                            <Button onClick={onAdd} icon={Plus} variant="primary">{t('Allocate Balance')}</Button>
                        </div>
                    )
                }
            />

            {/* Bulk Allocate Modal */}
            {showBulkModal && (
                <Modal
                    isOpen={showBulkModal}
                    onClose={() => setShowBulkModal(false)}
                    title={t('Bulk Allocate Leave Balances')}
                    size="md"
                    footer={
                        <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3">
                            <Button variant="danger_outline" onClick={() => setShowBulkModal(false)}>{t('Cancel')}</Button>
                            <Button variant="primary" onClick={handleBulkAllocate} disabled={bulkLoading}>
                                {bulkLoading ? t('Allocating...') : t('Allocate')}
                            </Button>
                        </div>
                    }
                >
                    <div className="space-y-4">
                        <p className="text-sm text-gray-600 dark:text-slate-400">
                            {t('This will create leave balance records for all active employees using each leave type\'s default days. Existing balances for the selected year will be skipped (not overwritten).')}
                        </p>
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Year')}</label>
                            <input
                                type="number"
                                min="2000"
                                max="2100"
                                value={bulkYear}
                                onChange={(e) => setBulkYear(e.target.value)}
                                className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none"
                            />
                        </div>
                    </div>
                </Modal>
            )}
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={itemToDelete.employee ? t("Remove {name}'s balance?", { name: itemToDelete.employee.first_name + ' ' + itemToDelete.employee.last_name }) : t('Remove this balance?')}
                    message={t('Are you sure you want to remove this leave balance?')}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
