import React, { useCallback, useEffect, useState, useMemo } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { KpiCard, Button, Modal, useLiveRefresh, useT } from '../../components/shared';
import StatusBadge, { ExpiryBadge } from '../hrmbot/document/components/DocumentStatusBadge';
import DocumentTypeBadge from '../hrmbot/document/components/DocumentTypeBadge';
import MyDocumentTable from './MyDocumentTable';
import { FileText, CheckCircle, Clock, XCircle, AlertTriangle, Upload, Plus, Eye, RefreshCw, Ban } from 'lucide-react';

export default function MyDocuments({ onNew, onView }) {
    const [documents, setDocuments] = useState([]);
    const [summary, setSummary] = useState({});
    const [requiredTypes, setRequiredTypes] = useState([]);
    const [loading, setLoading] = useState(true);
    const [activeTab, setActiveTab] = useState('all');
    const [withdrawing, setWithdrawing] = useState(null);
    const [actionLoading, setActionLoading] = useState(false);
    const toast = useToast();
    const t = useT();

    const fetchData = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const [docsRes, reqRes] = await Promise.all([
                axios.get('api/self/documents'),
                axios.get('api/self/documents/required'),
            ]);
            setDocuments(docsRes.data.data);
            setSummary(docsRes.data.summary || {});
            setRequiredTypes(reqRes.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load documents'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [toast]);

    useEffect(() => { fetchData(); }, [fetchData]);
    useLiveRefresh(() => fetchData({ silent: true }));

    const filteredDocs = useMemo(() => {
        if (activeTab === 'pending') return documents.filter((d) => d.status === 'pending_review');
        if (activeTab === 'approved') return documents.filter((d) => d.status === 'approved');
        if (activeTab === 'rejected') return documents.filter((d) => ['rejected', 'changes_requested'].includes(d.status));
        if (activeTab === 'expiring') return documents.filter((d) => d.days_until_expiry !== null && d.days_until_expiry >= 0 && d.days_until_expiry <= (d.document_type?.expiry_warning_days ?? 30) && d.status === 'approved');
        if (activeTab === 'expired') return documents.filter((d) => (d.days_until_expiry !== null && d.days_until_expiry < 0) || d.status === 'expired');
        return documents;
    }, [documents, activeTab]);

    const tabs = [
        { key: 'all', label: t('All'), count: documents.length },
        { key: 'approved', label: t('Approved'), count: summary.approved || 0 },
        { key: 'pending', label: t('Pending'), count: summary.pending_review || 0 },
        { key: 'rejected', label: t('Needs Attention'), count: (summary.rejected || 0) + (summary.changes_requested || 0) },
        { key: 'expiring', label: t('Expiring Soon'), count: summary.expiring_soon || 0 },
        { key: 'expired', label: t('Expired'), count: summary.expired || 0 },
    ];

    const handleWithdraw = async () => {
        if (!withdrawing) return;
        setActionLoading(true);
        try {
            await axios.post(`api/self/documents/${withdrawing.id}/withdraw`);
            toast.success(t('Document withdrawn'));
            setWithdrawing(null);
            fetchData();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to withdraw'));
        } finally {
            setActionLoading(false);
        }
    };

    const getRequiredStatus = (item) => {
        if (!item.has_document) return { icon: '○', label: t('Not Submitted'), color: 'text-gray-400' };
        if (item.status === 'approved') {
            if (item.days_until_expiry !== null && item.days_until_expiry < 0) return { icon: '⚠', label: t('Expired'), color: 'text-red-500' };
            if (item.days_until_expiry !== null && item.days_until_expiry <= (item.type?.expiry_warning_days ?? 30)) return { icon: '⚠', label: t('Expiring Soon'), color: 'text-orange-500' };
            return { icon: '✓', label: t('Approved'), color: 'text-green-500' };
        }
        if (item.status === 'pending_review') return { icon: '⏳', label: t('Pending Review'), color: 'text-amber-500' };
        if (item.status === 'rejected') return { icon: '✗', label: t('Rejected'), color: 'text-red-500' };
        if (item.status === 'changes_requested') return { icon: '!', label: t('Changes Needed'), color: 'text-blue-500' };
        return { icon: '○', label: t(item.status), color: 'text-gray-400' };
    };

    return (
        <div className="space-y-6">
            {/* KPI Cards */}
            <div className="grid grid-cols-2 sm:grid-cols-3 lg:grid-cols-6 gap-4">
                <KpiCard title={t('Approved')} value={summary.approved || 0} icon={CheckCircle} color="green" />
                <KpiCard title={t('Pending')} value={summary.pending_review || 0} icon={Clock} color="amber" />
                <KpiCard title={t('Needs Attention')} value={(summary.rejected || 0) + (summary.changes_requested || 0)} icon={AlertTriangle} color="blue" />
                <KpiCard title={t('Expiring Soon')} value={summary.expiring_soon || 0} icon={AlertTriangle} color="orange" />
                <KpiCard title={t('Expired')} value={summary.expired || 0} icon={XCircle} color="red" />
                <KpiCard title={t('Missing')} value={summary.missing || 0} icon={FileText} color="indigo" />
            </div>

            {/* Required Documents Checklist */}
            {requiredTypes.length > 0 && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Required Documents')}</h4>
                    <div className="grid grid-cols-2 lg:grid-cols-3 gap-3">
                        {requiredTypes.map((item) => {
                            const status = getRequiredStatus(item);
                            return (
                                <div key={item.type.id} className="flex items-center justify-between p-3 rounded-lg border border-gray-100 dark:border-slate-700">
                                    <div className="flex items-center gap-2 min-w-0">
                                        <span className={`text-lg flex-shrink-0 ${status.color}`}>{status.icon}</span>
                                        <div className="min-w-0">
                                            <div className="text-sm font-medium text-gray-900 dark:text-slate-100 truncate">{item.type.name}</div>
                                            <div className={`text-xs ${status.color}`}>{status.label}</div>
                                        </div>
                                    </div>
                                    {!item.has_document && (
                                        <Button size="sm" variant="primary" icon={Upload} onClick={() => onNew(item.type)}>
                                            {t('Upload')}
                                        </Button>
                                    )}
                                    {item.has_document && item.status === 'rejected' && item.type.allow_replacement && (
                                        <Button size="sm" variant="outline" icon={RefreshCw} onClick={() => onNew(item.type)}>
                                            {t('Replace')}
                                        </Button>
                                    )}
                                    {item.has_document && item.status === 'changes_requested' && (
                                        <Button size="sm" variant="outline" icon={RefreshCw} onClick={() => onNew(item.type)}>
                                            {t('Re-upload')}
                                        </Button>
                                    )}
                                    {item.has_document && (
                                        <button onClick={() => onView(item.document)} className="p-1.5 rounded hover:bg-gray-100 dark:hover:bg-slate-700" title={t('View')}>
                                            <Eye className="w-4 h-4 text-gray-600 dark:text-slate-300" />
                                        </button>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </div>
            )}

            {/* Action bar */}
            <div className="flex items-center justify-between">
                <h3 className="text-lg font-semibold text-slate-800 dark:text-white">{t('My Documents')}</h3>
                <Button variant="primary" icon={Plus} onClick={() => onNew()}>
                    {t('Upload Document')}
                </Button>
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
                        {tab.label} <span className="ml-1 text-xs">({tab.count})</span>
                    </button>
                ))}
            </div>

            {/* Table */}
            <MyDocumentTable
                documents={filteredDocs}
                loading={loading}
                onView={onView}
                onReplace={(doc) => onNew(doc.document_type)}
                onWithdraw={(doc) => setWithdrawing(doc)}
            />

            {/* Withdraw modal */}
            {!!withdrawing && (
                <Modal
                    isOpen={!!withdrawing}
                    onClose={() => setWithdrawing(null)}
                    title={t('Withdraw Document')}
                    size="sm"
                >
                    <div className="space-y-4">
                        <p className="text-sm text-gray-600 dark:text-slate-300">
                            {t('Are you sure you want to withdraw your')} <strong>{withdrawing.document_type?.name}</strong> {t('submission?')}
                            {' '}{t('You can re-upload it later.')}
                        </p>
                        <div className="flex justify-end gap-3">
                            <Button variant="danger_outline" onClick={() => setWithdrawing(null)}>{t('Cancel')}</Button>
                            <Button variant="primary" loading={actionLoading} onClick={handleWithdraw}>{t('Withdraw')}</Button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
