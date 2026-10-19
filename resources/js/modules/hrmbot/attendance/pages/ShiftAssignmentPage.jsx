import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import ShiftAssignmentTable from '../components/ShiftAssignmentTable';
import ShiftAssignmentForm from '../components/ShiftAssignmentForm';
import { useServerTable } from '../../../../components/shared';

export default function ShiftAssignmentPage({ permissions = [] }) {
    const [showForm, setShowForm] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [formLoading, setFormLoading] = useState(false);
    const toast = useToast();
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
            toast.success('Shift assignment deleted successfully');
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to delete');
        }
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (editingItem) {
                await axios.put(`api/shift-assignments/${editingItem.id}`, formData);
                toast.success('Shift assignment updated successfully');
            } else {
                await axios.post('api/shift-assignments', formData);
                toast.success('Shift assignment created successfully');
            }
            table.refresh();
            setShowForm(false);
            setEditingItem(null);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save');
        } finally {
            setFormLoading(false);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">Shift Assignments</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Assign shifts to employees with effective dates.</p>
                </div>
                {permissions.includes('attendance.assignment.manage') && (
                    <button
                        onClick={handleAdd}
                        className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition"
                    >
                        Assign Shift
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
                <Modal isOpen={showForm} onClose={() => { setShowForm(false); setEditingItem(null); }} title={editingItem ? 'Edit Shift Assignment' : 'Assign Shift'} size="md">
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
