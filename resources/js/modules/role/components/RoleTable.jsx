import React, { useState } from 'react';
import DataTable from '../../../components/shared/DataTable';
import DeleteConfirmation from '../../../components/shared/DeleteConfirmation';
import Button from '../../../components/shared/Button';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function RoleTable({ roles, onEdit, onDelete, onAdd, loading, permissions = [] }) {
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
        { key: 'code', label: 'Code', sortable: true },
        {
            key: 'owner',
            label: 'Owner',
            sortable: false,
            render: (row) => {
                if (row.is_system) {
                    return (
                        <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300">
                            System
                        </span>
                    );
                }
                return row.company ? (
                    <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-400">
                        {row.company.name}
                    </span>
                ) : (
                    <span className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300">
                        Platform
                    </span>
                );
            },
        },
        { key: 'description', label: 'Description', sortable: false },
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
                row.is_writable === false ? (
                    <span className="text-xs text-slate-400 dark:text-slate-500">
                        {row.is_system ? 'System role' : 'Read-only'}
                    </span>
                ) : (
                    <DataTable.ActionMenu
                        actions={[
                            permissions.includes('roles.edit') && { label: 'Edit', icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                            permissions.includes('roles.delete') && { label: 'Delete', icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) },
                        ]}
                    />
                )
            ),
        },
    ];

    return (
        <>
            <DataTable
            title="Roles"
            columns={columns}
            data={roles}
            loading={loading}
            exportFilename="roles"
            permissions={permissions}
            actions={
                permissions.includes('roles.create') && (
                    <Button onClick={onAdd} icon={Plus} variant="primary">
                        Add Role
                    </Button>
                )
            }
        />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={`Delete ${itemToDelete.name}?`}
                    message="Are you sure you want to delete this role? This action cannot be undone."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
