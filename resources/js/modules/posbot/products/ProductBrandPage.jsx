import React, { useState } from 'react';
import axios from 'axios';
import { useToast, DeleteConfirmation, Button, DataTable, Modal, FormLabel, BRANCH_FILTER, useServerTable, useT } from '../../../components/shared';
import { Plus, Pencil, Trash2, Tag, Globe } from 'lucide-react';

const emptyForm = {
    name: '',
    code: '',
    description: '',
    logo: '',
    website: '',
    country: '',
    is_active: true,
    sort_order: 0,
};

export default function ProductBrandPage({ permissions = [] }) {
    const [modalOpen, setModalOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(emptyForm);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const toast = useToast();
    const t = useT();

    const canCreate = permissions.includes('product_brands.create');
    const canEdit = permissions.includes('product_brands.edit');
    const canDelete = permissions.includes('product_brands.delete');

    const table = useServerTable('api/product-brands', {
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
            name: row.name || '',
            code: row.code || '',
            description: row.description || '',
            logo: row.logo || '',
            website: row.website || '',
            country: row.country || '',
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
            if (editing) {
                await axios.put(`api/product-brands/${editing.id}`, form);
                toast.success(t('Brand updated successfully'));
            } else {
                await axios.post('api/product-brands', form);
                toast.success(t('Brand created successfully'));
            }
            setModalOpen(false);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save brand'));
        } finally {
            setSaving(false);
        }
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/product-brands/${itemToDelete.id}`);
            toast.success(t('Brand deleted successfully'));
            setItemToDelete(null);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete brand'));
        }
    };

    const columns = [
        {
            key: 'name',
            label: t('Brand Name'),
            sortable: true,
            render: (row) => (
                <div className="flex items-center gap-3">
                    {row.logo ? (
                        <img
                            src={row.logo}
                            alt={row.name}
                            className="w-8 h-8 rounded-lg object-cover border border-slate-200 dark:border-slate-700"
                        />
                    ) : (
                        <div className="w-8 h-8 rounded-lg bg-slate-100 dark:bg-slate-800 flex items-center justify-center flex-shrink-0">
                            <Tag className="w-4 h-4 text-slate-500" />
                        </div>
                    )}
                    <span className="font-medium text-slate-800 dark:text-white">{row.name}</span>
                </div>
            ),
        },
        { key: 'code', label: t('Code'), sortable: true, render: (row) => row.code || '—' },
        { key: 'country', label: t('Country'), sortable: true, render: (row) => row.country || '—' },
        {
            key: 'website',
            label: t('Website'),
            sortable: true,
            render: (row) => {
                const url = String(row.website ?? '');
                // Only real web schemes become links — a stored
                // javascript:/data: URL must degrade to plain text.
                if (!/^https?:\/\//i.test(url)) {
                    return row.website || '—';
                }
                return (
                    <a
                        href={url}
                        target="_blank"
                        rel="noopener noreferrer"
                        className="text-indigo-500 hover:underline flex items-center gap-1"
                    >
                        <Globe className="w-3.5 h-3.5" />
                        {t('Visit')}
                    </a>
                );
            },
        },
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
                        <Tag className="w-5 h-5" />
                        {t('Product Brands')}
                    </h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        {t('Manage product brands for your company and branches.')}
                    </p>
                </div>
                {canCreate && (
                    <Button onClick={openCreate} variant="primary">
                        <Plus className="w-4 h-4 mr-1" />
                        {t('Add Brand')}
                    </Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={actions}
                searchPlaceholder="Search brands..."
                exportFilename="product-brands"
                permissions={permissions}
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

            {/* Create / Edit Modal */}
            <Modal
                isOpen={modalOpen}
                onClose={() => setModalOpen(false)}
                title={editing ? t('Edit Brand') : t('Add Product Brand')}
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
                                    placeholder={t('e.g. Samsung')}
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
                                        placeholder={t('e.g. SMSG')}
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
                                    placeholder={t('Optional description for this brand')}
                                />
                            </div>
                        </div>
                    </div>

                    {/* Contact & Origin */}
                    <div>
                        <h4 className="text-xs font-semibold uppercase tracking-wide text-slate-400 dark:text-slate-500 mb-4">
                            {t('Contact & Origin')}
                        </h4>
                        <div className="space-y-5">
                            <div className="grid grid-cols-2 gap-5">
                                <div>
                                    <FormLabel>{t('Country')}</FormLabel>
                                    <input
                                        type="text"
                                        value={form.country}
                                        onChange={(e) => setForm({ ...form, country: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('e.g. South Korea')}
                                    />
                                </div>
                                <div>
                                    <FormLabel>{t('Website')}</FormLabel>
                                    <input
                                        type="text"
                                        value={form.website}
                                        onChange={(e) => setForm({ ...form, website: e.target.value })}
                                        className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                        placeholder={t('https://example.com')}
                                    />
                                </div>
                            </div>
                            <div>
                                <FormLabel>{t('Logo URL')}</FormLabel>
                                <input
                                    type="text"
                                    value={form.logo}
                                    onChange={(e) => setForm({ ...form, logo: e.target.value })}
                                    className="w-full mt-2 px-4 py-2.5 rounded-lg border border-slate-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-700 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-indigo-500"
                                    placeholder={t('https://example.com/logo.png')}
                                />
                            </div>
                        </div>
                    </div>

                    {/* Status */}
                    <div className="flex items-center gap-3 pt-1">
                        <input
                            type="checkbox"
                            id="brand_active"
                            checked={form.is_active}
                            onChange={(e) => setForm({ ...form, is_active: e.target.checked })}
                            className="w-5 h-5 rounded border-slate-300 text-indigo-600 focus:ring-indigo-500"
                        />
                        <label htmlFor="brand_active" className="text-sm text-slate-700 dark:text-slate-300">
                            {t('Active')}
                        </label>
                    </div>

                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-4 border-t border-slate-100 dark:border-slate-800">
                        <Button type="button" variant="danger_outline" onClick={() => setModalOpen(false)}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? t('Saving...') : editing ? t('Update Brand') : t('Create Brand')}
                        </Button>
                    </div>
                </form>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                title={t('Delete Product Brand')}
                message={t('Are you sure you want to delete "{name}"? This action cannot be undone.', { name: itemToDelete?.name })}
                onConfirm={handleConfirmDelete}
                onCancel={() => setItemToDelete(null)}
            />
        </div>
    );
}
