import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import HolidayForm from '../components/HolidayForm';
import { DataTable, useServerTable, useT } from '../../../../components/shared';
import { Edit2, Trash2 } from 'lucide-react';

export default function HolidayPage({ permissions = [] }) {
    const [showForm, setShowForm] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [formLoading, setFormLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/holidays', { defaultSort: 'holiday_date', defaultDir: 'desc' });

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
            await axios.delete(`api/holidays/${item.id}`);
            toast.success(t('Holiday deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (editingItem) {
                await axios.put(`api/holidays/${editingItem.id}`, formData);
                toast.success(t('Holiday updated successfully'));
            } else {
                await axios.post('api/holidays', formData);
                toast.success(t('Holiday created successfully'));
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

    const canManage = permissions.includes('attendance.holiday.manage');

    const columns = [
        { key: 'name', label: t('Name') },
        {
            key: 'holiday_date',
            label: t('Date'),
            render: (row) => row.holiday_date || '—',
        },
        {
            key: 'is_recurring',
            label: t('Recurring'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.is_recurring
                        ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400'
                        : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400'
                }`}>
                    {row.is_recurring ? t('Yes') : t('No')}
                </span>
            ),
        },
    ];

    const rowActions = canManage ? [
        { icon: Edit2, label: t('Edit'), onClick: handleEdit },
        { icon: Trash2, label: t('Delete'), onClick: handleDelete, danger: true },
    ] : [];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Holidays')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage company holidays for attendance calculation.')}</p>
                </div>
                {canManage && (
                    <button
                        onClick={handleAdd}
                        className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition"
                    >
                        {t('Add Holiday')}
                    </button>
                )}
            </div>

            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search holidays..."
                exportable={true}
                exportFilename="holidays"
                filters={[
                    {
                        key: 'is_recurring',
                        label: t('Recurring'),
                        options: [
                            { label: t('Recurring'), value: '1' },
                            { label: t('One-time'), value: '0' },
                        ],
                    },
                ]}
                rowActions={rowActions}
            />

            {showForm && (
                <Modal isOpen={showForm} onClose={() => { setShowForm(false); setEditingItem(null); }} title={editingItem ? t('Edit Holiday') : t('Add Holiday')} size="sm">
                    <HolidayForm
                        holiday={editingItem}
                        onSubmit={handleSubmit}
                        onCancel={() => { setShowForm(false); setEditingItem(null); }}
                        loading={formLoading}
                    />
                </Modal>
            )}
        </div>
    );
}
