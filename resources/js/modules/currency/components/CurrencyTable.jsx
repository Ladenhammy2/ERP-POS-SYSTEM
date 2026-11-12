import React, { useState } from 'react';
import DataTable from '../../../components/shared/DataTable';
import DeleteConfirmation from '../../../components/shared/DeleteConfirmation';
import Button from '../../../components/shared/Button';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function CurrencyTable({ currencies, onAdd, onEdit, onDelete, loading, permissions = [], user = null }) {
    const [deleting, setDeleting] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);

    // Currencies are platform-wide reference data — the server rejects
    // writes from non-superadmins, so the UI hides the affordances too.
    const canManage = user?.is_superadmin === true;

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
        { key: 'code', label: 'Code', sortable: true },
        { key: 'name', label: 'Name', sortable: true },
        { key: 'symbol', label: 'Symbol', sortable: false },
        { key: 'country', label: 'Country / Region', sortable: true },
        {
            key: 'is_active',
            label: 'Status',
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.is_active
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                        : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'
                }`}>
                    {row.is_active ? 'Active' : 'Inactive'}
                </span>
            ),
        },
        ...(canManage ? [{
            key: 'actions',
            label: 'Actions',
            sortable: false,
            render: (row) => (
                <DataTable.ActionMenu
                    actions={[
                        { label: 'Edit', icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                        (row.references_count > 0
                            ? { label: `Delete — in use (${row.references_count})`, icon: Trash2, danger: true, disabled: true, onClick: () => {} }
                            : { label: 'Delete', icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) }),
                    ]}
                />
            ),
        }] : []),
    ];

    return (
        <>
            <DataTable
                title="Currencies"
                columns={columns}
                data={currencies}
                loading={loading}
                exportFilename="currencies"
                permissions={permissions}
                actions={
                    canManage && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            Add Currency
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={`Delete ${itemToDelete.name}?`}
                    message={`Are you sure you want to delete ${itemToDelete.name} (${itemToDelete.code})? This action cannot be undone.`}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
