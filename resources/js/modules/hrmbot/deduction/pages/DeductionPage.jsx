import React, { useEffect, useState } from 'react';
import { useServerTable, useT } from '../../../../components/shared';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import { MinusCircle } from 'lucide-react';
import DeductionTable from '../components/DeductionTable';
import DeductionForm from '../components/DeductionForm';
import EmployeeDeductionTable from '../components/EmployeeDeductionTable';
import EmployeeDeductionForm from '../components/EmployeeDeductionForm';
import DeductionAnalytics from '../components/DeductionAnalytics';

export default function DeductionPage({ permissions = [] }) {
    const [activeTab, setActiveTab] = useState('types');
    const [analytics, setAnalytics] = useState(null);
    const [analyticsLoading, setAnalyticsLoading] = useState(false);
    const deductionTable = useServerTable('api/deductions', { defaultSort: 'name', defaultDir: 'asc' });
    const assignmentTable = useServerTable('api/employee-deductions', { defaultSort: 'created_at', defaultDir: 'desc' });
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
                const res = await axios.get('api/deductions/analytics');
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
            await axios.delete(`api/deductions/${item.id}`);
            toast.success(t('Deduction deleted successfully'));
            deductionTable.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete deduction'));
        }
    };

    const handleAssignDelete = async (item) => {
        try {
            await axios.delete(`api/employee-deductions/${item.id}`);
            toast.success(t('Assignment removed successfully'));
            assignmentTable.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to remove assignment'));
        }
    };

    const handleAssign = (deduction) => {
        setEditingItem({ deduction_id: String(deduction.id), currency_code: deduction.currency_code });
        setActiveTab('assignments');
        setShowForm(true);
    };

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            if (activeTab === 'types') {
                if (editingItem) {
                    await axios.put(`api/deductions/${editingItem.id}`, formData);
                    toast.success(t('Deduction updated successfully'));
                } else {
                    await axios.post('api/deductions', formData);
                    toast.success(t('Deduction created successfully'));
                }
                deductionTable.refresh();
            } else {
                if (editingItem?.id) {
                    await axios.put(`api/employee-deductions/${editingItem.id}`, formData);
                    toast.success(t('Assignment updated successfully'));
                } else {
                    await axios.post('api/employee-deductions', formData);
                    toast.success(t('Deduction assigned successfully'));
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
                    <MinusCircle className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Deduction Management')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Manage deduction types and assign them to employees.')}</p>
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
                    {t('Deduction Types')}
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
                <DeductionTable
                    table={deductionTable}
                    onAdd={handleAdd}
                    onEdit={handleEdit}
                    onDelete={handleDelete}
                    onAssign={handleAssign}
                    permissions={permissions}
                />
            ) : activeTab === 'assignments' ? (
                <EmployeeDeductionTable
                    table={assignmentTable}
                    onAdd={handleAdd}
                    onEdit={handleEdit}
                    onDelete={handleAssignDelete}
                    permissions={permissions}
                />
            ) : (
                <DeductionAnalytics analytics={analytics} loading={analyticsLoading} />
            )}

            {/* Form Modal */}
            {showForm && (
                <Modal
                    isOpen={showForm}
                    onClose={handleCloseForm}
                    title={activeTab === 'types'
                        ? (editingItem ? t('Edit Deduction') : t('Add Deduction'))
                        : (editingItem?.id ? t('Edit Assignment') : t('Assign Deduction'))}
                    size="2xl"
                >
                    {activeTab === 'types' ? (
                        <DeductionForm
                            deduction={editingItem}
                            onSubmit={handleSubmit}
                            onCancel={handleCloseForm}
                            loading={formLoading}
                        />
                    ) : (
                        <EmployeeDeductionForm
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
