import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import { CalendarX } from 'lucide-react';
import LeaveTypeTable from '../components/LeaveTypeTable';
import LeaveTypeForm from '../components/LeaveTypeForm';
import LeaveBalanceTable from '../components/LeaveBalanceTable';
import LeaveBalanceForm from '../components/LeaveBalanceForm';
import LeaveRequestTable from '../components/LeaveRequestTable';
import LeaveRequestForm from '../components/LeaveRequestForm';
import LeaveAnalytics from '../components/LeaveAnalytics';
import { useServerTable, useT } from '../../../../components/shared';

function LeaveTypesTab({ permissions, onAdd, onEdit, onDelete, refreshSignal }) {
    const table = useServerTable('api/leave-types', { defaultSort: 'name', defaultDir: 'asc' });

    useEffect(() => {
        if (refreshSignal > 0) table.refresh();
    }, [refreshSignal]);

    return (
        <LeaveTypeTable
            table={table}
            onAdd={onAdd}
            onEdit={onEdit}
            onDelete={onDelete}
            permissions={permissions}
        />
    );
}

function LeaveBalancesTab({ permissions, onAdd, onEdit, onDelete, onBulkAllocated, refreshSignal }) {
    const table = useServerTable('api/leave-balances', { defaultSort: 'year', defaultDir: 'desc' });

    useEffect(() => {
        if (refreshSignal > 0) table.refresh();
    }, [refreshSignal]);

    return (
        <LeaveBalanceTable
            table={table}
            onAdd={onAdd}
            onEdit={onEdit}
            onDelete={onDelete}
            onBulkAllocated={onBulkAllocated}
            permissions={permissions}
        />
    );
}

function LeaveRequestsTab({ permissions, onAdd, onEdit, onDelete, onApprove, onReject, onCancel, refreshSignal }) {
    const table = useServerTable('api/leave-requests', { defaultSort: 'created_at', defaultDir: 'desc' });

    useEffect(() => {
        if (refreshSignal > 0) table.refresh();
    }, [refreshSignal]);

    return (
        <LeaveRequestTable
            table={table}
            onAdd={onAdd}
            onEdit={onEdit}
            onDelete={onDelete}
            onApprove={onApprove}
            onReject={onReject}
            onCancel={onCancel}
            permissions={permissions}
        />
    );
}

export default function LeavePage({ permissions = [] }) {
    const [activeTab, setActiveTab] = useState('types');
    const [refreshSignal, setRefreshSignal] = useState(0);
    const [showForm, setShowForm] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [formLoading, setFormLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const refreshActiveTable = () => setRefreshSignal((value) => value + 1);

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
            if (activeTab === 'types') {
                await axios.delete(`api/leave-types/${item.id}`);
                toast.success(t('Leave type deleted successfully'));
            } else if (activeTab === 'balances') {
                await axios.delete(`api/leave-balances/${item.id}`);
                toast.success(t('Leave balance removed successfully'));
            } else {
                await axios.delete(`api/leave-requests/${item.id}`);
                toast.success(t('Leave request deleted successfully'));
            }
            refreshActiveTable();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleApprove = async (item) => {
        try {
            await axios.post(`api/leave-requests/${item.id}/approve`);
            toast.success(t('Leave request approved successfully'));
            refreshActiveTable();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve request'));
        }
    };

    const handleReject = async (item, rejectionReason) => {
        try {
            await axios.post(`api/leave-requests/${item.id}/reject`, { rejection_reason: rejectionReason });
            toast.success(t('Leave request rejected'));
            refreshActiveTable();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject request'));
        }
    };

    const handleCancel = async (item) => {
        try {
            const res = await axios.post(`api/leave-requests/${item.id}/cancel`);
            toast.success(res.data?.message || t('Leave request cancelled'));
            refreshActiveTable();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to cancel request'));
        }
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (activeTab === 'types') {
                if (editingItem) {
                    await axios.put(`api/leave-types/${editingItem.id}`, formData);
                    toast.success(t('Leave type updated successfully'));
                } else {
                    await axios.post('api/leave-types', formData);
                    toast.success(t('Leave type created successfully'));
                }
            } else if (activeTab === 'balances') {
                if (editingItem) {
                    await axios.put(`api/leave-balances/${editingItem.id}`, formData);
                    toast.success(t('Leave balance updated successfully'));
                } else {
                    await axios.post('api/leave-balances', formData);
                    toast.success(t('Leave balance allocated successfully'));
                }
            } else {
                if (editingItem) {
                    await axios.put(`api/leave-requests/${editingItem.id}`, formData);
                    toast.success(t('Leave request updated successfully'));
                } else {
                    await axios.post('api/leave-requests', formData);
                    toast.success(t('Leave request submitted successfully'));
                }
            }
            refreshActiveTable();
            setShowForm(false);
            setEditingItem(null);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save'));
        } finally {
            setFormLoading(false);
        }
    };

    const handleCloseForm = () => {
        setShowForm(false);
        setEditingItem(null);
    };

    const renderForm = () => {
        if (activeTab === 'types') {
            return <LeaveTypeForm leaveType={editingItem} onSubmit={handleSubmit} onCancel={handleCloseForm} loading={formLoading} />;
        }
        if (activeTab === 'balances') {
            return <LeaveBalanceForm balance={editingItem} onSubmit={handleSubmit} onCancel={handleCloseForm} loading={formLoading} />;
        }
        return <LeaveRequestForm request={editingItem} onSubmit={handleSubmit} onCancel={handleCloseForm} loading={formLoading} />;
    };

    const formTitle = () => {
        if (activeTab === 'types') return editingItem ? t('Edit Leave Type') : t('Add Leave Type');
        if (activeTab === 'balances') return editingItem ? t('Edit Leave Balance') : t('Allocate Leave Balance');
        return editingItem ? t('Edit Leave Request') : t('New Leave Request');
    };

    const tabs = [
        { key: 'types', label: t('Leave Types') },
        { key: 'balances', label: t('Leave Balances') },
        { key: 'requests', label: t('Leave Requests') },
        { key: 'analytics', label: t('Analytics') },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <CalendarX className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Leave Management')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage leave types, balances, and requests.')}</p>
                </div>
            </div>

            {/* Tabs */}
            <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        onClick={() => setActiveTab(tab.key)}
                        className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px ${
                            activeTab === tab.key
                                ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                        }`}
                    >
                        {t(tab.label)}
                    </button>
                ))}
            </div>

            {/* Tab Content */}
            {activeTab === 'types' ? (
                <LeaveTypesTab
                    onAdd={handleAdd}
                    onEdit={handleEdit}
                    onDelete={handleDelete}
                    refreshSignal={refreshSignal}
                    permissions={permissions}
                />
            ) : activeTab === 'balances' ? (
                <LeaveBalancesTab
                    onAdd={handleAdd}
                    onEdit={handleEdit}
                    onDelete={handleDelete}
                    refreshSignal={refreshSignal}
                    onBulkAllocated={(result) => {
                        if (result?.error) {
                            toast.error(result.error);
                        } else {
                            toast.success(result.message || t('Bulk allocation complete'));
                            refreshActiveTable();
                        }
                    }}
                    permissions={permissions}
                />
            ) : activeTab === 'requests' ? (
                <LeaveRequestsTab
                    onAdd={handleAdd}
                    onEdit={handleEdit}
                    onDelete={handleDelete}
                    onApprove={handleApprove}
                    onReject={handleReject}
                    onCancel={handleCancel}
                    refreshSignal={refreshSignal}
                    permissions={permissions}
                />
            ) : (
                <LeaveAnalytics />
            )}

            {/* Form Modal */}
            {showForm && (
                <Modal isOpen={showForm} onClose={handleCloseForm} title={formTitle()} size="lg">
                    {renderForm()}
                </Modal>
            )}
        </div>
    );
}
