import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../components/shared/ToastProvider';
import useServerTable from '../../../components/shared/useServerTable';
import UserTable from '../components/UserTable';
import UserFormPage from './UserFormPage';

export default function UserPage({ permissions = [] }) {
    const [view, setView] = useState('list'); // list | form
    const [editing, setEditing] = useState(null);
    const toast = useToast();
    const table = useServerTable('api/users', { defaultSort: 'name', defaultDir: 'asc' });

    const handleAdd = () => {
        setEditing(null);
        setView('form');
    };

    const handleEdit = (user) => {
        setEditing(user);
        setView('form');
    };

    const handleBack = () => {
        setView('list');
        setEditing(null);
    };

    const handleDelete = async (user) => {
        try {
            await axios.delete(`api/users/${user.id}`);
            toast.success('User deleted successfully');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete user');
        }
    };

    // F13 — maker-checker: approve/reject a queued elevated role grant.
    const handleApproveRole = async (user) => {
        try {
            const res = await axios.post(`api/users/${user.id}/approve-role`);
            toast.success(res.data?.message || 'Role approved');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to approve role');
        }
    };

    const handleRejectRole = async (user) => {
        try {
            const res = await axios.post(`api/users/${user.id}/reject-role`);
            toast.success(res.data?.message || 'Role rejected');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to reject role');
        }
    };

    const handleUnlock = async (user) => {
        try {
            const res = await axios.post(`api/users/${user.id}/unlock`);
            toast.success(res.data?.message || 'Account unlocked');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to unlock account');
        }
    };

    if (view === 'form') {
        return (
            <UserFormPage
                user={editing}
                onBack={handleBack}
                onSaved={handleBack}
            />
        );
    }

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">Users</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Manage system users.</p>
            </div>

            <UserTable
                tableProps={table.tableProps}
                onAdd={handleAdd}
                onEdit={handleEdit}
                onDelete={handleDelete}
                onApproveRole={handleApproveRole}
                onRejectRole={handleRejectRole}
                onUnlock={handleUnlock}
                permissions={permissions}
            />
        </div>
    );
}
