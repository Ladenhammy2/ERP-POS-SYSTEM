import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useT } from '../../../../components/shared';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function PayrollPeriodTable({ table, onEdit, onDelete, onAdd, permissions = [] }) {
    const t = useT();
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
        { key: 'name', label: t('Name'), sortable: true },
        { key: 'start_date', label: t('Start Date'), sortable: true },
        { key: 'end_date', label: t('End Date'), sortable: true },
        {
            key: 'payslips_count',
            label: t('Payslips'),
            sortable: false,
            render: (row) => row.payslips_count ?? 0,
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
            render: (row) => (
                <DataTable.ActionMenu
                    actions={[
                        permissions.includes('payroll_period.edit') && { label: t('Edit'), icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                        permissions.includes('payroll_period.delete') && { label: t('Close'), icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) },
                    ]}
                />
            ),
        },
    ];

    return (
        <>
            <DataTable
            title={t('Payroll Periods')}
            columns={columns}
            {...table.tableProps}
            searchable
            exportFilename="payroll-periods"
            filters={[
                { key: 'status', label: t('Status'), options: [{ label: t('Active'), value: 'active' }, { label: t('Inactive'), value: 'inactive' }] },
            ]}
            actions={
                permissions.includes('payroll_period.create') && (
                    <Button onClick={onAdd} icon={Plus} variant="primary">
                        {t('Add Payroll Period')}
                    </Button>
                )
            }
        />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Close {name}?', { name: itemToDelete.name })}
                    message="Closing hides the payroll period from pickers and lists. Any attached payslips stay linked and can still be viewed, printed, approved, paid, or cancelled. This cannot be undone from this page."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
