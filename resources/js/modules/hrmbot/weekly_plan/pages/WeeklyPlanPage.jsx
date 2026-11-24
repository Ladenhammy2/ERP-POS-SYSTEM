import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import useServerTable from '../../../../components/shared/useServerTable';
import { useT } from '../../../../components/shared';
import { CalendarClock } from 'lucide-react';
import WeeklyPlanTable from '../components/WeeklyPlanTable';

export default function WeeklyPlanPage({ permissions = [], currentUserId = null, onAdd, onEdit, onView, onChanges }) {
    const [activeTab, setActiveTab] = useState('all');
    const [rejecting, setRejecting] = useState(null);
    const [rejectionReason, setRejectionReason] = useState('');
    const [rejectMode, setRejectMode] = useState('plan');
    const [actionLoading, setActionLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const tabStatus = {
        plan_submitted: 'plan_pending',
        executing: 'executing',
        plan_executed: 'execution_pending',
    }[activeTab];
    const table = useServerTable('api/weekly-plans', {
        baseParams: tabStatus ? { status: tabStatus } : {},
        defaultSort: 'created_at',
        defaultDir: 'desc',
    });

    const statusCounts = table.extra.status_counts || {};
    const counts = {
        plan_submitted: statusCounts.plan_pending || 0,
        executing: statusCounts.executing || 0,
        plan_executed: statusCounts.execution_pending || 0,
        all: Object.values(statusCounts).reduce((sum, count) => sum + Number(count || 0), 0),
    };

    const handleDelete = async (item) => {
        try {
            await axios.delete(`api/weekly-plans/${item.id}`);
            toast.success(t('Weekly plan deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleApprovePlan = async (item) => {
        try {
            await axios.post(`api/weekly-plans/${item.id}/approve-plan`);
            toast.success(t('Plan approved successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve plan'));
        }
    };

    const handleApproveExecution = async (item) => {
        try {
            await axios.post(`api/weekly-plans/${item.id}/approve-execution`);
            toast.success(t('Execution approved — plan completed'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve execution'));
        }
    };

    const openRejectPlan = (item) => {
        setRejecting(item);
        setRejectionReason('');
        setRejectMode('plan');
    };

    const openRejectExecution = (item) => {
        setRejecting(item);
        setRejectionReason('');
        setRejectMode('execution');
    };

    const handleSubmitReview = async (item) => {
        try {
            await axios.post(`api/weekly-plans/${item.id}/submit-review`);
            toast.success(t('Plan submitted for approval'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to submit plan'));
        }
    };

    const handleRejectSubmit = async () => {
        if (!rejecting) return;
        setActionLoading(true);
        try {
            const url = rejectMode === 'plan'
                ? `api/weekly-plans/${rejecting.id}/reject-plan`
                : `api/weekly-plans/${rejecting.id}/reject-execution`;
            await axios.post(url, { rejection_reason: rejectionReason });
            toast.success(rejectMode === 'plan' ? t('Plan rejected') : t('Execution rejected'));
            table.refresh();
            setRejecting(null);
            setRejectionReason('');
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject'));
        } finally {
            setActionLoading(false);
        }
    };

    const tabs = [
        { key: 'all', label: t('All Plans'), count: counts.all },
        { key: 'plan_submitted', label: t('Plan Submitted'), count: counts.plan_submitted },
        { key: 'executing', label: t('Executing'), count: counts.executing },
        { key: 'plan_executed', label: t('Plan Executed'), count: counts.plan_executed },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <CalendarClock className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Weekly Plan Management')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Review and approve employee weekly visit plans and executions.')}</p>
                </div>
            </div>

            {/* Tabs */}
            <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        onClick={() => setActiveTab(tab.key)}
                        className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px flex items-center gap-2 ${
                            activeTab === tab.key
                                ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                        }`}
                    >
                        {t(tab.label)}
                        {tab.count > 0 && (
                            <span className={`inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 text-xs font-semibold rounded-full ${
                                activeTab === tab.key
                                    ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300'
                                    : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                            }`}>
                                {tab.count}
                            </span>
                        )}
                    </button>
                ))}
            </div>

            {/* Tab Content */}
            <WeeklyPlanTable
                table={table}
                onEdit={onEdit}
                onDelete={handleDelete}
                onAdd={onAdd}
                onView={onView}
                onChanges={onChanges}
                onApprovePlan={handleApprovePlan}
                onRejectPlan={openRejectPlan}
                onApproveExecution={handleApproveExecution}
                onRejectExecution={openRejectExecution}
                onSubmitReview={handleSubmitReview}
                permissions={permissions}
                currentUserId={currentUserId}
            />

            {!!rejecting && (
                <Modal
                    isOpen={!!rejecting}
                    onClose={() => setRejecting(null)}
                    title={rejectMode === 'plan' ? t('Reject Plan') : t('Reject Execution')}
                    size="md"
                >
                    <div className="space-y-4">
                        <p className="text-sm text-gray-600 dark:text-slate-400">
                            {rejectMode === 'plan'
                                ? t('Rejecting plan for {name}. The plan will be marked as rejected — it can be edited and resubmitted.', { name: `${rejecting.employee?.first_name} ${rejecting.employee?.last_name}` })
                                : t('Rejecting execution for {name}. The employee may re-edit and resubmit.', { name: `${rejecting.employee?.first_name} ${rejecting.employee?.last_name}` })}
                        </p>
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Rejection Reason (optional)')}</label>
                            <textarea
                                value={rejectionReason}
                                onChange={(e) => setRejectionReason(e.target.value)}
                                rows={3}
                                className="w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none"
                                placeholder={t('Reason for rejection...')}
                            />
                        </div>
                        <div className="flex justify-end gap-3">
                            <button type="button" onClick={() => setRejecting(null)} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                {t('Cancel')}
                            </button>
                            <button type="button" onClick={handleRejectSubmit} disabled={actionLoading} className="px-4 py-2 text-sm font-medium text-white bg-red-600 rounded-lg hover:bg-red-700 disabled:opacity-50 transition">
                                {actionLoading ? t('Rejecting...') : t('Reject')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
