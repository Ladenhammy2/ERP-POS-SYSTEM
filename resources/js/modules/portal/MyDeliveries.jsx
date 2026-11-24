import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useLiveRefresh, useT } from '../../components/shared';
import Modal from '../../components/shared/Modal';
import { Truck } from 'lucide-react';
import MyDeliveryTable from './MyDeliveryTable';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none';

export default function MyDeliveries({ onNew, onEdit, onView }) {
    const t = useT();
    const [deliveries, setDeliveries] = useState([]);
    const [loading, setLoading] = useState(true);
    const [activeTab, setActiveTab] = useState('all');
    const [cancelling, setCancelling] = useState(null);
    const [cancelReason, setCancelReason] = useState('');
    const [actionLoading, setActionLoading] = useState(false);
    const toast = useToast();

    const fetchDeliveries = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get('api/self/deliveries');
            setDeliveries(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load your deliveries'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { fetchDeliveries(); }, [fetchDeliveries]);
    useLiveRefresh(() => fetchDeliveries({ silent: true }));

    const handleDelete = async (item) => {
        try {
            await axios.delete(`api/self/deliveries/${item.id}`);
            toast.success(t('Delivery deleted'));
            fetchDeliveries();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleSubmitApproval = async (item) => {
        try {
            await axios.post(`api/self/deliveries/${item.id}/submit-approval`);
            toast.success(t('Delivery submitted for approval'));
            fetchDeliveries();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to submit'));
        }
    };

    const handleCancelSubmit = async () => {
        if (!cancelling) return;
        setActionLoading(true);
        try {
            await axios.post(`api/self/deliveries/${cancelling.id}/cancel`, { cancellation_reason: cancelReason });
            toast.success(t('Delivery cancelled'));
            setCancelling(null);
            setCancelReason('');
            fetchDeliveries();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to cancel'));
        } finally {
            setActionLoading(false);
        }
    };

    const filteredDeliveries = useMemo(() => {
        if (activeTab === 'requests') {
            return deliveries.filter((d) => ['draft', 'pending_approval', 'rejected'].includes(d.status));
        }
        if (activeTab === 'in_progress') {
            return deliveries.filter((d) => ['approved', 'out_for_delivery', 'delivered'].includes(d.status));
        }
        if (activeTab === 'done') {
            return deliveries.filter((d) => ['completed', 'cancelled'].includes(d.status));
        }
        return deliveries;
    }, [deliveries, activeTab]);

    const counts = useMemo(() => ({
        all: deliveries.length,
        requests: deliveries.filter((d) => ['draft', 'pending_approval', 'rejected'].includes(d.status)).length,
        in_progress: deliveries.filter((d) => ['approved', 'out_for_delivery', 'delivered'].includes(d.status)).length,
        done: deliveries.filter((d) => ['completed', 'cancelled'].includes(d.status)).length,
    }), [deliveries]);

    const tabs = [
        { key: 'all', label: t('All Deliveries'), count: counts.all },
        { key: 'requests', label: t('My Requests'), count: counts.requests },
        { key: 'in_progress', label: t('In Progress'), count: counts.in_progress },
        { key: 'done', label: t('Completed'), count: counts.done },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Truck className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Deliveries')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Request deliveries and track them until completion.')}</p>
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
            <MyDeliveryTable
                deliveries={filteredDeliveries}
                onNew={onNew}
                onEdit={onEdit}
                onView={onView}
                onDelete={handleDelete}
                onSubmitApproval={handleSubmitApproval}
                onCancel={(item) => { setCancelling(item); setCancelReason(''); }}
                loading={loading}
            />

            {/* Cancel modal */}
            {!!cancelling && (
                <Modal
                    isOpen={!!cancelling}
                    onClose={() => setCancelling(null)}
                    title={t('Cancel Delivery')}
                    size="md"
                >
                    <div className="space-y-4">
                        <p className="text-sm text-gray-600 dark:text-slate-400">
                            {t('Cancelling delivery {number}. This action cannot be undone.', { number: cancelling.delivery_number })}
                        </p>
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Cancellation Reason (optional)')}</label>
                            <textarea
                                value={cancelReason}
                                onChange={(e) => setCancelReason(e.target.value)}
                                rows={3}
                                className={inputClass}
                                placeholder={t('Reason for cancellation...')}
                            />
                        </div>
                        <div className="flex gap-3">
                            <button
                                onClick={handleCancelSubmit}
                                disabled={actionLoading}
                                className="px-4 py-2 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-700 disabled:opacity-50"
                            >
                                {actionLoading ? t('Cancelling...') : t('Cancel Delivery')}
                            </button>
                            <button onClick={() => setCancelling(null)} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                {t('Close')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
