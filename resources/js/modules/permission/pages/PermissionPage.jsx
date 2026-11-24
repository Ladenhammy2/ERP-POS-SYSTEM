import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../components/shared/ToastProvider';
import Modal from '../../../components/shared/Modal';
import DeleteConfirmation from '../../../components/shared/DeleteConfirmation';
import Button from '../../../components/shared/Button';
import { Plus, Trash2, Shield, Save } from 'lucide-react';
import { useT } from '../../../components/shared';

export default function PermissionPage() {
    const [permissions, setPermissions] = useState([]);
    const [roles, setRoles] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [selectedRoleId, setSelectedRoleId] = useState('');
    const [selectedPermissionIds, setSelectedPermissionIds] = useState(new Set());
    const [form, setForm] = useState({ name: '', code: '', description: '', status: 'active' });
    const [itemToDelete, setItemToDelete] = useState(null);
    const toast = useToast();
    const t = useT();

    const fetchPermissions = async () => {
        try {
            const res = await axios.get('api/permissions');
            setPermissions(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load permissions'));
        }
    };

    const fetchRoles = async () => {
        try {
            const res = await axios.get('api/roles');
            setRoles(res.data.data);
            if (res.data.data.length > 0 && !selectedRoleId) {
                setSelectedRoleId(String(res.data.data[0].id));
            }
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load roles'));
        }
    };

    const loadData = async () => {
        setLoading(true);
        await Promise.all([fetchPermissions(), fetchRoles()]);
        setLoading(false);
    };

    useEffect(() => {
        loadData();
    }, []);

    useEffect(() => {
        const role = roles.find((r) => String(r.id) === selectedRoleId);
        if (role) {
            setSelectedPermissionIds(new Set((role.permissions || []).map((p) => String(p.id))));
        } else {
            setSelectedPermissionIds(new Set());
        }
    }, [selectedRoleId, roles]);

    const handleAdd = () => {
        setForm({ name: '', code: '', description: '', status: 'active' });
        setShowForm(true);
    };

    const handleClose = () => {
        setShowForm(false);
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        setSaving(true);
        try {
            await axios.post('api/permissions', form);
            toast.success(t('Permission created successfully'));
            setShowForm(false);
            setForm({ name: '', code: '', description: '', status: 'active' });
            await fetchPermissions();
            await fetchRoles();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to create permission'));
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
            await fetchRoles();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete permission'));
        }
    };

    const closeConfirm = () => {
        setItemToDelete(null);
    };

    const togglePermission = (id) => {
        const next = new Set(selectedPermissionIds);
        if (next.has(String(id))) {
            next.delete(String(id));
        } else {
            next.add(String(id));
        }
        setSelectedPermissionIds(next);
    };

    const handleAssign = async () => {
        if (!selectedRoleId) {
            toast.error(t('Select a role first'));
            return;
        }
        setSaving(true);
        try {
            await axios.post('api/permissions/assign', {
                role_id: Number(selectedRoleId),
                permission_ids: Array.from(selectedPermissionIds).map(Number),
            });
            toast.success(t('Permissions assigned successfully'));
            await fetchRoles();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to assign permissions'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-4">
                <div>
                    <h2 className="text-xl font-bold text-slate-800 dark:text-white">{t('Permissions')}</h2>
                    <p className="text-slate-500 dark:text-slate-400 text-sm mt-1">{t('Manage permissions and assign them to roles.')}</p>
                </div>
                <Button onClick={handleAdd} icon={Plus} variant="primary">
                    {t('Add Permission')}
                </Button>
            </div>

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Permissions list */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-base font-semibold text-slate-800 dark:text-white mb-4">{t('All Permissions')}</h3>
                    {loading ? (
                        <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading...')}</p>
                    ) : permissions.length === 0 ? (
                        <p className="text-slate-500 dark:text-slate-400 text-sm">{t('No permissions found.')}</p>
                    ) : (
                        <div className="divide-y divide-slate-100 dark:divide-slate-800 max-h-96 overflow-y-auto">
                            {permissions.map((permission) => (
                                <div
                                    key={permission.id}
                                    className="py-3 flex items-center justify-between gap-3"
                                >
                                    <div className="min-w-0">
                                        <p className="text-sm font-medium text-slate-800 dark:text-slate-200 truncate">
                                            {permission.name}
                                        </p>
                                        <p className="text-xs text-slate-500 dark:text-slate-400 truncate">
                                            {permission.code}
                                        </p>
                                    </div>
                                    <button
                                        onClick={() => requestDelete(permission)}
                                        className="p-1.5 text-red-600 hover:bg-red-50 dark:hover:bg-red-900/30 rounded transition"
                                    >
                                        <Trash2 className="w-4 h-4" />
                                    </button>
                                </div>
                            ))}
                        </div>
                    )}
                </div>

                {/* Role assignment */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-slate-200 dark:border-slate-800 p-5">
                    <h3 className="text-base font-semibold text-slate-800 dark:text-white mb-4 flex items-center gap-2">
                        <Shield className="w-4 h-4" />
                        {t('Assign to Role')}
                    </h3>

                    <label className="block text-sm font-medium text-slate-700 dark:text-slate-300 mb-2">{t('Select role')}</label>
                    <select
                        value={selectedRoleId}
                        onChange={(e) => setSelectedRoleId(e.target.value)}
                        className="w-full mb-4 px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                    >
                        {roles.map((role) => (
                            <option key={role.id} value={role.id}>
                                {role.name}
                            </option>
                        ))}
                    </select>

                    <div className="mb-4 max-h-80 overflow-y-auto border border-slate-100 dark:border-slate-800 rounded-lg p-3">
                        {loading ? (
                            <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading...')}</p>
                        ) : permissions.length === 0 ? (
                            <p className="text-slate-500 dark:text-slate-400 text-sm">{t('No permissions to assign.')}</p>
                        ) : (
                            <div className="space-y-2">
                                {permissions.map((permission) => (
                                    <label
                                        key={permission.id}
                                        className="flex items-center gap-3 p-2 rounded-lg hover:bg-slate-50 dark:hover:bg-slate-800/50 cursor-pointer"
                                    >
                                        <input
                                            type="checkbox"
                                            className="w-4 h-4 text-indigo-600 rounded border-slate-300 focus:ring-indigo-500"
                                            checked={selectedPermissionIds.has(String(permission.id))}
                                            onChange={() => togglePermission(permission.id)}
                                        />
                                        <div className="flex-1 min-w-0">
                                            <p className="text-sm font-medium text-slate-800 dark:text-slate-200">
                                                {permission.name}
                                            </p>
                                            <p className="text-xs text-slate-500 dark:text-slate-400">
                                                {permission.code}
                                            </p>
                                        </div>
                                    </label>
                                ))}
                            </div>
                        )}
                    </div>

                    <div className="flex flex-wrap items-center justify-end gap-2 sm:gap-3 pt-2">
                        <Button type="button" variant="danger_outline" onClick={() => setSelectedPermissionIds(new Set())} disabled={saving}>
                            {t('Reset')}
                        </Button>
                        <Button onClick={handleAssign} icon={Save} variant="primary" disabled={saving}>
                            {saving ? t('Saving...') : t('Save Assignments')}
                        </Button>
                    </div>
                </div>
            </div>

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
                title={t('Add Permission')}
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
                            className="w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-900 text-slate-800 dark:text-slate-200 focus:ring-2 focus:ring-indigo-500 outline-none"
                        />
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
                            {saving ? t('Saving...') : t('Create Permission')}
                        </Button>
                    </div>
                </form>
            </Modal>
        </div>
    );
}
