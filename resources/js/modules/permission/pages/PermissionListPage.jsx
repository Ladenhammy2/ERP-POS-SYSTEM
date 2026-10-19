import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../components/shared/ToastProvider';
import Modal from '../../../components/shared/Modal';
import DeleteConfirmation from '../../../components/shared/DeleteConfirmation';
import Button from '../../../components/shared/Button';
import { Plus, Trash2, Pencil } from 'lucide-react';

export default function PermissionListPage({ canManage = false }) {
    const [permissions, setPermissions] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [form, setForm] = useState({ name: '', code: '', description: '', status: 'active' });
    const toast = useToast();

    const fetchPermissions = async () => {
        try {
            const res = await axios.get('api/permissions');
            setPermissions(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load permissions');
        }
    };

    useEffect(() => {
        loadData();
    }, []);

    const loadData = async () => {
        setLoading(true);
        await fetchPermissions();
        setLoading(false);
    };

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
                toast.success('Permission updated successfully');
            } else {
                await axios.post('api/permissions', form);
                toast.success('Permission created successfully');
            }
            setShowForm(false);
            setEditing(null);
            setForm({ name: '', code: '', description: '', status: 'active' });
            await fetchPermissions();
        } catch (err) {
            toast.error(err.response?.data?.message || `Failed to ${editing ? 'update' : 'create'} permission`);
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
            toast.success('Permission deleted successfully');
            setItemToDelete(null);
            await fetchPermissions();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete permission');
        }
    };

    const closeConfirm = () => {
        setItemToDelete(null);
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white">Permission List</h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">Manage all system permissions.</p>
                </div>
                {canManage && (
                    <Button onClick={handleAdd} icon={Plus} variant="primary">
                        Add Permission
                    </Button>
                )}
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                {loading ? (
                    <p className="text-slate-500 dark:text-slate-400 text-sm">Loading...</p>
                ) : permissions.length === 0 ? (
                    <p className="text-slate-500 dark:text-slate-400 text-sm">No permissions found.</p>
                ) : (
                    <div className="divide-y divide-slate-100 dark:divide-slate-800 max-h-96 overflow-y-auto">
                        {permissions.map((permission) => (
                            <div
                                key={permission.id}
                                className="py-3 flex items-center justify-between gap-3"
                            >
                                <div className="min-w-0">
                                    <div className="flex items-center gap-2">
                                        <p className="text-sm font-medium text-slate-800 dark:text-slate-200 truncate">
                                            {permission.name}
                                        </p>
                                        {!!permission.is_system && (
                                            <span className="inline-flex px-1.5 py-0.5 text-[10px] font-medium rounded-full bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300">
                                                System
                                            </span>
                                        )}
                                        <span className={`inline-flex px-1.5 py-0.5 text-[10px] font-medium rounded-full ${
                                            permission.status === 'active'
                                                ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300'
                                                : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                                        }`}>
                                            {permission.status}
                                        </span>
                                    </div>
                                    <p className="text-xs text-slate-500 dark:text-slate-400 truncate">
                                        {permission.code}
                                    </p>
                                </div>
                                <div className="flex items-center gap-1 shrink-0">
                                    {canManage && (
                                        <button
                                            onClick={() => handleEdit(permission)}
                                            className="p-1.5 text-indigo-600 hover:bg-indigo-50 dark:hover:bg-indigo-900/30 rounded transition"
                                            title="Edit permission"
                                        >
                                            <Pencil className="w-4 h-4" />
                                        </button>
                                    )}
                                    {canManage && (
                                        permission.is_system ? null : (permission.roles_count ?? 0) > 0 ? (
                                            <span className="text-[11px] text-slate-400 dark:text-slate-500 px-1.5">in use</span>
                                        ) : (
                                            <button
                                                onClick={() => requestDelete(permission)}
                                                className="p-1.5 text-red-600 hover:bg-red-50 dark:hover:bg-red-900/30 rounded transition"
                                                title="Delete permission"
                                            >
                                                <Trash2 className="w-4 h-4" />
                                            </button>
                                        )
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                )}
            </div>

            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={`Delete ${itemToDelete.name}?`}
                    message="Are you sure you want to delete this permission? This action cannot be undone."
                    onConfirm={handleConfirmDelete}
                    onCancel={closeConfirm}
                    loading={false}
                />
            )}

            <Modal
                isOpen={showForm}
                onClose={handleClose}
                title={editing ? 'Edit Permission' : 'Add Permission'}
                size="md"
            >
                <form onSubmit={handleSubmit} className="space-y-4">
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Name</label>
                        <input
                            type="text"
                            required
                            value={form.name}
                            onChange={(e) => setForm({ ...form, name: e.target.value })}
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                        />
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Code</label>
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
                                Codes are immutable — renaming one would silently transfer every existing grant to a different capability.
                            </p>
                        )}
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Description</label>
                        <textarea
                            rows={3}
                            value={form.description}
                            onChange={(e) => setForm({ ...form, description: e.target.value })}
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                        />
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-1">Status</label>
                        <select
                            value={form.status}
                            onChange={(e) => setForm({ ...form, status: e.target.value })}
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                        >
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                    <div className="flex justify-end gap-3 pt-2">
                        <Button type="button" variant="danger_outline" onClick={handleClose}>
                            Cancel
                        </Button>
                        <Button type="submit" variant="primary" disabled={saving}>
                            {saving ? 'Saving...' : editing ? 'Save Changes' : 'Create Permission'}
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}
