import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import ShiftDefinitionTable from '../components/ShiftDefinitionTable';
import ShiftDefinitionForm from '../components/ShiftDefinitionForm';
import { useServerTable, useT } from '../../../../components/shared';

export default function ShiftDefinitionPage({ permissions = [] }) {
    const [showForm, setShowForm] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [formLoading, setFormLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/shift-definitions', { defaultSort: 'name', defaultDir: 'asc' });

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
            await axios.delete(`api/shift-definitions/${item.id}`);
            toast.success(t('Shift definition deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (editingItem) {
                await axios.put(`api/shift-definitions/${editingItem.id}`, formData);
                toast.success(t('Shift definition updated successfully'));
            } else {
                await axios.post('api/shift-definitions', formData);
                toast.success(t('Shift definition created successfully'));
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
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Shift Definitions')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Define work shifts with grace periods and break durations.')}</p>
                </div>
                {permissions.includes('attendance.shift.manage') && (
                    <button
                        onClick={handleAdd}
                        className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition"
                    >
                        {t('Add Shift')}
                    </button>
                )}
            </div>

            <ShiftDefinitionTable
                table={table}
                onEdit={handleEdit}
                onDelete={handleDelete}
                permissions={permissions}
            />

            {showForm && (
                <Modal isOpen={showForm} onClose={() => { setShowForm(false); setEditingItem(null); }} title={editingItem ? t('Edit Shift Definition') : t('Add Shift Definition')} size="md">
                    <ShiftDefinitionForm
                        shift={editingItem}
                        onSubmit={handleSubmit}
                        onCancel={() => { setShowForm(false); setEditingItem(null); }}
                        loading={formLoading}
                    />
                </Modal>
            )}
        </div>
    );
}
