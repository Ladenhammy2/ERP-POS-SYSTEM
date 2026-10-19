import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function LeaveTypeTable({ table, onEdit, onDelete, onAdd, permissions = [] }) {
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
            label: 'Edit',
            icon: Pencil,
            show: permissions.includes('leave.edit'),
            onClick: (row) => onEdit?.(row),
        },
        {
            label: 'Delete',
            icon: Trash2,
            danger: true,
            show: (row) => permissions.includes('leave.delete') && !(row.leave_requests_count > 0),
            disabled: (row) => deleting === row.id,
            onClick: (row) => requestDelete(row),
        },
    ];

    const columns = [
        { key: 'name', label: 'Name', sortable: true },
        { key: 'code', label: 'Code', sortable: true },
        {
            key: 'default_days',
            label: 'Default Days',
            sortable: true,
            render: (row) => (
                <span className="text-sm font-medium text-gray-700 dark:text-slate-300">
                    {parseFloat(row.default_days || 0).toFixed(1)}
                </span>
            ),
        },
        {
            key: 'is_paid',
            label: 'Paid',
            sortable: false,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.is_paid
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                        : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                }`}>
                    {row.is_paid ? 'Yes' : 'No'}
                </span>
            ),
        },
        {
            key: 'is_carry_forward',
            label: 'Carry Forward',
            sortable: false,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.is_carry_forward
                        ? 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'
                        : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                }`}>
                    {row.is_carry_forward ? 'Yes' : 'No'}
                </span>
            ),
        },
        {
            key: 'leave_requests_count',
            label: 'Requests',
            sortable: true,
            render: (row) => (
                <span className="text-sm text-gray-600 dark:text-slate-400">
                    {row.leave_requests_count ?? 0}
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
                title="Leave Types"
                columns={columns}
                {...table.tableProps}
                searchable={true}
                exportFilename="leave-types"
                filters={[
                    {
                        key: 'status',
                        label: 'Status',
                        options: [
                            { label: 'Active', value: 'active' },
                            { label: 'Inactive', value: 'inactive' },
                        ],
                    },
                    {
                        key: 'is_paid',
                        label: 'Paid',
                        options: [
                            { label: 'Paid', value: '1' },
                            { label: 'Unpaid', value: '0' },
                        ],
                    },
                    {
                        key: 'is_carry_forward',
                        label: 'Carry Forward',
                        options: [
                            { label: 'Allowed', value: '1' },
                            { label: 'Not Allowed', value: '0' },
                        ],
                    },
                ]}
                actions={
                    permissions.includes('leave.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">Add Leave Type</Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={`Delete ${itemToDelete.name}?`}
                    message="Are you sure you want to delete this leave type? Related balances will also be removed."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
