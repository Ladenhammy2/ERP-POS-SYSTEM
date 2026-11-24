import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useCurrencyFormatter, useT } from '../../../../components/shared';
import { Pencil, Trash2, Plus, Users } from 'lucide-react';

export default function AllowanceTable({ table, onEdit, onDelete, onAdd, onAssign, permissions = [] }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const t = useT();
    const { toFixed } = useCurrencyFormatter();

    const requestDelete = (item) => setItemToDelete(item);

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const closeConfirm = () => setItemToDelete(null);

    const rowActions = (row) => [
        {
            label: t('Assign to employees'),
            icon: Users,
            variant: 'teal',
            show: permissions.includes('allowance.assign'),
            onClick: () => onAssign?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            variant: 'indigo',
            show: permissions.includes('allowance.edit'),
            onClick: () => onEdit?.(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            variant: 'danger',
            show: permissions.includes('allowance.delete'),
            disabled: deleting === row.id,
            onClick: () => requestDelete(row),
        },
    ];

    const columns = [
        { key: 'name', label: t('Name'), sortable: true },
        { key: 'code', label: t('Code'), sortable: true },
        {
            key: 'type',
            label: t('Type'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.type === 'fixed'
                        ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'
                        : 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300'
                }`}>
                    {row.type === 'fixed' ? t('Fixed') : t('Percentage')}
                </span>
            ),
        },
        {
            key: 'amount',
            label: t('Value'),
            sortable: true,
            render: (row) => (
                <span className="text-sm font-medium text-gray-700 dark:text-slate-300">
                    {row.type === 'fixed'
                        ? `${toFixed(row.amount || 0)} ${row.currency_code}`
                        : `${toFixed(row.percentage || 0)}%`}
                </span>
            ),
        },
        {
            key: 'currency_code',
            label: t('Currency'),
            sortable: true,
        },
        {
            key: 'employee_allowances_count',
            label: t('Employees'),
            sortable: true,
            render: (row) => (
                <span className="text-sm text-gray-600 dark:text-slate-400">
                    {row.employee_allowances_count ?? 0}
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
                title={t('Allowance Types')}
                columns={columns}
                {...table.tableProps}
                searchable
                exportFilename="allowances"
                filters={[
                    { key: 'status', label: t('Status'), options: [{ label: t('Active'), value: 'active' }, { label: t('Inactive'), value: 'inactive' }] },
                    { key: 'type', label: t('Type'), options: [{ label: t('Fixed'), value: 'fixed' }, { label: t('Percentage'), value: 'percentage' }] },
                ]}
                actions={
                    permissions.includes('allowance.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            {t('Add Allowance')}
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete {name}?', { name: itemToDelete.name })}
                    message="Are you sure you want to delete this allowance? Employee assignments will also be removed."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
