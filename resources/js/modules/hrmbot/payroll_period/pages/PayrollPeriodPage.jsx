import React, { useState } from 'react';
import { useServerTable } from '../../../../components/shared';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import PayrollPeriodTable from '../components/PayrollPeriodTable';
import PayrollPeriodForm from '../components/PayrollPeriodForm';

export default function PayrollPeriodPage({ permissions = [] }) {
    const [saving, setSaving] = useState(false);
    const table = useServerTable('api/payroll-periods', { defaultSort: 'start_date', defaultDir: 'desc' });
    const [showForm, setShowForm] = useState(false);
    const [editing, setEditing] = useState(null);
    const toast = useToast();

    const handleAdd = () => {
        setEditing(null);
        setShowForm(true);
    };

    const handleEdit = (period) => {
        setEditing(period);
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
                await axios.put(`api/payroll-periods/${editing.id}`, formData);
                toast.success('Payroll period updated successfully');
            } else {
                await axios.post('api/payroll-periods', formData);
                toast.success('Payroll period created successfully');
            }
            setShowForm(false);
            setEditing(null);
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save payroll period');
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async (period) => {
        try {
            await axios.delete(`api/payroll-periods/${period.id}`);
            toast.success('Payroll period closed successfully');
            await table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to close payroll period');
        }
    };

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">Payroll Periods</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Manage payroll periods.</p>
            </div>

            <PayrollPeriodTable
                table={table}
                onAdd={handleAdd}
                onEdit={handleEdit}
                onDelete={handleDelete}
                permissions={permissions}
            />

            <Modal
                isOpen={showForm}
                onClose={handleCancel}
                title={editing ? 'Edit Payroll Period' : 'Add Payroll Period'}
                size="lg"
            >
                <PayrollPeriodForm
                    period={editing}
                    onSubmit={handleSubmit}
                    onCancel={handleCancel}
                    loading={saving}
                />
            </Modal>
        </div>
    );
}
