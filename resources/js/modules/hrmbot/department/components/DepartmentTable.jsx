import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import { useT } from '../../../../components/shared';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { Pencil, Trash2, Plus } from 'lucide-react';

export default function DepartmentTable({ table, onEdit, onDelete, onAdd, permissions = [] }) {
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
        { key: 'code', label: t('Code'), sortable: true },
        { key: 'description', label: t('Description'), sortable: false },
        { key: 'head_of_department', label: t('Head'), sortable: true, render: (row) => row.head_of_department?.name || '—' },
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
                        permissions.includes('departments.edit') && { label: t('Edit'), icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                        permissions.includes('departments.delete') && { label: t('Delete'), icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) },
                    ]}
                />
            ),
        },
    ];

    return (
        <>
            <DataTable
            title={t('Departments')}
            columns={columns}
            {...table.tableProps}
            searchable={true}
            exportFilename="departments"
            filters={[
                {
                    key: 'status',
                    label: t('Status'),
                    options: [
                        { label: t('Active'), value: 'active' },
                        { label: t('Inactive'), value: 'inactive' },
                    ],
                },
            ]}
            actions={
                permissions.includes('departments.create') && (
                    <Button onClick={onAdd} icon={Plus} variant="primary">
                        {t('Add Department')}
                    </Button>
                )
            }
        />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete {name}?', { name: itemToDelete.name })}
                    message="Are you sure you want to delete this department? This action cannot be undone. Departments still assigned to employees or users cannot be deleted — deactivate instead to hide them from pickers."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
