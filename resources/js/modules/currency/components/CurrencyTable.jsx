import React, { useState } from 'react';
import DataTable from '../../../components/shared/DataTable';
import DeleteConfirmation from '../../../components/shared/DeleteConfirmation';
import Button from '../../../components/shared/Button';
import { Pencil, Trash2, Plus } from 'lucide-react';
import { useT } from '../../../components/shared';

export default function CurrencyTable({ currencies, onAdd, onEdit, onDelete, loading, permissions = [], user = null }) {
    const t = useT();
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
        { key: 'code', label: t('Code'), sortable: true },
        { key: 'name', label: t('Name'), sortable: true },
        { key: 'symbol', label: t('Symbol'), sortable: false },
        { key: 'country', label: t('Country / Region'), sortable: true },
        {
            key: 'is_active',
            label: t('Status'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 text-xs font-medium rounded-full ${
                    row.is_active
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                        : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'
                }`}>
                    {row.is_active ? t('Active') : t('Inactive')}
                </span>
            ),
        },
        ...(canManage ? [{
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            render: (row) => (
                <DataTable.ActionMenu
                    actions={[
                        { label: t('Edit'), icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                        (row.references_count > 0
                            ? { label: t('Delete — in use ({n})', { n: row.references_count }), icon: Trash2, danger: true, disabled: true, onClick: () => {} }
                            : { label: t('Delete'), icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) }),
                    ]}
                />
            ),
        }] : []),
    ];

    return (
        <>
            <DataTable
                title={t('Currencies')}
                columns={columns}
                data={currencies}
                loading={loading}
                exportFilename="currencies"
                permissions={permissions}
                actions={
                    canManage && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            {t('Add Currency')}
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete {name}?', { name: itemToDelete.name })}
                    message={t('Are you sure you want to delete {name} ({code})? This action cannot be undone.', { name: itemToDelete.name, code: itemToDelete.code })}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
