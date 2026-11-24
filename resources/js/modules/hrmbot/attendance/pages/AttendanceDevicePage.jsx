import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import { DataTable, BRANCH_FILTER, useServerTable, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import DeviceForm from '../components/DeviceForm';
import { Edit2, Trash2, KeyRound, Copy } from 'lucide-react';

export default function AttendanceDevicePage({ permissions = [] }) {
    const { formatDateTime } = useDateFormatter();
    const [showForm, setShowForm] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [formLoading, setFormLoading] = useState(false);
    const [revealedKey, setRevealedKey] = useState(null);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/attendance/devices', { defaultSort: 'name', defaultDir: 'asc' });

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
            await axios.delete(`api/attendance/devices/${item.id}`);
            toast.success(t('Device deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (editingItem) {
                await axios.put(`api/attendance/devices/${editingItem.id}`, formData);
                toast.success(t('Device updated successfully'));
            } else {
                const res = await axios.post('api/attendance/devices', formData);
                toast.success(t('Device registered successfully'));
                // Shown once — the key never appears in list responses.
                if (res.data?.api_key) setRevealedKey(res.data.api_key);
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

    const handleRegenerate = async (item) => {
        try {
            const res = await axios.post(`api/attendance/devices/${item.id}/regenerate-key`);
            if (res.data?.api_key) setRevealedKey(res.data.api_key);
            toast.success(t('Key regenerated'));
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to regenerate key'));
        }
    };

    const canManage = permissions.includes('attendance.device.manage');

    const columns = [
        { key: 'name', label: t('Name') },
        {
            key: 'device_type',
            label: t('Type'),
            render: (row) => (
                <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium bg-gray-100 text-gray-600 dark:bg-gray-800 dark:text-gray-400">
                    {t(row.device_type)}
                </span>
            ),
        },
        {
            key: 'serial_number',
            label: t('Serial'),
            render: (row) => row.serial_number || '—',
        },
        {
            key: 'location',
            label: t('Location'),
            render: (row) => row.location?.name || '—',
        },
        {
            key: 'last_seen_at',
            label: t('Last Seen'),
            render: (row) => row.last_seen_at ? formatDateTime(row.last_seen_at) : t('Never'),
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
        { icon: KeyRound, label: t('Regenerate Key'), onClick: handleRegenerate },
        { icon: Trash2, label: t('Delete'), onClick: handleDelete, danger: true },
    ] : [];

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Attendance Devices')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Register and manage hardware devices for punch ingestion.')}</p>
                </div>
                {canManage && (
                    <button
                        onClick={handleAdd}
                        className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition"
                    >
                        {t('Register Device')}
                    </button>
                )}
            </div>

            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search devices..."
                exportable={true}
                exportFilename="attendance_devices"
                filters={[
                    BRANCH_FILTER,
                    {
                        key: 'device_type',
                        label: t('Type'),
                        options: [
                            { label: t('Biometric'), value: 'BIOMETRIC' },
                            { label: t('RFID'), value: 'RFID' },
                            { label: t('NFC'), value: 'NFC' },
                            { label: t('Kiosk'), value: 'KIOSK' },
                            { label: t('PIN Pad'), value: 'PIN_PAD' },
                        ],
                    },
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
                <Modal isOpen={showForm} onClose={() => { setShowForm(false); setEditingItem(null); }} title={editingItem ? t('Edit Device') : t('Register Device')} size="md">
                    <DeviceForm
                        device={editingItem}
                        onSubmit={handleSubmit}
                        onCancel={() => { setShowForm(false); setEditingItem(null); }}
                        loading={formLoading}
                    />
                </Modal>
            )}

            {revealedKey && (
                <Modal isOpen={!!revealedKey} onClose={() => setRevealedKey(null)} title={t('Device API Key')} size="md">
                    <div className="space-y-4">
                        <p className="text-sm text-slate-500 dark:text-slate-400">
                            {t('Copy this key now — it is shown only once and never appears in device lists again. Any previous key for this device is no longer valid.')}
                        </p>
                        <div className="flex items-center gap-2">
                            <code className="flex-1 px-3 py-2 rounded-lg bg-slate-100 dark:bg-slate-800 text-sm font-mono text-slate-800 dark:text-slate-200 break-all">
                                {revealedKey}
                            </code>
                            <button
                                type="button"
                                onClick={() => { navigator.clipboard?.writeText(revealedKey); toast.success(t('Key copied')); }}
                                className="p-2 rounded-lg bg-teal-600 text-white hover:bg-teal-700 transition"
                                title={t('Copy key')}
                            >
                                <Copy className="w-4 h-4" />
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
