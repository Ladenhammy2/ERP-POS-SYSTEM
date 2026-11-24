import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../components/shared/ToastProvider';
import { useLiveRefresh, useT } from '../../../components/shared';
import Modal from '../../../components/shared/Modal';
import DeleteConfirmation from '../../../components/shared/DeleteConfirmation';
import Button from '../../../components/shared/Button';
import {
    Plus, Trash2, Pencil, Search, ChevronDown, ChevronRight,
    Layers, Users, ShieldCheck,
} from 'lucide-react';

const STATUS_FILTERS = [
    { key: 'all', label: t('All') },
    { key: 'active', label: t('Active') },
    { key: 'inactive', label: t('Inactive') },
];

const formatModuleName = (module) =>
    module.replace(/_/g, ' ').replace(/\b\w/g, (c) => c.toUpperCase());

export default function PermissionListPage({ canManage = false }) {
    const [permissions, setPermissions] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [form, setForm] = useState({ name: '', code: '', description: '', status: 'active' });
    const [query, setQuery] = useState('');
    const [statusFilter, setStatusFilter] = useState('all');
    const [collapsed, setCollapsed] = useState(() => new Set());
    const toast = useToast();
    const t = useT();

    const fetchPermissions = useCallback(async ({ silent = false } = {}) => {
        try {
            const res = await axios.get('api/permissions');
            setPermissions(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load permissions'));
        }
    }, [toast]);

    const loadData = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        await fetchPermissions({ silent });
        if (!silent) setLoading(false);
    }, [fetchPermissions]);

    useEffect(() => { loadData(); }, [loadData]);
    useLiveRefresh(() => loadData({ silent: true }));

    const statusCounts = useMemo(() => {
        const counts = { all: permissions.length, active: 0, inactive: 0 };
        permissions.forEach((p) => {
            if (counts[p.status] !== undefined) counts[p.status] += 1;
        });
        return counts;
    }, [permissions]);

    const filtered = useMemo(() => {
        const q = query.trim().toLowerCase();
        return permissions.filter((p) => {
            if (statusFilter !== 'all' && p.status !== statusFilter) return false;
            if (!q) return true;
            return (p.name || '').toLowerCase().includes(q)
                || (p.code || '').toLowerCase().includes(q)
                || (p.description || '').toLowerCase().includes(q);
        });
    }, [permissions, query, statusFilter]);

    const grouped = useMemo(() => {
        const groups = {};
        filtered.forEach((p) => {
            const module = (p.code || '').split('.')[0] || 'other';
            if (!groups[module]) groups[module] = [];
            groups[module].push(p);
        });
        return Object.entries(groups).sort(([a], [b]) => a.localeCompare(b));
    }, [filtered]);

    const searching = query.trim().length > 0;
    const isCollapsed = (module) => !searching && collapsed.has(module);

    const toggleGroup = (module) => {
        setCollapsed((prev) => {
            const next = new Set(prev);
            if (next.has(module)) next.delete(module);
            else next.add(module);
            return next;
        });
    };

    const expandAll = () => setCollapsed(new Set());
    const collapseAll = () => setCollapsed(new Set(grouped.map(([module]) => module)));

    const handleAdd = () => {
        setEditing(null);
        setForm({ name: '', code: '', description: '', status: 'active' });
        setShowForm(true);
    };

    const handleEdit = (permission) => {
        setEditing(permission);
        setForm({
            name: permission.name || '',
            code: permission.code || '',
            description: permission.description || '',
            status: permission.status || 'active',
        });
        setShowForm(true);
    };

    const handleClose = () => {
        setShowForm(false);
        setEditing(null);
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        setSaving(true);
        try {
            if (editing) {
                // code is immutable — only presentation fields go up
                await axios.put(`api/permissions/${editing.id}`, {
                    name: form.name,
                    description: form.description,
                    status: form.status,
                });
                toast.success(t('Permission updated successfully'));
            } else {
                await axios.post('api/permissions', form);
                toast.success(t('Permission created successfully'));
            }
            setShowForm(false);
            setEditing(null);
            setForm({ name: '', code: '', description: '', status: 'active' });
            await fetchPermissions();
        } catch (err) {
            toast.error(err.response?.data?.message || editing ? t('Failed to update permission') : t('Failed to create permission'));
        } finally {
            setSaving(false);
        }
    };

    const requestDelete = (permission) => {
        setItemToDelete(permission);
    };

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`api/permissions/${itemToDelete.id}`);
            toast.success(t('Permission deleted successfully'));
            setItemToDelete(null);
            await fetchPermissions();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete permission'));
        }
    };

    const closeConfirm = () => {
        setItemToDelete(null);
    };

    return (
        <div className="space-y-5">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white">{t('Permission List')}</h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">
                        {t('Every capability the system can grant — grouped by module.')}
                    </p>
                </div>
                {canManage && (
                    <Button onClick={handleAdd} icon={Plus} variant="primary">
                        {t('Add Permission')}
                    </Button>
                )}
            </div>

            {/* Toolbar — search, status filter, expand/collapse */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-3 sm:p-4 space-y-3">
                <div className="flex flex-col sm:flex-row sm:items-center gap-3">
                    <div className="relative flex-1">
                        <Search className="absolute left-3 top-1/2 -translate-y-1/2 w-4 h-4 text-slate-400 dark:text-slate-500 pointer-events-none" />
                        <input
                            type="text"
                            value={query}
                            onChange={(e) => setQuery(e.target.value)}
                            placeholder={t('Search by name, code or description…')}
                            className="w-full pl-9 pr-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-800 dark:text-slate-200 placeholder-slate-400 dark:placeholder-slate-500 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none transition"
                        />
                    </div>
                    <div className="inline-flex items-center gap-1 p-1 rounded-lg bg-slate-100 dark:bg-slate-800 self-start">
                        {STATUS_FILTERS.map((f) => (
                            <button
                                key={f.key}
                                type="button"
                                onClick={() => setStatusFilter(f.key)}
                                className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-md text-xs font-medium transition ${
                                    statusFilter === f.key
                                        ? 'bg-white dark:bg-slate-900 text-indigo-600 dark:text-indigo-400 shadow-sm'
                                        : 'text-slate-500 dark:text-slate-400 hover:text-slate-700 dark:hover:text-slate-300'
                                }`}
                            >
                                {t(f.label)}
                                <span className={`px-1.5 py-0.5 rounded-full text-[10px] font-semibold ${
                                    statusFilter === f.key
                                        ? 'bg-indigo-100 text-indigo-600 dark:bg-indigo-900/40 dark:text-indigo-300'
                                        : 'bg-slate-200 text-slate-500 dark:bg-slate-700 dark:text-slate-400'
                                }`}>
                                    {statusCounts[f.key]}
                                </span>
                            </button>
                        ))}
                    </div>
                </div>
                <div className="flex items-center justify-between gap-2 text-xs text-slate-500 dark:text-slate-400">
                    <span>
                        <span className="font-medium text-slate-700 dark:text-slate-300">{filtered.length}</span>
                        {' '}{t('of {total} permissions in {count} module(s)', { total: permissions.length, count: grouped.length })}
                    </span>
                    <div className="flex items-center gap-3">
                        <button type="button" onClick={expandAll} className="font-medium text-indigo-600 dark:text-indigo-400 hover:underline">
                            {t('Expand all')}
                        </button>
                        <button type="button" onClick={collapseAll} className="font-medium text-slate-500 dark:text-slate-400 hover:underline">
                            {t('Collapse all')}
                        </button>
                    </div>
                </div>
            </div>

            {loading ? (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-10 text-center">
                    <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading permissions…')}</p>
                </div>
            ) : permissions.length === 0 ? (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-10 text-center">
                    <p className="text-slate-500 dark:text-slate-400 text-sm">{t('No permissions found.')}</p>
                </div>
            ) : grouped.length === 0 ? (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-dashed border-slate-300 dark:border-slate-700 p-10 text-center">
                    <div className="w-12 h-12 mx-auto rounded-full bg-slate-100 dark:bg-slate-800 flex items-center justify-center mb-3">
                        <Search className="w-6 h-6 text-slate-400 dark:text-slate-500" />
                    </div>
                    <p className="text-sm font-medium text-slate-700 dark:text-slate-300">{t('No permissions match your filters')}</p>
                    <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">{t('Try a different search term or status filter.')}</p>
                    <button
                        type="button"
                        onClick={() => { setQuery(''); setStatusFilter('all'); }}
                        className="mt-3 text-xs font-medium text-indigo-600 dark:text-indigo-400 hover:underline"
                    >
                        {t('Clear filters')}
                    </button>
                </div>
            ) : (
                <div className="space-y-3">
                    {grouped.map(([module, perms]) => (
                        <div
                            key={module}
                            className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 overflow-hidden"
                        >
                            <button
                                type="button"
                                onClick={() => toggleGroup(module)}
                                className="w-full flex items-center gap-3 px-4 py-3 text-left hover:bg-slate-50 dark:hover:bg-slate-800/50 transition"
                            >
                                {isCollapsed(module) ? (
                                    <ChevronRight className="w-4 h-4 text-slate-400 shrink-0" />
                                ) : (
                                    <ChevronDown className="w-4 h-4 text-slate-400 shrink-0" />
                                )}
                                <span className="w-8 h-8 rounded-lg bg-indigo-50 dark:bg-indigo-900/30 flex items-center justify-center shrink-0">
                                    <Layers className="w-4 h-4 text-indigo-500 dark:text-indigo-400" />
                                </span>
                                <span className="flex-1 min-w-0 text-sm font-semibold text-slate-800 dark:text-slate-200 truncate">
                                    {formatModuleName(module)}
                                </span>
                                <span className="px-2 py-0.5 rounded-full text-[11px] font-semibold bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300 shrink-0">
                                    {perms.length}
                                </span>
                            </button>

                            {!isCollapsed(module) && (
                                <div className="border-t border-slate-100 dark:border-slate-800 divide-y divide-slate-100 dark:divide-slate-800">
                                    {perms.map((permission) => (
                                        <div
                                            key={permission.id}
                                            className="px-4 py-3 flex items-center gap-3 hover:bg-slate-50 dark:hover:bg-slate-800/40 transition"
                                        >
                                            <div className="min-w-0 flex-1">
                                                <div className="flex items-center gap-1.5 flex-wrap">
                                                    <p className="text-sm font-medium text-slate-800 dark:text-slate-200">
                                                        {permission.name}
                                                    </p>
                                                    {!!permission.is_system && (
                                                        <span className="inline-flex items-center gap-0.5 px-1.5 py-0.5 text-[10px] font-medium rounded-full bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300">
                                                            <ShieldCheck className="w-2.5 h-2.5" />
                                                            {t('System')}
                                                        </span>
                                                    )}
                                                    <span className={`inline-flex px-1.5 py-0.5 text-[10px] font-medium rounded-full ${
                                                        permission.status === 'active'
                                                            ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                                                            : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                                                    }`}>
                                                        {t(permission.status)}
                                                    </span>
                                                    {(permission.roles_count ?? 0) > 0 && (
                                                        <span className="inline-flex items-center gap-0.5 px-1.5 py-0.5 text-[10px] font-medium rounded-full bg-indigo-50 text-indigo-600 dark:bg-indigo-900/30 dark:text-indigo-300">
                                                            <Users className="w-2.5 h-2.5" />
                                                            {t('{n} role(s)', { n: permission.roles_count })}
                                                        </span>
                                                    )}
                                                </div>
                                                <p className="text-xs font-mono text-slate-500 dark:text-slate-400 truncate mt-0.5">
                                                    {permission.code}
                                                </p>
                                                {!!permission.description && (
                                                    <p className="text-xs text-slate-400 dark:text-slate-500 line-clamp-1 mt-0.5">
                                                        {permission.description}
                                                    </p>
                                                )}
                                            </div>
                                            {canManage && (
                                                <div className="flex items-center gap-1 shrink-0">
                                                    <button
                                                        onClick={() => handleEdit(permission)}
                                                        className="p-1.5 text-indigo-600 hover:bg-indigo-50 dark:hover:bg-indigo-900/30 rounded transition"
                                                        title={t('Edit permission')}
                                                    >
                                                        <Pencil className="w-4 h-4" />
                                                    </button>
                                                    {permission.is_system ? null : (permission.roles_count ?? 0) > 0 ? (
                                                        <span className="text-[11px] text-slate-400 dark:text-slate-500 px-1.5">{t('in use')}</span>
                                                    ) : (
                                                        <button
                                                            onClick={() => requestDelete(permission)}
                                                            className="p-1.5 text-red-600 hover:bg-red-50 dark:hover:bg-red-900/30 rounded transition"
                                                            title={t('Delete permission')}
                                                        >
                                                            <Trash2 className="w-4 h-4" />
                                                        </button>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                        </div>
                    ))}
                </div>
            )}

            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete {name}?', { name: itemToDelete.name })}
                    message={t('Are you sure you want to delete this permission? This action cannot be undone.')}
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={false}
                />
            )}

            <Modal
                isOpen={showForm}
                onClose={handleClose}
                title={editing ? t('Edit Permission') : t('Add Permission')}
                size="md"
            >
                <form onSubmit={handleSubmit} className="space-y-4">
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">{t('Name')}</label>
                        <input
                            type="text"
                            required
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                        />
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">{t('Code')}</label>
                        <input
                            type="text"
                            required
                            value={form.code}
                            onChange={(e) => setForm({ ...form, code: e.target.value })}
                            disabled={!!editing}
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none disabled:opacity-60 disabled:cursor-not-allowed"
                        />
                        {editing && (
                            <p className="text-xs text-slate-500 dark:text-slate-400 mt-1">
                                {t('Codes are immutable — renaming one would silently transfer every existing grant to a different capability.')}
                            </p>
                        )}
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">{t('Description')}</label>
                        <textarea
                            rows={3}
                            value={form.description}
                            onChange={(e) => setForm({ ...form, description: e.target.value })}
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                        />
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">{t('Status')}</label>
                        <select
                            value={form.status}
                            onChange={(e) => setForm({ ...form, status: e.target.value })}
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                        >
                            <option value="active">{t('Active')}</option>
                            <option value="inactive">{t('Inactive')}</option>
                        </select>
                    </div>
                    <div className="flex justify-end gap-3 pt-2">
                        <Button type="button" variant="danger_outline" onClick={handleClose}>
                            {t('Cancel')}
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? t('Saving...') : editing ? t('Save Changes') : t('Create Permission')}
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}
