import React, { useEffect, useState } from 'react';
import { useServerTable, useT } from '../../../../components/shared';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import { Gift } from 'lucide-react';
import AllowanceTable from '../components/AllowanceTable';
import AllowanceForm from '../components/AllowanceForm';
import EmployeeAllowanceTable from '../components/EmployeeAllowanceTable';
import EmployeeAllowanceForm from '../components/EmployeeAllowanceForm';
import AllowanceAnalytics from '../components/AllowanceAnalytics';

export default function AllowancePage({ permissions = [] }) {
    const [activeTab, setActiveTab] = useState('types');
    const [analytics, setAnalytics] = useState(null);
    const [analyticsLoading, setAnalyticsLoading] = useState(false);
    const allowanceTable = useServerTable('api/allowances', { defaultSort: 'name', defaultDir: 'asc' });
    const assignmentTable = useServerTable('api/employee-allowances', { defaultSort: 'created_at', defaultDir: 'desc' });
    const [showForm, setShowForm] = useState(false);
    const [editingItem, setEditingItem] = useState(null);
    const [formLoading, setFormLoading] = useState(false);
    const toast = useToast();
    const t = useT();

    useEffect(() => {
        if (activeTab !== 'analytics') return;

        const fetchAnalytics = async () => {
            setAnalyticsLoading(true);
            try {
                const res = await axios.get('api/allowances/analytics');
                setAnalytics(res.data.data);
            } catch (err) {
                toast.error(err.response?.data?.message || t('Failed to load analytics'));
            } finally {
                setAnalyticsLoading(false);
            }
        };
        fetchAnalytics();
    }, [activeTab, toast]);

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
            await axios.delete(`api/allowances/${item.id}`);
            toast.success(t('Allowance deleted successfully'));
            allowanceTable.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete allowance'));
        }
    };

    const handleAssignDelete = async (item) => {
        try {
            await axios.delete(`api/employee-allowances/${item.id}`);
            toast.success(t('Assignment removed successfully'));
            assignmentTable.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to remove assignment'));
        }
    };

    const handleAssign = (allowance) => {
        setEditingItem({ allowance_id: String(allowance.id), currency_code: allowance.currency_code });
        setActiveTab('assignments');
        setShowForm(true);
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (activeTab === 'types') {
                if (editingItem) {
                    await axios.put(`api/allowances/${editingItem.id}`, formData);
                    toast.success(t('Allowance updated successfully'));
                } else {
                    await axios.post('api/allowances', formData);
                    toast.success(t('Allowance created successfully'));
                }
                allowanceTable.refresh();
            } else {
                if (editingItem?.id) {
                    await axios.put(`api/employee-allowances/${editingItem.id}`, formData);
                    toast.success(t('Assignment updated successfully'));
                } else {
                    await axios.post('api/employee-allowances', formData);
                    toast.success(t('Allowance assigned successfully'));
                }
                assignmentTable.refresh();
            }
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

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Gift className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Allowance Management')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage allowance types and assign them to employees.')}</p>
                </div>
            </div>

            {/* Tabs */}
            <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800">
                <button
                    onClick={() => setActiveTab('types')}
                    className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px ${
                        activeTab === 'types'
                            ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                            : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                    }`}
                >
                    {t('Allowance Types')}
                </button>
                <button
                    onClick={() => setActiveTab('assignments')}
                    className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px ${
                        activeTab === 'assignments'
                            ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                            : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                    }`}
                >
                    {t('Employee Assignments')}
                </button>
                <button
                    onClick={() => setActiveTab('analytics')}
                    className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px ${
                        activeTab === 'analytics'
                            ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                            : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                    }`}
                >
                    {t('Analytics')}
                </button>
            </div>

            {/* Tab Content */}
            {activeTab === 'types' ? (
                <AllowanceTable
                    table={allowanceTable}
                    onAdd={handleAdd}
                    onEdit={handleEdit}
                    onDelete={handleDelete}
                    onAssign={handleAssign}
                    permissions={permissions}
                />
            ) : activeTab === 'assignments' ? (
                <EmployeeAllowanceTable
                    table={assignmentTable}
                    onAdd={handleAdd}
                    onEdit={handleEdit}
                    onDelete={handleAssignDelete}
                    permissions={permissions}
                />
            ) : (
                <AllowanceAnalytics analytics={analytics} loading={analyticsLoading} />
            )}

            {/* Form Modal */}
            {showForm && (
                <Modal
                    isOpen={showForm}
                    onClose={handleCloseForm}
                    title={activeTab === 'types'
                        ? (editingItem ? t('Edit Allowance') : t('Add Allowance'))
                        : (editingItem?.id ? t('Edit Assignment') : t('Assign Allowance'))}
                    size="2xl"
                >
                    {activeTab === 'types' ? (
                        <AllowanceForm
                            allowance={editingItem}
                            onSubmit={handleSubmit}
                            onCancel={handleCloseForm}
                            loading={formLoading}
                        />
                    ) : (
                        <EmployeeAllowanceForm
                            assignment={editingItem}
                            onSubmit={handleSubmit}
                            onCancel={handleCloseForm}
                            loading={formLoading}
                        />
                    )}
                </Modal>
            )}
        </div>
    );
}
