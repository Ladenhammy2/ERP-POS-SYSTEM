import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useLiveRefresh, useT } from '../../components/shared';
import { CalendarClock } from 'lucide-react';
import MyWeeklyPlanTable from './MyWeeklyPlanTable';

const statusStyles = {
    draft: 'bg-gray-100 text-gray-700 dark:bg-slate-700 dark:text-slate-300',
    plan_pending: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-300',
    plan_approved: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
    executing: 'bg-cyan-100 text-cyan-700 dark:bg-cyan-900/30 dark:text-cyan-300',
    execution_pending: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300',
    completed: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
    rejected: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
};

const statusLabels = {
    draft: 'Draft',
    plan_pending: 'Pending Review',
    plan_approved: 'Plan Approved — Execute',
    executing: 'Executing',
    execution_pending: 'Execution Submitted',
    completed: 'Completed',
    rejected: 'Rejected',
};

export default function MyWeeklyPlans({ onNew, onEdit, onExecute, onView }) {
    const t = useT();
    const [plans, setPlans] = useState([]);
    const [loading, setLoading] = useState(true);
    const [activeTab, setActiveTab] = useState('all');
    const toast = useToast();

    const fetchPlans = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get('api/self/weekly-plans');
            setPlans(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load your weekly plans'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { fetchPlans(); }, [fetchPlans]);
    useLiveRefresh(() => fetchPlans({ silent: true }));

    const handleDelete = async (plan) => {
        try {
            await axios.delete(`api/self/weekly-plans/${plan.id}`);
            toast.success(t('Plan deleted'));
            fetchPlans();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleWithdrawSubmission = async (plan) => {
        try {
            await axios.post(`api/self/weekly-plans/${plan.id}/withdraw-submission`);
            toast.success(t('Submission withdrawn'));
            fetchPlans();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to withdraw'));
        }
    };

    const handleWithdrawExecution = async (plan) => {
        try {
            await axios.post(`api/self/weekly-plans/${plan.id}/withdraw-execution`);
            toast.success(t('Execution withdrawn'));
            fetchPlans();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to withdraw'));
        }
    };

    // Filter plans by tab
    const filteredPlans = useMemo(() => {
        if (activeTab === 'plan_submitted') {
            // Plans the employee has submitted (pending review) or that came back rejected
            return plans.filter((p) => ['draft', 'plan_pending', 'rejected'].includes(p.status));
        }
        if (activeTab === 'plan_executed') {
            // Plans approved for execution / being executed / submitted for execution review
            return plans.filter((p) => ['plan_approved', 'executing', 'execution_pending', 'completed'].includes(p.status));
        }
        return plans;
    }, [plans, activeTab]);

    const counts = useMemo(() => ({
        plan_submitted: plans.filter((p) => ['draft', 'plan_pending', 'rejected'].includes(p.status)).length,
        plan_executed: plans.filter((p) => ['plan_approved', 'executing', 'execution_pending', 'completed'].includes(p.status)).length,
        all: plans.length,
    }), [plans]);

    const tabs = [
        { key: 'all', label: t('All Plans'), count: counts.all },
        { key: 'plan_submitted', label: t('Plan Submitted'), count: counts.plan_submitted },
        { key: 'plan_executed', label: t('Plan Executed'), count: counts.plan_executed },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <CalendarClock className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Weekly Plans')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Plan your weekly visits, execute, and submit for approval.')}</p>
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
                        {tab.label}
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
            <MyWeeklyPlanTable
                plans={filteredPlans}
                onNew={onNew}
                onEdit={onEdit}
                onExecute={onExecute}
                onView={onView}
                onDelete={handleDelete}
                onWithdrawSubmission={handleWithdrawSubmission}
                onWithdrawExecution={handleWithdrawExecution}
                loading={loading}
            />
        </div>
    );
}
