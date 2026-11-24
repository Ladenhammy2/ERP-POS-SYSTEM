import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../components/shared/ToastProvider';
import { useLiveRefresh, useT } from '../../../components/shared';
import Modal from '../../../components/shared/Modal';
import RoleTable from '../components/RoleTable';
import RoleForm from '../components/RoleForm';

export default function RolePage({ permissions = [], user = null }) {
    const [roles, setRoles] = useState([]);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const toast = useToast();
    const t = useT();

    const fetchRoles = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get('api/roles');
            setRoles(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load roles'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { fetchRoles(); }, [fetchRoles]);
    useLiveRefresh(() => fetchRoles({ silent: true }));

    const handleAdd = () => {
        setEditing(null);
        setShowForm(true);
    };

    const handleEdit = (role) => {
        setEditing(role);
        setShowForm(true);
    };

    const handleCancel = () => {
        setShowForm(false);
        setEditing(null);
    };

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`api/roles/${editing.id}`, formData);
                toast.success(t('Role updated successfully'));
            } else {
                await axios.post('api/roles', formData);
                toast.success(t('Role created successfully'));
            }
            setShowForm(false);
            setEditing(null);
            await fetchRoles();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save role'));
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async (role) => {
        try {
            await axios.delete(`api/roles/${role.id}`);
            toast.success(t('Role deleted successfully'));
            await fetchRoles();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete role'));
        }
    };

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Roles')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage system roles and permissions.')}</p>
            </div>

            <RoleTable
                roles={roles}
                loading={loading}
                onAdd={handleAdd}
                onEdit={handleEdit}
                onDelete={handleDelete}
                permissions={permissions}
            />

            <Modal
                isOpen={showForm}
                onClose={handleCancel}
                title={editing ? t('Edit Role') : t('Add Role')}
                size="lg"
            >
                <RoleForm
                    role={editing}
                    onSubmit={handleSubmit}
                    onCancel={handleCancel}
                    loading={saving}
                    isSuperadmin={user?.is_superadmin === true}
                />
            </Modal>
        </div>
    );
}
