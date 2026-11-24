import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import DepartmentTable from '../components/DepartmentTable';
import DepartmentForm from '../components/DepartmentForm';
import { useServerTable, useIdempotentSubmit, useT } from '../../../../components/shared';

export default function DepartmentPage({ permissions = [] }) {
    const [saving, setSaving] = useState(false);
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/departments', { defaultSort: 'name', defaultDir: 'asc' });
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const handleAdd = () => {
        setEditing(null);
        setShowForm(true);
    };

    const handleEdit = (department) => {
        setEditing(department);
        setShowForm(true);
    };

    const handleCancel = () => {
        setShowForm(false);
        setEditing(null);
    };

    const handleSubmit = (formData) => guard(async () => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`api/departments/${editing.id}`, formData);
                toast.success(t('Department updated successfully'));
            } else {
                // client_request_id lets the server collapse retries/double-clicks
                await axios.post('api/departments', { ...formData, client_request_id: requestId() });
                rotateRequestId();
                toast.success(t('Department created successfully'));
            }
            setShowForm(false);
            setEditing(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save department'));
        } finally {
            setSaving(false);
        }
    });

    const handleDelete = async (department) => {
        try {
            await axios.delete(`api/departments/${department.id}`);
            toast.success(t('Department deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete department'));
        }
    };

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Departments')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage company departments.')}</p>
            </div>

            <DepartmentTable
                table={table}
                onAdd={handleAdd}
                onEdit={handleEdit}
                onDelete={handleDelete}
                permissions={permissions}
            />

            <Modal
                isOpen={showForm}
                onClose={handleCancel}
                title={editing ? t('Edit Department') : t('Add Department')}
                size="lg"
            >
                <DepartmentForm
                    department={editing}
                    onSubmit={handleSubmit}
                    onCancel={handleCancel}
                    loading={saving}
                />
            </Modal>
        </div>
    );
}
