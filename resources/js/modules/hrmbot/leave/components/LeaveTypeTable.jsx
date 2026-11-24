import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useT } from '../../../../components/shared';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function LeaveTypeTable({ table, onEdit, onDelete, onAdd, permissions = [] }) {
    const t = useT();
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
            label: t('Edit'),
            icon: Pencil,
            show: permissions.includes('leave.edit'),
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: (row) => permissions.includes('leave.delete') && !(row.leave_requests_count > 0),
            disabled: (row) => deleting === row.id,
            onClick: (row) => requestDelete(row),
        },
    ];

    const columns = [
        { key: 'name', label: t('Name'), sortable: true },
        { key: 'code', label: t('Code'), sortable: true },
        {
            key: 'default_days',
            label: t('Default Days'),
            sortable: true,
            render: (row) => (
                <span className="text-sm font-medium text-gray-700 dark:text-slate-300">
                    {parseFloat(row.default_days || 0).toFixed(1)}
                </span>
            ),
        },
        {
            key: 'is_paid',
            label: t('Paid'),
            sortable: false,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.is_paid
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                        : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                }`}>
                    {row.is_paid ? t('Yes') : t('No')}
                </span>
            ),
        },
        {
            key: 'is_carry_forward',
            label: t('Carry Forward'),
            sortable: false,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.is_carry_forward
                        ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'
                        : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                }`}>
                    {row.is_carry_forward ? t('Yes') : t('No')}
                </span>
            ),
        },
        {
            key: 'leave_requests_count',
            label: t('Requests'),
            sortable: true,
            render: (row) => (
                <span className="text-sm text-gray-600 dark:text-slate-400">
                    {row.leave_requests_count ?? 0}
                </span>
            ),
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.status === 'active'
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                        : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'
                }`}>
                    {t(row.status)}
                </span>
            ),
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
                title={t('Leave Types')}
                columns={columns}
                {...table.tableProps}
                searchable={true}
                exportFilename="leave-types"
                filters={[
                    {
                        key: 'status',
                        label: t('Status'),
                        options: [
                            { label: t('Active'), value: 'active' },
                            { label: t('Inactive'), value: 'inactive' },
                        ],
                    },
                    {
                        key: 'is_paid',
                        label: t('Paid'),
                        options: [
                            { label: t('Paid'), value: '1' },
                            { label: t('Unpaid'), value: '0' },
                        ],
                    },
                    {
                        key: 'is_carry_forward',
                        label: t('Carry Forward'),
                        options: [
                            { label: t('Allowed'), value: '1' },
                            { label: t('Not Allowed'), value: '0' },
                        ],
                    },
                ]}
                actions={
                    permissions.includes('leave.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">{t('Add Leave Type')}</Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete {name}?', { name: itemToDelete.name })}
                    message={t('Are you sure you want to delete this leave type? Related balances will also be removed.')}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
