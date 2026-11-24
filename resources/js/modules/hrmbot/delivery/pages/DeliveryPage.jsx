import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import useServerTable from '../../../../components/shared/useServerTable';
import { Truck } from 'lucide-react';
import DeliveryTable from '../components/DeliveryTable';
import { useT } from '../../../../components/shared';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none';

export default function DeliveryPage({ permissions = [], onAdd, onEdit, onView }) {
    const [activeTab, setActiveTab] = useState('all');
    const [rejecting, setRejecting] = useState(null);
    const [rejectReason, setRejectReason] = useState('');
    const [cancelling, setCancelling] = useState(null);
    const [cancelReason, setCancelReason] = useState('');
    const [actionLoading, setActionLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const tabStatuses = {
        pending: 'pending_approval',
        in_transit: 'approved,out_for_delivery',
        completed: 'delivered,completed',
    }[activeTab];
    const table = useServerTable('api/deliveries', {
        baseParams: tabStatuses ? { status: tabStatuses } : {},
        defaultSort: 'requested_date',
        defaultDir: 'desc',
    });

    const statusCounts = table.extra.status_counts || {};
    const sumStatuses = (...statuses) => statuses.reduce((sum, status) => sum + Number(statusCounts[status] || 0), 0);
    const counts = {
        all: Object.values(statusCounts).reduce((sum, count) => sum + Number(count || 0), 0),
        pending: statusCounts.pending_approval || 0,
        in_transit: sumStatuses('approved', 'out_for_delivery'),
        completed: sumStatuses('delivered', 'completed'),
    };

    const handleDelete = async (item) => {
        try {
            await axios.delete(`api/deliveries/${item.id}`);
            toast.success(t('Delivery deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete'));
        }
    };

    const handleApprove = (item) => {
        // Navigate to view page where approve modal is available
        onView?.(item);
    };

    const doAction = async (url, successMsg, body, closeModal) => {
        setActionLoading(true);
        try {
            await axios.post(url, body || {});
            toast.success(successMsg);
            closeModal?.();
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Action failed'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleRejectSubmit = async () => {
        if (!rejecting) return;
        await doAction(
            `api/deliveries/${rejecting.id}/reject`,
            t('Delivery rejected'),
            { rejection_reason: rejectReason },
            () => { setRejecting(null); setRejectReason(''); }
        );
    };

    const handleCancelSubmit = async () => {
        if (!cancelling) return;
        await doAction(
            `api/deliveries/${cancelling.id}/cancel`,
            t('Delivery cancelled'),
            { cancellation_reason: cancelReason },
            () => { setCancelling(null); setCancelReason(''); }
        );
    };

    const tabs = [
        { key: 'all', label: t('All Deliveries'), count: counts.all },
        { key: 'pending', label: t('Pending Approval'), count: counts.pending },
        { key: 'in_transit', label: t('In Transit'), count: counts.in_transit },
        { key: 'completed', label: t('Completed'), count: counts.completed },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Truck className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Delivery Management')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Review, approve, and track employee delivery requests until completion.')}</p>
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
            <DeliveryTable
                table={table}
                onEdit={onEdit}
                onDelete={handleDelete}
                onAdd={onAdd}
                onView={onView}
                onSubmit={(item) => doAction(`api/deliveries/${item.id}/submit-approval`, t('Delivery submitted for approval'))}
                onApprove={handleApprove}
                onReject={(item) => { setRejecting(item); setRejectReason(''); }}
                onDispatch={(item) => doAction(`api/deliveries/${item.id}/dispatch`, t('Delivery dispatched'))}
                onMarkDelivered={(item) => doAction(`api/deliveries/${item.id}/mark-delivered`, t('Delivery marked as delivered'))}
                onComplete={(item) => doAction(`api/deliveries/${item.id}/complete`, t('Delivery completed'))}
                onCancel={(item) => { setCancelling(item); setCancelReason(''); }}
                permissions={permissions}
            />

            {/* Reject modal */}
            {!!rejecting && (
                <Modal
                    isOpen={!!rejecting}
                    onClose={() => setRejecting(null)}
                    title={t('Reject Delivery')}
                    size="md"
                >
                    <div className="space-y-4">
                        <p className="text-sm text-gray-600 dark:text-slate-400">
                            {t('Rejecting delivery {num}. The employee can edit and resubmit.', { num: rejecting.delivery_number })}
                        </p>
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Rejection Reason (optional)')}</label>
                            <textarea
                                value={rejectReason}
                                onChange={(e) => setRejectReason(e.target.value)}
                                rows={3}
                                className={inputClass}
                                placeholder={t('Reason for rejection...')}
                            />
                        </div>
                        <div className="flex gap-3">
                            <button
                                onClick={handleRejectSubmit}
                                disabled={actionLoading}
                                className="px-4 py-2 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-700 disabled:opacity-50"
                            >
                                {actionLoading ? t('Rejecting...') : t('Reject')}
                            </button>
                            <button onClick={() => setRejecting(null)} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                                {t('Cancel')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}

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
                            {t('Cancelling delivery {num}. This action cannot be undone.', { num: cancelling.delivery_number })}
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
