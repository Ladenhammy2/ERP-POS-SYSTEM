import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import { DataTable, BRANCH_FILTER, useServerTable, useT } from '../../../../components/shared';
import LocationForm from '../components/LocationForm';
import { Edit2, Trash2, MapPin } from 'lucide-react';

export default function AttendanceLocationPage({ permissions = [] }) {
    const [showForm, setShowForm] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [formLoading, setFormLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/attendance/locations', { defaultSort: 'name', defaultDir: 'asc' });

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
            await axios.delete(`api/attendance/locations/${item.id}`);
            toast.success(t('Location deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (editingItem) {
                await axios.put(`api/attendance/locations/${editingItem.id}`, formData);
                toast.success(t('Location updated successfully'));
            } else {
                await axios.post('api/attendance/locations', formData);
                toast.success(t('Location created successfully'));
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

    const canManage = permissions.includes('attendance.location.manage');

    const columns = [
        { key: 'name', label: t('Name') },
        {
            key: 'address',
            label: t('Address'),
            render: (row) => row.address || '—',
        },
        {
            key: 'coordinates',
            label: t('Coordinates'),
            render: (row) => `${row.latitude}, ${row.longitude}`,
        },
        {
            key: 'geofence_radius_meters',
            label: t('Radius'),
            render: (row) => `${row.geofence_radius_meters}m`,
        },
        {
            key: 'is_active',
            label: t('Status'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${
                    row.is_active
                        ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400'
                        : 'bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400'
                }`}>
                    {row.is_active ? t('Active') : t('Inactive')}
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
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Attendance Locations')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage geofenced locations for clock-in validation.')}</p>
                </div>
                {canManage && (
                    <button
                        onClick={handleAdd}
                        className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition"
                    >
                        {t('Add Location')}
                    </button>
                )}
            </div>

            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search locations..."
                exportable={true}
                exportFilename="attendance_locations"
                filters={[
                    BRANCH_FILTER,
                    {
                        key: 'is_active',
                        label: t('Status'),
                        options: [
                            { label: t('Active'), value: '1' },
                            { label: t('Inactive'), value: '0' },
                        ],
                    },
                ]}
                rowActions={rowActions}
            />

            {showForm && (
                <Modal isOpen={showForm} onClose={() => { setShowForm(false); setEditingItem(null); }} title={editingItem ? t('Edit Location') : t('Add Location')} size="md">
                    <LocationForm
                        location={editingItem}
                        onSubmit={handleSubmit}
                        onCancel={() => { setShowForm(false); setEditingItem(null); }}
                        loading={formLoading}
                    />
                </Modal>
            )}
        </div>
    );
}
