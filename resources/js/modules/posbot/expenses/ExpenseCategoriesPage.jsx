import React, { useState } from 'react';
import axios from 'axios';
import {
    useToast, useT, DataTable, Button, Modal, FormLabel, DeleteConfirmation,
    AsyncSelect, BRANCH_FILTER, useServerTable,
} from '../../../components/shared';
import {
    Plus, Pencil, Trash2, Tag, ArrowLeft,
} from 'lucide-react';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500';

export default function ExpenseCategoriesPage({ onBack, embedded = false, permissions = [] }) {
    const [showModal, setShowModal] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState({ name: '', code: '', parent_id: '', description: '', status: 'active' });
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const toast = useToast();
    const t = useT();

    const canCreate = permissions.includes('expense.manage_categories');
    const canEdit = permissions.includes('expense.manage_categories');
    const canDelete = permissions.includes('expense.manage_categories');

    const table = useServerTable('api/expense-categories', {
        defaultSort: 'name',
        defaultDir: 'asc',
    });

    const handleOpenCreate = () => {
        setEditing(null);
        setForm({ name: '', code: '', parent_id: '', description: '', status: 'active' });
        setShowModal(true);
    };

    const handleOpenEdit = (category) => {
        setEditing(category);
        setForm({
            name: category.name || '',
            code: category.code || '',
            parent_id: category.parent_id ? String(category.parent_id) : '',
            description: category.description || '',
            status: category.status || 'active',
        });
        setShowModal(true);
    };

    const handleSave = async () => {
        if (!form.name) {
            toast.error(t('Category name is required'));
            return;
        }
        setSaving(true);
        try {
            const payload = {
                name: form.name,
                code: form.code || null,
                parent_id: form.parent_id || null,
                description: form.description || null,
                status: form.status,
            };
            if (editing) {
                await axios.put(`api/expense-categories/${editing.id}`, payload);
                toast.success(t('Category updated'));
            } else {
                await axios.post('api/expense-categories', payload);
                toast.success(t('Category created'));
            }
            setShowModal(false);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save category'));
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/expense-categories/${itemToDelete.id}`);
            toast.success(t('Category deleted'));
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete category'));
            setItemToDelete(null);
        }
    };

    const columns = [
        {
            key: 'name',
            label: t('Category Name'),
            sortable: true,
            render: (row) => <span className="font-medium text-slate-700 dark:text-slate-200">{row.name}</span>,
        },
        {
            key: 'code',
            label: t('Code'),
            sortable: true,
            render: (row) => <span className="text-slate-500">{row.code || '—'}</span>,
        },
        {
            key: 'parent',
            label: t('Parent'),
            sortable: true,
            render: (row) => <span className="text-slate-500">{row.parent?.name || '—'}</span>,
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => (
                <span className={`inline-flex px-2 py-1 rounded-full text-xs font-medium ${
                    row.status === 'active'
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                        : 'bg-slate-100 text-slate-600 dark:bg-slate-700/30 dark:text-slate-400'
                }`}>
                    {row.status === 'active' ? t('Active') : t('Inactive')}
                </span>
            ),
        },
    ];

    const rowActions = [
        { label: t('Edit'), icon: Pencil, show: () => canEdit, onClick: (row) => handleOpenEdit(row) },
        { label: t('Delete'), icon: Trash2, show: () => canDelete, onClick: (row) => setItemToDelete(row) },
    ];

    return (
        <div className="space-y-4">
            {!embedded && (
                <div className="flex items-center justify-between">
                    <div className="flex items-center gap-3">
                        <button
                            onClick={onBack}
                            className="p-2 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                        >
                            <ArrowLeft className="w-5 h-5 text-slate-500" />
                        </button>
                        <h2 className="text-lg font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                            <Tag className="w-5 h-5 text-indigo-500" />
                            {t('Expense Categories')}
                        </h2>
                    </div>
                    {canCreate && (
                        <Button variant="primary" size="sm" onClick={handleOpenCreate} icon={Plus}>
                            {t('New Category')}
                        </Button>
                    )}
                </div>
            )}
            {embedded && canCreate && (
                <div className="flex justify-end">
                    <Button variant="primary" size="sm" onClick={handleOpenCreate} icon={Plus}>
                        {t('New Category')}
                    </Button>
                </div>
            )}

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={rowActions}
                searchPlaceholder={t('Search categories...')}
                exportFilename="expense-categories"
                permissions={permissions}
                filters={[
                    BRANCH_FILTER,
                    {
                        key: 'parent_id',
                        label: t('Parent'),
                        asyncOptions: {
                            endpoint: 'api/expense-categories/search',
                            resolveEndpoint: (id) => `api/expense-categories/${id}/lookup`,
                            valueKey: 'id',
                            labelKey: 'name',
                            serverSearch: true,
                        },
                    },
                    {
                        key: 'status',
                        label: t('Status'),
                        options: [
                            { value: 'active', label: t('Active') },
                            { value: 'inactive', label: t('Inactive') },
                        ],
                    },
                ]}
            />

            {/* Create/Edit Modal */}
            <Modal
                isOpen={showModal}
                onClose={() => setShowModal(false)}
                title={editing ? t('Edit Category') : t('New Category')}
                size="md"
            >
                <div className="space-y-4">
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <FormLabel required>{t('Category Name')}</FormLabel>
                            <input
                                className={inputCls}
                                value={form.name}
                                onChange={(e) => setForm({ ...form, name: e.target.value })}
                                placeholder={t('e.g. Electricity')}
                            />
                        </div>
                        <div>
                            <FormLabel>{t('Code')}</FormLabel>
                            <input
                                className={inputCls}
                                value={form.code}
                                onChange={(e) => setForm({ ...form, code: e.target.value })}
                                placeholder={t('e.g. ELEC')}
                            />
                        </div>
                        <div>
                            <FormLabel>{t('Parent Category')}</FormLabel>
                            <AsyncSelect
                                endpoint="api/expense-categories/search"
                                resolveEndpoint={(id) => `api/expense-categories/${id}/lookup`}
                                value={form.parent_id}
                                onChange={(val) => setForm({ ...form, parent_id: val || '' })}
                                valueKey="id"
                                itemLabel={(cat) => cat.name || `#${cat.id}`}
                                itemSublabel={(cat) => cat.code || null}
                                searchParams={editing ? { exclude_id: editing.id } : {}}
                                placeholder={t('— None —')}
                            />
                        </div>
                        <div>
                            <FormLabel>{t('Status')}</FormLabel>
                            <select
                                className={inputCls}
                                value={form.status}
                                onChange={(e) => setForm({ ...form, status: e.target.value })}
                            >
                                <option value="active">{t('Active')}</option>
                                <option value="inactive">{t('Inactive')}</option>
                            </select>
                        </div>
                        <div className="md:col-span-2">
                            <FormLabel>{t('Description')}</FormLabel>
                            <textarea
                                className={inputCls}
                                rows={2}
                                value={form.description}
                                onChange={(e) => setForm({ ...form, description: e.target.value })}
                                placeholder={t('Optional description...')}
                            />
                        </div>
                    </div>
                    <div className="flex justify-end gap-2">
                        <Button variant="danger_outline" size="sm" onClick={() => setShowModal(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button variant="primary" size="sm" onClick={handleSave} disabled={saving}>
                            {saving ? t('Saving...') : editing ? t('Update Category') : t('Create Category')}
                        </Button>
                    </div>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                title={t('Delete Category')}
                message={t('Are you sure you want to delete "{name}"?', { name: itemToDelete?.name })}
                onConfirm={handleDelete}
                onCancel={() => setItemToDelete(null)}
            />
        </div>
    );
}
