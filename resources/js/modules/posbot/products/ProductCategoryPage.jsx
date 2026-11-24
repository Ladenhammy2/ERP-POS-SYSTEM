import React, { useState } from 'react';
import axios from 'axios';
import { useToast, DeleteConfirmation, Button, DataTable, Modal, FormLabel, BRANCH_FILTER, AsyncSelect, useServerTable, useT } from '../../../components/shared';
import { Plus, Pencil, Trash2, FolderTree } from 'lucide-react';

const emptyForm = {
    parent_id: '',
    name: '',
    code: '',
    description: '',
    icon: '',
    color: '',
    is_active: true,
    sort_order: 0,
};

export default function ProductCategoryPage({ permissions = [] }) {
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const toast = useToast();
    const t = useT();

    const canCreate = permissions.includes('product_categories.create');
    const canEdit = permissions.includes('product_categories.edit');
    const canDelete = permissions.includes('product_categories.delete');

    const table = useServerTable('api/product-categories', {
        defaultSort: 'sort_order',
        defaultDir: 'asc',
    });

    const openCreate = () => {
        setEditing(null);
        setForm(emptyForm);
        setModalOpen(true);
    };

    const openEdit = (row) => {
        setEditing(row);
        setForm({
            parent_id: row.parent_id || '',
            name: row.name || '',
            code: row.code || '',
            description: row.description || '',
            icon: row.icon || '',
            color: row.color || '',
            is_active: row.is_active ?? true,
            sort_order: row.sort_order ?? 0,
        });
        setModalOpen(true);
    };

    const handleSave = async (e) => {
        e.preventDefault();
        if (!form.name.trim()) {
            toast.error(t('Name is required'));
            return;
        }
        setSaving(true);
        try {
            const payload = { ...form };
            if (!payload.parent_id) delete payload.parent_id;

            if (editing) {
                await axios.put(`api/product-categories/${editing.id}`, payload);
                toast.success(t('Category updated successfully'));
            } else {
                await axios.post('api/product-categories', payload);
                toast.success(t('Category created successfully'));
            }
            setModalOpen(false);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save category'));
        } finally {
            setSaving(false);
        }
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/product-categories/${itemToDelete.id}`);
            toast.success(t('Category deleted successfully'));
            setItemToDelete(null);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete category'));
        }
    };

    const columns = [
        {
            key: 'name',
            label: t('Name'),
            sortable: true,
            render: (row) => (
                <div className="flex items-center gap-2">
                    {row.color && (
                        <span
                            className="w-3 h-3 rounded-full flex-shrink-0"
                            style={{ backgroundColor: row.color }}
                        />
                    )}
                    <span className="font-medium text-slate-800 dark:text-white">{row.name}</span>
                    {row.icon && <span className="text-slate-400 text-sm">{row.icon}</span>}
                </div>
            ),
        },
        { key: 'code', label: t('Code'), sortable: true, render: (row) => row.code || '—' },
        { key: 'parent', label: t('Parent'), sortable: true, render: (row) => row.parent?.name || '—' },
        { key: 'description', label: t('Description'), sortable: true, render: (row) => row.description || '—' },
        { key: 'sort_order', label: t('Order'), sortable: true, render: (row) => row.sort_order ?? 0 },
        {
            key: 'is_active',
            label: t('Status'),
            sortable: true,
            render: (row) => (
                <span
                    className={`px-2 py-0.5 rounded-full text-xs font-medium ${
                        row.is_active
                            ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                            : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                    }`}
                >
                    {row.is_active ? t('Active') : t('Inactive')}
                </span>
            ),
        },
    ];

    const actions = [
        ...(canEdit ? [{ icon: Pencil, label: t('Edit'), onClick: openEdit }] : []),
        ...(canDelete ? [{ icon: Trash2, label: t('Delete'), onClick: (row) => setItemToDelete(row), danger: true }] : []),
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white flex items-center gap-2">
                        <FolderTree className="w-5 h-5" />
                        {t('Product Categories')}
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        {t('Manage product categories for your company and branches.')}
                    </p>
                </div>
                {canCreate && (
                    <Button onClick={openCreate} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        {t('Add Category')}
                    </Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                permissions={permissions}
                columns={columns}
                rowActions={actions}
                searchPlaceholder="Search categories..."
                exportFilename="product-categories"
                filters={[
                    BRANCH_FILTER,
                    {
                        key: 'is_active',
                        label: t('Status'),
                        options: [
                            { value: '1', label: t('Active') },
                            { value: '0', label: t('Inactive') },
                        ],
                        accessor: (row) => String(row.is_active ? 1 : 0),
                    },
                ]}
            />

            <Modal
                isOpen={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editing ? t('Edit Category') : t('Add Product Category')}
                size="2xl"
            >
                <form onSubmit={handleSave} className="space-y-6">
                    {/* Basic Info */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            {t('Basic Information')}
                        </h4>
                        <div className="space-y-5">
                            <div>
                                <FormLabel>Name *</FormLabel>
                                <input
                                    type="text"
                                    required
                                    value={form.name}
                                    onChange={(e) => setForm({ ...form, name: e.target.value })}
                                    className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    placeholder={t('e.g. Electronics')}
                                />
                            </div>
                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>{t('Code')}</FormLabel>
                                    <input
                                        type="text"
                                        value={form.code}
                                        onChange={(e) => setForm({ ...form, code: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. ELEC')}
                                    />
                                </div>
                                <div>
                                    <FormLabel>{t('Sort Order')}</FormLabel>
                                    <input
                                        type="number"
                                        min="0"
                                        value={form.sort_order}
                                        onChange={(e) => setForm({ ...form, sort_order: parseInt(e.target.value) || 0 })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    />
                                </div>
                            </div>
                            <div>
                                <FormLabel>{t('Description')}</FormLabel>
                                <textarea
                                    rows="3"
                                    value={form.description}
                                    onChange={(e) => setForm({ ...form, description: e.target.value })}
                                    className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    placeholder={t('Optional description for this category')}
                                />
                            </div>
                        </div>
                    </div>

                    {/* Hierarchy & Appearance */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            {t('Hierarchy & Appearance')}
                        </h4>
                        <div className="space-y-5">
                            <div>
                                <FormLabel>{t('Parent Category')}</FormLabel>
                                <div className="mt-2">
                                    <AsyncSelect
                                        value={form.parent_id}
                                        onChange={(val) => setForm({ ...form, parent_id: val })}
                                        endpoint="api/product-categories/search"
                                        resolveEndpoint={(id) => `api/product-categories/${id}/lookup`}
                                        valueKey="id"
                                        itemLabel={(c) => c.name || `#${c.id}`}
                                        itemSublabel={(c) => c.code || null}
                                        placeholder={t('None (Top-level)')}
                                        searchParams={editing ? { exclude_id: editing.id } : {}}
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>{t('Icon (emoji or name)')}</FormLabel>
                                    <input
                                        type="text"
                                        value={form.icon}
                                        onChange={(e) => setForm({ ...form, icon: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. 📱 or laptop')}
                                    />
                                </div>
                                <div>
                                    <FormLabel>{t('Color')}</FormLabel>
                                    <div className="flex items-center gap-3 mt-2">
                                        <input
                                            type="color"
                                            value={form.color || '#6366f1'}
                                            onChange={(e) => setForm({ ...form, color: e.target.value })}
                                            className="w-12 h-10 rounded-lg border border-slate-200 dark:border-slate-700 cursor-pointer flex-shrink-0"
                                        />
                                        <input
                                            type="text"
                                            value={form.color}
                                            onChange={(e) => setForm({ ...form, color: e.target.value })}
                                            className="flex-1 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                            placeholder="#6366f1"
                                        />
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Status */}
                    <div className="flex items-center gap-3 pt-1">
                        <input
                            type="checkbox"
                            id="cat_active"
                            checked={form.is_active}
                            onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                            className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <label htmlFor="cat_active" className="text-sm text-slate-700 dark:text-slate-300">
                            {t('Active')}
                        </label>
                    </div>

                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                        <Button type="button" variant="danger_outline" onClick={() => setModalOpen(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? t('Saving...') : editing ? t('Update Category') : t('Create Category')}
                        </Button>
                    </div>
                </form>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                title={t('Delete Product Category')}
                message={t('Are you sure you want to delete "{name}"? This action cannot be undone.', { name: itemToDelete?.name })}
                onConfirm={handleConfirmDelete}
                onCancel={() => setItemToDelete(null)}
            />
        </div>
    );
}
