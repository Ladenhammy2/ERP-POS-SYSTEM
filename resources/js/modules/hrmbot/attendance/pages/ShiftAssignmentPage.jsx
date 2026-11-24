import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import ShiftAssignmentTable from '../components/ShiftAssignmentTable';
import ShiftAssignmentForm from '../components/ShiftAssignmentForm';
import { useServerTable, useT } from '../../../../components/shared';

export default function ShiftAssignmentPage({ permissions = [] }) {
    const [showForm, setShowForm] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [formLoading, setFormLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/shift-assignments', { defaultSort: 'effective_from', defaultDir: 'desc' });

    const handleAdd = () => {
        setEditingItem(null);
        setShowForm(true);
    };

    const handleEdit = (item) => {
        setEditingItem(item);
        setShowForm(true);
    };

    const handleDelete = async (item) => {
        try {
            await axios.delete(`api/shift-assignments/${item.id}`);
            toast.success(t('Shift assignment deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (editingItem) {
                await axios.put(`api/shift-assignments/${editingItem.id}`, formData);
                toast.success(t('Shift assignment updated successfully'));
            } else {
                await axios.post('api/shift-assignments', formData);
                toast.success(t('Shift assignment created successfully'));
            }
            table.refresh();
            setShowForm(false);
            setEditingItem(null);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save'));
        } finally {
            setFormLoading(false);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Shift Assignments')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Assign shifts to employees with effective dates.')}</p>
                </div>
                {permissions.includes('attendance.assignment.manage') && (
                    <button
                        onClick={handleAdd}
                        className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition"
                    >
                        {t('Assign Shift')}
                    </button>
                )}
            </div>

            <ShiftAssignmentTable
                table={table}
                onEdit={handleEdit}
                onDelete={handleDelete}
                permissions={permissions}
            />

            {showForm && (
                <Modal isOpen={showForm} onClose={() => { setShowForm(false); setEditingItem(null); }} title={editingItem ? t('Edit Shift Assignment') : t('Assign Shift')} size="md">
                    <ShiftAssignmentForm
                        assignment={editingItem}
                        onSubmit={handleSubmit}
                        onCancel={() => { setShowForm(false); setEditingItem(null); }}
                        loading={formLoading}
                    />
                </Modal>
            )}
        </div>
    );
}
