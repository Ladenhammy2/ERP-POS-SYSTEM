import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { KpiCard, Button, useT } from '../../../../components/shared';
import Modal from '../../../../components/shared/Modal';
import useServerTable from '../../../../components/shared/useServerTable';
import { FileText, Clock, CheckCircle, XCircle, AlertTriangle, Upload, Settings } from 'lucide-react';
import DocumentTable from '../components/DocumentTable';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none';

export default function DocumentPage({ permissions = [], onReview, onView, onManageTypes }) {
    const [stats, setStats] = useState({});
    const [activeTab, setActiveTab] = useState('all');
    const [rejecting, setRejecting] = useState(null);
    const [rejectReason, setRejectReason] = useState('');
    const [actionLoading, setActionLoading] = useState(false);
    const toast = useToast();
    const t = useT();

    const tabParams = {
        pending: { status: 'pending_review' },
        approved: { status: 'approved' },
        rejected: { status: 'rejected' },
        changes: { status: 'changes_requested' },
        expiring: { expiry: 'expiring' },
        expired: { expiry: 'expired' },
    }[activeTab] || {};
    const table = useServerTable('api/documents', {
        baseParams: tabParams,
        defaultSort: 'submitted',
        defaultDir: 'desc',
    });

    const fetchStats = async () => {
        try {
            const res = await axios.get('api/documents/dashboard');
            setStats(res.data.data || {});
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load document statistics'));
        }
    };

    const refreshData = () => {
        table.refresh();
        fetchStats();
    };

    useEffect(() => { fetchStats(); }, []);

    const tabs = [
        { key: 'all', label: t('All'), count: stats.total || 0 },
        { key: 'pending', label: t('Pending Review'), count: stats.pending_review || 0 },
        { key: 'approved', label: t('Approved'), count: stats.approved || 0 },
        { key: 'rejected', label: t('Rejected'), count: stats.rejected || 0 },
        { key: 'changes', label: t('Changes Requested'), count: stats.changes_requested || 0 },
        { key: 'expiring', label: t('Expiring Soon'), count: stats.expiring_soon || 0 },
        { key: 'expired', label: t('Expired'), count: stats.expired || 0 },
    ];

    const handleApprove = async (doc) => {
        setActionLoading(true);
        try {
            await axios.post(`api/documents/${doc.id}/approve`);
            toast.success(t('Document approved'));
            refreshData();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleReject = async () => {
        if (!rejecting) return;
        if (!rejectReason.trim()) { toast.error(t('Reason is required')); return; }
        setActionLoading(true);
        try {
            await axios.post(`api/documents/${rejecting.id}/reject`, { reason: rejectReason });
            toast.success(t('Document rejected'));
            setRejecting(null);
            setRejectReason('');
            refreshData();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject'));
        } finally {
            setActionLoading(false);
        }
    };

    return (
        <div className="space-y-6">
            {/* KPI Cards */}
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
                <KpiCard title={t('Pending Review')} value={stats.pending_review || 0} icon={Clock} color="amber" />
                <KpiCard title={t('Approved')} value={stats.approved || 0} icon={CheckCircle} color="green" />
                <KpiCard title={t('Rejected')} value={stats.rejected || 0} icon={XCircle} color="red" />
                <KpiCard title={t('Expiring Soon')} value={stats.expiring_soon || 0} icon={AlertTriangle} color="orange" />
                <KpiCard title={t('Expired')} value={stats.expired || 0} icon={XCircle} color="red" />
                <KpiCard title={t('Missing Required')} value={stats.missing_required || 0} icon={FileText} color="indigo" />
            </div>

            {/* Action bar */}
            <div className="flex items-center justify-between">
                <h3 className="text-lg font-semibold text-slate-800 dark:text-white">{t('Documents')}</h3>
                {onManageTypes && (
                    <Button variant="outline" icon={Settings} onClick={onManageTypes}>
                        {t('Document Types')}
                    </Button>
                )}
            </div>

            {/* Tabs */}
            <div className="flex flex-wrap gap-2 border-b border-gray-200 dark:border-slate-700">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        onClick={() => setActiveTab(tab.key)}
                        className={`px-3 py-2 text-sm font-medium border-b-2 transition ${
                            activeTab === tab.key
                                ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                        }`}
                    >
                        {t(tab.label)} <span className="ml-1 text-xs">({tab.count})</span>
                    </button>
                ))}
            </div>

            {/* Table */}
            <DocumentTable
                table={table}
                onReview={onReview}
                onView={onView}
                onApprove={handleApprove}
                onReject={(doc) => { setRejecting(doc); setRejectReason(''); }}
                permissions={permissions}
            />

            {/* Reject modal */}
            {!!rejecting && (
                <Modal
                    isOpen={!!rejecting}
                    onClose={() => { setRejecting(null); setRejectReason(''); }}
                    title={t('Reject: {name}', { name: rejecting.document_type?.name || t('Document') })}
                    size="md"
                >
                    <div className="space-y-4">
                        <div>
                            <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Reason')} *</label>
                            <textarea
                                value={rejectReason}
                                onChange={(e) => setRejectReason(e.target.value)}
                                rows={3}
                                className={inputClass}
                                placeholder={t('Explain why this document is being rejected...')}
                                autoFocus
                            />
                        </div>
                        <div className="flex justify-end gap-3">
                            <Button variant="danger_outline" onClick={() => { setRejecting(null); setRejectReason(''); }}>{t('Cancel')}</Button>
                            <Button variant="primary" loading={actionLoading} onClick={handleReject}>{t('Reject Document')}</Button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
