import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useCurrencyFormatter } from '../../../../components/shared';
import { Pencil, Trash2, Plus, Users } from 'lucide-react';

export default function DeductionTable({ table, onEdit, onDelete, onAdd, onAssign, permissions = [] }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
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
            label: 'Assign to employees',
            icon: Users,
            variant: 'teal',
            show: permissions.includes('deduction.assign'),
            onClick: () => onAssign?.(row),
        },
        {
            label: 'Edit',
            icon: Pencil,
            variant: 'indigo',
            show: permissions.includes('deduction.edit'),
            onClick: () => onEdit?.(row),
        },
        {
            label: 'Delete',
            icon: Trash2,
            variant: 'danger',
            show: permissions.includes('deduction.delete'),
            disabled: deleting === row.id,
            onClick: () => requestDelete(row),
        },
    ];

    const columns = [
        { key: 'name', label: 'Name', sortable: true },
        { key: 'code', label: 'Code', sortable: true },
        {
            key: 'type',
            label: 'Type',
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.type === 'fixed'
                        ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'
                        : 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300'
                }`}>
                    {row.type === 'fixed' ? 'Fixed' : 'Percentage'}
                </span>
            ),
        },
        {
            key: 'amount',
            label: 'Value',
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
            label: 'Currency',
            sortable: true,
        },
        {
            key: 'employee_deductions_count',
            label: 'Employees',
            sortable: true,
            render: (row) => (
                <span className="text-sm text-gray-600 dark:text-slate-400">
                    {row.employee_deductions_count ?? 0}
                </span>
            ),
        },
        {
            key: 'status',
            label: 'Status',
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.status === 'active'
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                        : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'
                }`}>
                    {row.status}
                </span>
            ),
        },
        {
            key: 'actions',
            label: 'Actions',
            sortable: false,
            render: (row) => <DataTable.ActionMenu actions={rowActions} row={row} />,
        },
    ];

    return (
        <>
            <DataTable
                title="Deduction Types"
                columns={columns}
                {...table.tableProps}
                searchable
                exportFilename="deductions"
                filters={[
                    { key: 'status', label: 'Status', options: [{ label: 'Active', value: 'active' }, { label: 'Inactive', value: 'inactive' }] },
                    { key: 'type', label: 'Type', options: [{ label: 'Fixed', value: 'fixed' }, { label: 'Percentage', value: 'percentage' }] },
                ]}
                actions={
                    permissions.includes('deduction.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            Add Deduction
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={`Delete ${itemToDelete.name}?`}
                    message="Are you sure you want to delete this deduction? Employee assignments will also be removed."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
