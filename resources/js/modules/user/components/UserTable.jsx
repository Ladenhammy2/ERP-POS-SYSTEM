import React, { useState } from 'react';
import DataTable from '../../../components/shared/DataTable';
import DeleteConfirmation from '../../../components/shared/DeleteConfirmation';
import Button from '../../../components/shared/Button';
import { useDateFormatter } from '../../../components/shared/useDateFormatter';
import { useT } from '../../../components/shared/LocaleProvider';
import { Pencil, Trash2, Plus, ShieldCheck, ShieldX, Unlock } from 'lucide-react';

export default function UserTable({ tableProps, onEdit, onDelete, onAdd, onApproveRole, onRejectRole, onUnlock, permissions = [] }) {
    const { formatDateTime } = useDateFormatter();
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
        { key: 'email', label: t('Email'), sortable: true },
        { key: 'phone', label: t('Phone'), sortable: false },
        {
            key: 'department',
            label: t('Department'),
            sortable: true,
            render: (row) => row.department?.name || '-',
        },
        {
            key: 'companies',
            label: t('Companies'),
            sortable: false,
            render: (row) => {
                const list = row.companies || [];
                if (list.length === 0) return '-';
                return (
                    <div className="flex flex-wrap gap-1">
                        {list.map((c) => (
                            <span key={c.id} className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                {c.name}
                            </span>
                        ))}
                    </div>
                );
            },
        },
        {
            key: 'branches',
            label: t('Branches'),
            sortable: false,
            render: (row) => {
                const list = row.branches || [];
                if (list.length === 0) return <span className="text-xs text-slate-400">{t('All / Company-level')}</span>;
                return (
                    <div className="flex flex-wrap gap-1">
                        {list.map((b) => (
                            <span key={b.id} className="inline-flex px-2 py-0.5 text-xs font-medium rounded-full bg-teal-100 text-teal-700 dark:bg-teal-900/30 dark:text-teal-400">
                                {b.name}
                            </span>
                        ))}
                    </div>
                );
            },
        },
        {
            key: 'role',
            label: t('Role'),
            sortable: true,
            render: (row) => (
                <div className="flex flex-col gap-1">
                    <span className={`inline-flex w-fit px-2 py-1 text-xs font-medium rounded-full ${
                        row.role === 'admin'
                            ? 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300'
                            : 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300'
                    }`}>
                        {row.role === '__pending__' ? t('awaiting approval') : row.role}
                    </span>
                    {row.pending_role && (
                        <span className="inline-flex w-fit px-2 py-0.5 text-[10px] font-medium rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">
                            {t('pending: {role}', { role: row.pending_role })}
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => {
                const locked = row.locked_until && new Date(row.locked_until) > new Date();
                return (
                    <div className="flex flex-col gap-1">
                        <span className={`inline-flex w-fit px-2 py-1 text-xs font-medium rounded-full ${
                            row.status === 'active'
                                ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                                : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'
                        }`}>
                            {t(row.status)}
                        </span>
                        {locked && (
                            <span className="inline-flex w-fit px-2 py-0.5 text-[10px] font-medium rounded-full bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300">
                                {t('locked until {date}', { date: formatDateTime(row.locked_until) })}
                            </span>
                        )}
                    </div>
                );
            },
        },
        {
            key: 'last_login_at',
            label: t('Last Login'),
            sortable: false,
            render: (row) => (
                <div className="text-xs">
                    {row.last_login_at ? (
                        <>
                            <div className="text-slate-700 dark:text-slate-300">{formatDateTime(row.last_login_at)}</div>
                            {row.last_login_ip && <div className="text-slate-400 dark:text-slate-500">{row.last_login_ip}</div>}
                        </>
                    ) : (
                        <span className="text-slate-400 dark:text-slate-500">{t('Never')}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            render: (row) => {
                const isAdmin = row.email === 'admin@pay.com';
                const isLocked = row.locked_until && new Date(row.locked_until) > new Date();
                return isAdmin ? (
                    <span className="text-xs text-slate-400 dark:text-slate-500">{t('Protected')}</span>
                ) : (
                    <DataTable.ActionMenu
                        actions={[
                            row.pending_role && permissions.includes('users.edit') && { label: t('Approve role: {role}', { role: row.pending_role }), icon: ShieldCheck, variant: 'indigo', onClick: () => onApproveRole?.(row) },
                            row.pending_role && permissions.includes('users.edit') && { label: t('Reject role: {role}', { role: row.pending_role }), icon: ShieldX, danger: true, onClick: () => onRejectRole?.(row) },
                            isLocked && permissions.includes('users.edit') && { label: t('Unlock account'), icon: Unlock, variant: 'indigo', onClick: () => onUnlock?.(row) },
                            permissions.includes('users.edit') && { label: t('Edit'), icon: Pencil, variant: 'indigo', onClick: () => onEdit?.(row) },
                            permissions.includes('users.delete') && { label: t('Delete'), icon: Trash2, danger: true, disabled: deleting === row.id, onClick: () => requestDelete(row) },
                        ]}
                    />
                );
            },
        },
    ];

    return (
        <>
            <DataTable
            title={t('Users')}
            columns={columns}
            {...tableProps}
            searchable
            exportable
            exportFilename="users"
            actions={
                permissions.includes('users.create') && (
                    <Button onClick={onAdd} icon={Plus} variant="primary">
                        {t('Add User')}
                    </Button>
                )
            }
        />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete {name}?', { name: itemToDelete.name })}
                    message={t('Are you sure you want to delete this user? This action cannot be undone.')}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
