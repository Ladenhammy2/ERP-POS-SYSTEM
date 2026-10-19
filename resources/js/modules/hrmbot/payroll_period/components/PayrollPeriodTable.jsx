import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function PayrollPeriodTable({ table, onEdit, onDelete, onAdd, permissions = [] }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);

    const requestDelete = (item) => {
        setItemToDelete(item);
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const closeConfirm = () => {
        setItemToDelete(null);
    };

    const columns = [
        { key: 'name', label: 'Name', sortable: true },
        { key: 'start_date', label: 'Start Date', sortable: true },
        { key: 'end_date', label: 'End Date', sortable: true },
        {
            key: 'payslips_count',
            label: 'Payslips',
            sortable: false,
            render: (row) => row.payslips_count ?? 0,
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
            render: (row) => (
                <DataTable.ActionMenu
                    actions={[
                        permissions.includes('payroll_period.edit') && { label: 'Edit', icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                        permissions.includes('payroll_period.delete') && { label: 'Close', icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) },
                    ]}
                />
            ),
        },
    ];

    return (
        <>
            <DataTable
            title="Payroll Periods"
            columns={columns}
            {...table.tableProps}
            searchable
            exportFilename="payroll-periods"
            filters={[
                { key: 'status', label: 'Status', options: [{ label: 'Active', value: 'active' }, { label: 'Inactive', value: 'inactive' }] },
            ]}
            actions={
                permissions.includes('payroll_period.create') && (
                    <Button onClick={onAdd} icon={Plus} variant="primary">
                        Add Payroll Period
                    </Button>
                )
            }
        />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={`Close ${itemToDelete.name}?`}
                    message="Closing hides the payroll period from pickers and lists. Any attached payslips stay linked and can still be viewed, printed, approved, paid, or cancelled. This cannot be undone from this page."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
