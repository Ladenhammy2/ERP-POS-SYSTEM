import React, { useState } from 'react';
import axios from 'axios';
import { useToast, Button, DataTable, useServerTable, useT } from '../../../components/shared';
import { Plus, Pencil, Trash2, GitBranch, AlertTriangle } from 'lucide-react';

export default function BranchesPage({ onAdd, onEdit, user, permissions = [] }) {
    const [itemToDelete, setItemToDelete] = useState(null);
    const [confirmName, setConfirmName] = useState('');
    const [deleting, setDeleting] = useState(false);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/branches', { defaultSort: 'name', defaultDir: 'asc' });

    // Nav lets view/create/edit holders in — gate each control on the verb
    // the server actually requires (manage implies all three).
    const canCreate = user?.is_superadmin || permissions.includes('branches.create') || permissions.includes('branches.manage');
    const canEdit = user?.is_superadmin || permissions.includes('branches.edit') || permissions.includes('branches.manage');
    const canDelete = user?.is_superadmin || permissions.includes('branches.delete') || permissions.includes('branches.manage');

    const openDelete = (row) => {
        setItemToDelete(row);
        setConfirmName('');
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete || confirmName !== itemToDelete.name) return;
        setDeleting(true);
        try {
            await axios.delete(`api/branches/${itemToDelete.id}`);
            toast.success(t('Branch deleted successfully'));
            setItemToDelete(null);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete branch'));
        } finally {
            setDeleting(false);
        }
    };

    const columns = [
        { key: 'name', label: t('Name'), render: (row) => (
            <div className="flex items-center gap-2">
                <span className="font-medium">{row.name}</span>
                {row.is_head_office && (
                    <span className="px-1.5 py-0.5 rounded-full text-[10px] font-semibold bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300">
                        {t('Head Office')}
                    </span>
                )}
            </div>
        )},
        { key: 'code', label: t('Code'), render: (row) => row.code || '—' },
        { key: 'email', label: t('Email'), render: (row) => row.email || '—' },
        { key: 'phone', label: t('Phone'), render: (row) => row.phone || '—' },
        { key: 'city', label: t('City'), render: (row) => row.city || '—' },
        { key: 'is_active', label: t('Status'), render: (row) => (
            <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${row.is_active ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400' : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'}`}>
                {row.is_active ? t('Active') : t('Inactive')}
            </span>
        )},
    ];

    const actions = [
        { icon: Pencil, label: t('Edit'), onClick: (row) => onEdit?.(row), show: canEdit },
        {
            icon: Trash2,
            label: (row) => (row.is_current ? t('Current branch') : t('Delete')),
            onClick: (row) => openDelete(row),
            danger: true,
            // Deleting your own session scope leaves the picker pointing at
            // a dead branch until EnforceUserScope repairs it — make them
            // switch first. The server allows it; the affordance doesn't.
            show: canDelete,
            disabled: (row) => row.is_current,
        },
    ];

    // Split the consequence into what moves and what dies — the reference
    // counts ship on every index row.
    const refs = itemToDelete?.references || {};
    const relocated = [
        ['employees', 'employees'],
        ['departments', 'departments'],
        ['customers', 'customers'],
        ['suppliers', 'suppliers'],
        ['sales', 'sales'],
        ['purchases', 'purchase orders'],
        ['payslips', 'payslips'],
        ['stock', 'stock rows'],
    ].filter(([key]) => refs[key] > 0);
    const destroyed = [
        ['transfers', 'stock transfers'],
        ['grants', 'user branch grants'],
    ].filter(([key]) => refs[key] > 0);
    const fmt = (list) => list.map(([key, label]) => `${refs[key]} ${t(label)}`).join(', ');

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <GitBranch className="w-5 h-5" />
                        {t('Branches')}
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">{t('Manage branches for your company.')}</p>
                </div>
                {canCreate && (
                    <Button onClick={() => onAdd?.()} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        {t('Add Branch')}
                    </Button>
                )}
            </div>

            <DataTable
                columns={columns}
                {...table.tableProps}
                rowActions={actions}
                searchable
                exportable
                exportFilename="branches"
                permissions={permissions}
                filters={[
                    {
                        key: 'is_active',
                        label: t('Status'),
                        options: [
                            { value: '1', label: t('Active') },
                            { value: '0', label: t('Inactive') },
                        ],
                    },
                ]}
            />

            {itemToDelete && (
                <div className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50">
                    <div className="bg-white dark:bg-slate-900 rounded-xl shadow-xl w-full max-w-md p-6 border border-gray-200 dark:border-slate-800">
                        <div className="flex items-start gap-4">
                            <div className="p-2 bg-red-100 dark:bg-red-900/30 rounded-full text-red-600 dark:text-red-400">
                                <AlertTriangle className="w-6 h-6" />
                            </div>
                            <div className="flex-1">
                                <h3 className="text-lg font-semibold text-gray-900 dark:text-white">{t('Delete Branch')}</h3>
                                <p className="text-sm text-gray-500 dark:text-slate-400 mt-2">
                                    {t('Deleting "{name}" keeps its records but relocates them to company level — branch-restricted users lose sight of them.', { name: itemToDelete.name })}
                                </p>
                                {relocated.length > 0 && (
                                    <p className="text-xs text-amber-600 dark:text-amber-400 mt-2">
                                        {t('Moved to company level: {list}.', { list: fmt(relocated) })}
                                    </p>
                                )}
                                {destroyed.length > 0 && (
                                    <p className="text-xs text-red-600 dark:text-red-400 mt-2">
                                        {t('Permanently deleted: {list}.', { list: fmt(destroyed) })}
                                    </p>
                                )}
                            </div>
                        </div>

                        <div className="mt-4">
                            <label className="block text-xs font-medium text-slate-500 dark:text-slate-400 mb-1">
                                {t('Type {name} to confirm', { name: itemToDelete.name })}
                            </label>
                            <input
                                type="text"
                                value={confirmName}
                                onChange={(e) => setConfirmName(e.target.value)}
                                className="w-full px-3 py-2 text-sm bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 border border-gray-300 dark:border-slate-700 rounded-lg focus:ring-2 focus:ring-red-500 focus:border-red-500 outline-none"
                                placeholder={itemToDelete.name}
                                autoFocus
                            />
                        </div>

                        <div className="flex justify-end gap-3 mt-6">
                            <button
                                type="button"
                                onClick={() => setItemToDelete(null)}
                                disabled={deleting}
                                className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 disabled:opacity-50 transition"
                            >
                                {t('Cancel')}
                            </button>
                            <button
                                type="button"
                                onClick={handleConfirmDelete}
                                disabled={deleting || confirmName !== itemToDelete.name}
                                className="px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700 disabled:opacity-50 transition"
                            >
                                {deleting ? t('Deleting...') : t('Delete Branch')}
                            </button>
                        </div>
                    </div>
                </div>
            )}
        </div>
    );
}
