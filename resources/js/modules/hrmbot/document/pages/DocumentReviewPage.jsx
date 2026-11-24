import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { Button, Modal, useLiveRefresh, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import DocumentViewer from '../components/DocumentViewer';
import { StatusBadge } from '../components/DocumentStatusBadge';
import DocumentTypeBadge from '../components/DocumentTypeBadge';
import { ArrowLeft, Check, X, AlertCircle, User, Building2, Calendar, FileText, Hash, Download } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 outline-none';

function InfoRow({ icon: Icon, label, value }) {
    const t = useT();
    return (
        <div className="flex items-start gap-2 py-1.5">
            <Icon className="w-4 h-4 mt-0.5 text-gray-400 dark:text-slate-500 flex-shrink-0" />
            <div>
                <div className="text-xs text-gray-400 dark:text-slate-500">{t(label)}</div>
                <div className="text-sm text-gray-700 dark:text-slate-200">{value || '—'}</div>
            </div>
        </div>
    );
}

export default function DocumentReviewPage({ documentId, onBack, permissions = [] }) {
    const { formatDate, formatDateTime } = useDateFormatter();
    const t = useT();
    const [doc, setDoc] = useState(null);
    const [loading, setLoading] = useState(true);
    const [actionLoading, setActionLoading] = useState(false);
    const [rejectModal, setRejectModal] = useState(false);
    const [rejectReason, setRejectReason] = useState('');
    const [changesModal, setChangesModal] = useState(false);
    const [changesReason, setChangesReason] = useState('');
    const toast = useToast();

    const fetchDoc = useCallback(async ({ silent = false } = {}) => {
        if (!silent) setLoading(true);
        try {
            const res = await axios.get(`api/documents/${documentId}`);
            setDoc(res.data.data);
        } catch (err) {
            if (!silent) toast.error(err.response?.data?.message || t('Failed to load document'));
        } finally {
            if (!silent) setLoading(false);
        }
    }, [documentId, toast]);

    useEffect(() => { if (documentId) fetchDoc(); }, [documentId, fetchDoc]);
    useLiveRefresh(() => fetchDoc({ silent: true }));

    const handleApprove = async () => {
        setActionLoading(true);
        try {
            await axios.post(`api/documents/${doc.id}/approve`);
            toast.success(t('Document approved'));
            fetchDoc();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleReject = async () => {
        if (!rejectReason.trim()) { toast.error(t('Reason is required')); return; }
        setActionLoading(true);
        try {
            await axios.post(`api/documents/${doc.id}/reject`, { reason: rejectReason });
            toast.success(t('Document rejected'));
            setRejectModal(false);
            setRejectReason('');
            fetchDoc();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleRequestChanges = async () => {
        if (!changesReason.trim()) { toast.error(t('Reason is required')); return; }
        setActionLoading(true);
        try {
            await axios.post(`api/documents/${doc.id}/request-changes`, { reason: changesReason });
            toast.success(t('Changes requested'));
            setChangesModal(false);
            setChangesReason('');
            fetchDoc();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to request changes'));
        } finally {
            setActionLoading(false);
        }
    };

    if (loading) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Documents')}</Button>
                <p className="text-slate-500 dark:text-slate-400 text-sm">{t('Loading document...')}</p>
            </div>
        );
    }

    if (!doc) {
        return (
            <div className="space-y-6">
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Documents')}</Button>
                <p className="text-red-500 text-sm">{t('Document not found.')}</p>
            </div>
        );
    }

    const currentVersion = doc.current_version;
    const pendingVersion = doc.versions?.find((v) => v.status === 'pending_review') || currentVersion;
    const streamUrl = pendingVersion ? `api/documents/versions/${pendingVersion.id}/stream` : null;

    // {ns}.manage implies the namespace's codes server-side — mirror it here.
    const can = (code) => permissions.includes(code) || permissions.includes('document.manage');
    const canApprove = can('document.approve');
    const canReject = can('document.reject');
    const canDownload = can('document.download');
    const canAct = ['pending_review', 'changes_requested', 'rejected'].includes(doc.status) && (canApprove || canReject);

    return (
        <div className="space-y-4">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">
                            {doc.document_type?.name || t('Document Review')}
                        </h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1 flex items-center gap-2">
                            {doc.employee ? `${doc.employee.first_name} ${doc.employee.last_name}` : '—'} · <StatusBadge status={doc.status} />
                        </p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Documents')}</Button>
            </div>

            {/* Rejection reason banner */}
            {doc.rejection_reason && (
                <div className="rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-900/40 p-3 text-sm text-red-700 dark:text-red-300">
                    <strong>{t('Rejected:')}</strong> {doc.rejection_reason}
                </div>
            )}
            {doc.changes_requested_reason && (
                <div className="rounded-lg bg-blue-50 dark:bg-blue-900/20 border border-blue-200 dark:border-blue-900/40 p-3 text-sm text-blue-700 dark:text-blue-300">
                    <strong>{t('Changes Requested:')}</strong> {doc.changes_requested_reason}
                </div>
            )}

            {/* Split layout: viewer + info */}
            <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                {/* Viewer (2/3 width) */}
                <div className="lg:col-span-2">
                    {pendingVersion ? (
                        <DocumentViewer version={pendingVersion} streamUrl={streamUrl} className="h-[600px]" />
                    ) : (
                        <div className="flex items-center justify-center bg-gray-50 dark:bg-slate-800 rounded-lg h-[600px]">
                            <p className="text-gray-400 dark:text-slate-500 text-sm">{t('No file available')}</p>
                        </div>
                    )}
                </div>

                {/* Info panel (1/3 width) */}
                <div className="space-y-4">
                    {/* Employee info */}
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4">
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Employee Information')}</h4>
                        <InfoRow icon={User} label="Name" value={doc.employee ? `${doc.employee.first_name} ${doc.employee.last_name}` : '—'} />
                        <InfoRow icon={Building2} label="Department" value={doc.employee?.department?.name} />
                        <InfoRow icon={Hash} label="Employee #" value={doc.employee?.employee_number} />
                        <InfoRow icon={FileText} label="Job Title" value={doc.employee?.job_title} />
                    </div>

                    {/* Document info */}
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4">
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Document Details')}</h4>
                        <div className="flex items-center gap-2 mb-2">
                            <span className="text-sm font-medium text-gray-900 dark:text-slate-100">{doc.document_type?.name}</span>
                            {doc.document_type && <DocumentTypeBadge category={doc.document_type.category} />}
                        </div>
                        <InfoRow icon={Calendar} label="Submitted" value={formatDateTime(doc.created_at) || '—'} />
                        {pendingVersion?.document_number && <InfoRow icon={Hash} label="Document Number" value={pendingVersion.document_number} />}
                        {pendingVersion?.issue_date && <InfoRow icon={Calendar} label="Issue Date" value={formatDate(pendingVersion.issue_date) || pendingVersion.issue_date} />}
                        {pendingVersion?.expiry_date && <InfoRow icon={Calendar} label="Expiry Date" value={formatDate(pendingVersion.expiry_date) || pendingVersion.expiry_date} />}
                        {pendingVersion && (
                            <InfoRow icon={FileText} label="File Size" value={pendingVersion.file_size_formatted} />
                        )}
                        {pendingVersion?.notes && <InfoRow icon={FileText} label="Notes" value={pendingVersion.notes} />}
                    </div>

                    {/* Actions */}
                    {canAct && (
                        <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-4 space-y-2">
                            <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-2">{t('Review Actions')}</h4>
                            {canApprove && (
                                <Button variant="primary" icon={Check} loading={actionLoading} onClick={handleApprove} className="w-full justify-center">
                                    {t('Approve')}
                                </Button>
                            )}
                            {canReject && (
                                <>
                                    <Button variant="secondary" icon={AlertCircle} onClick={() => { setChangesReason(''); setChangesModal(true); }} className="w-full justify-center">
                                        {t('Request Changes')}
                                    </Button>
                                    <Button variant="outline" icon={X} onClick={() => { setRejectReason(''); setRejectModal(true); }} className="w-full justify-center !text-red-600 !border-red-300 hover:!bg-red-50">
                                        {t('Reject')}
                                    </Button>
                                </>
                            )}
                        </div>
                    )}

                    {/* Download */}
                    {currentVersion && canDownload && (
                        <a
                            href={`api/documents/versions/${currentVersion.id}/download`}
                            className="inline-flex items-center justify-center gap-2 w-full px-4 py-2 text-sm font-medium text-gray-700 dark:text-slate-200 bg-white dark:bg-slate-900 border border-gray-300 dark:border-slate-700 rounded-lg hover:bg-gray-50 dark:hover:bg-slate-800 transition"
                        >
                            <Download className="w-4 h-4" />
                            {t('Download Current Version')}
                        </a>
                    )}
                </div>
            </div>

            {/* Reject modal */}
            <Modal isOpen={rejectModal} onClose={() => setRejectModal(false)} title={t('Reject Document')} size="md">
                <div className="space-y-4">
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Reason')} *</label>
                        <textarea value={rejectReason} onChange={(e) => setRejectReason(e.target.value)} rows={3} className={inputClass} placeholder={t('Explain why this document is being rejected...')} autoFocus />
                    </div>
                    <div className="flex justify-end gap-3">
                        <Button variant="danger_outline" onClick={() => setRejectModal(false)}>{t('Cancel')}</Button>
                        <Button variant="primary" loading={actionLoading} onClick={handleReject}>{t('Reject Document')}</Button>
                    </div>
                </div>
            </Modal>

            {/* Request changes modal */}
            <Modal isOpen={changesModal} onClose={() => setChangesModal(false)} title={t('Request Changes')} size="md">
                <div className="space-y-4">
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('What needs to be changed?')} *</label>
                        <textarea value={changesReason} onChange={(e) => setChangesReason(e.target.value)} rows={3} className={inputClass} placeholder={t('e.g. Please upload a clearer scan. The expiration date is not visible.')} autoFocus />
                    </div>
                    <div className="flex justify-end gap-3">
                        <Button variant="danger_outline" onClick={() => setChangesModal(false)}>{t('Cancel')}</Button>
                        <Button variant="primary" loading={actionLoading} onClick={handleRequestChanges}>{t('Request Changes')}</Button>
                    </div>
                </div>
            </Modal>
        </div>
    );
}
