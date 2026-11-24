import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { Button, useLiveRefresh, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { StatusBadge } from '../components/DocumentStatusBadge';
import DocumentTypeBadge from '../components/DocumentTypeBadge';
import { ArrowLeft, User, Building2, Calendar, FileText, Hash, Download, Clock, History } from 'lucide-react';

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

const actionLabels = {
    uploaded: 'Uploaded',
    viewed: 'Viewed',
    approved: 'Approved',
    rejected: 'Rejected',
    requested_changes: 'Changes Requested',
    downloaded: 'Downloaded',
    replaced: 'Replaced',
    superseded: 'Superseded',
    expired: 'Expired',
    withdrawn: 'Withdrawn',
    deleted: 'Deleted',
    archived: 'Archived',
};

const actionColors = {
    uploaded: 'bg-blue-500',
    viewed: 'bg-gray-400',
    approved: 'bg-green-500',
    rejected: 'bg-red-500',
    requested_changes: 'bg-yellow-500',
    downloaded: 'bg-gray-400',
    replaced: 'bg-purple-500',
    superseded: 'bg-gray-500',
    expired: 'bg-red-500',
    withdrawn: 'bg-gray-500',
    deleted: 'bg-red-700',
    archived: 'bg-gray-500',
};

export default function DocumentViewPage({ documentId, onBack, permissions = [] }) {
    const { formatDate, formatDateTime } = useDateFormatter();
    const t = useT();
    // {ns}.manage implies the namespace's codes server-side — mirror it here.
    const canDownload = permissions.includes('document.download') || permissions.includes('document.manage');
    const [doc, setDoc] = useState(null);
    const [loading, setLoading] = useState(true);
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

    return (
        <div className="space-y-6">
            {/* Header */}
            <div className="flex items-center justify-between">
                <div className="flex items-center gap-3">
                    <div>
                        <h2 className="text-xl font-bold text-slate-800 dark:text-white">
                            {doc.document_type?.name || t('Document')}
                        </h2>
                        <p className="text-slate-500 dark:text-slate-400 text-sm mt-1 flex items-center gap-2">
                            {doc.employee ? `${doc.employee.first_name} ${doc.employee.last_name}` : '—'} · <StatusBadge status={doc.status} />
                            {doc.document_type && <DocumentTypeBadge category={doc.document_type.category} />}
                        </p>
                    </div>
                </div>
                <Button onClick={onBack} icon={ArrowLeft} variant="secondary">{t('Back to Documents')}</Button>
            </div>

            {/* Rejection/changes banners */}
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

            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Employee + Document info */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3">{t('Employee Information')}</h4>
                    <InfoRow icon={User} label="Name" value={doc.employee ? `${doc.employee.first_name} ${doc.employee.last_name}` : '—'} />
                    <InfoRow icon={Building2} label="Department" value={doc.employee?.department?.name} />
                    <InfoRow icon={Hash} label="Employee #" value={doc.employee?.employee_number} />
                    <InfoRow icon={FileText} label="Job Title" value={doc.employee?.job_title} />

                    <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 mt-4">{t('Document Details')}</h4>
                    <InfoRow icon={Calendar} label="Submitted" value={formatDateTime(doc.created_at) || '—'} />
                    <InfoRow icon={User} label="Reviewed By" value={doc.reviewer?.name} />
                    <InfoRow icon={Clock} label="Reviewed At" value={formatDateTime(doc.reviewed_at) || '—'} />
                    {currentVersion?.document_number && <InfoRow icon={Hash} label="Document Number" value={currentVersion.document_number} />}
                    {currentVersion?.issue_date && <InfoRow icon={Calendar} label="Issue Date" value={formatDate(currentVersion.issue_date) || currentVersion.issue_date} />}
                    {currentVersion?.expiry_date && <InfoRow icon={Calendar} label="Expiry Date" value={formatDate(currentVersion.expiry_date) || currentVersion.expiry_date} />}
                    {currentVersion && <InfoRow icon={FileText} label="File Size" value={currentVersion.file_size_formatted} />}
                    {currentVersion?.notes && <InfoRow icon={FileText} label="Notes" value={currentVersion.notes} />}
                    {currentVersion && canDownload && (
                        <div className="mt-3">
                            <a
                                href={`api/documents/versions/${currentVersion.id}/download`}
                                className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"
                            >
                                <Download className="w-4 h-4" />
                                {t('Download Current Version')}
                            </a>
                        </div>
                    )}
                </div>

                {/* Version history + Audit timeline */}
                <div className="space-y-4">
                    {/* Version history */}
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                            <History className="w-4 h-4"  /> {t('Version History')}
                        </h4>
                        <div className="space-y-3">
                            {doc.versions?.map((version) => (
                                <div key={version.id} className="flex items-start gap-3 pb-3 border-b border-gray-100 dark:border-slate-700 last:border-0 last:pb-0">
                                    <div className={`w-2 h-2 rounded-full mt-1.5 flex-shrink-0 ${version.status === 'approved' ? 'bg-green-500' : version.status === 'pending_review' ? 'bg-amber-500' : version.status === 'rejected' ? 'bg-red-500' : 'bg-gray-400'}`} />
                                    <div className="flex-1 min-w-0">
                                        <div className="flex items-center justify-between">
                                            <span className="text-sm font-medium text-gray-900 dark:text-slate-100">v{version.version_number}</span>
                                            <StatusBadge status={version.status} />
                                        </div>
                                        <div className="text-xs text-gray-400 dark:text-slate-500 truncate">{version.original_filename}</div>
                                        <div className="text-xs text-gray-400 dark:text-slate-500">
                                            {formatDate(version.created_at) || '—'}
                                            {version.uploaded_by?.name && ` · ${t('by {name}', { name: version.uploaded_by.name })}`}
                                        </div>
                                        {version.rejection_reason && (
                                            <div className="text-xs text-red-500 mt-1">{t('Rejected:')} {version.rejection_reason}</div>
                                        )}
                                        {canDownload && (
                                            <a href={`api/documents/versions/${version.id}/download`} className="text-xs text-indigo-600 dark:text-indigo-400 hover:underline mt-1 inline-block">
                                                {t('Download')}
                                            </a>
                                        )}
                                    </div>
                                </div>
                            ))}
                            {(!doc.versions || doc.versions.length === 0) && (
                                <p className="text-sm text-gray-400 dark:text-slate-500">{t('No versions available.')}</p>
                            )}
                        </div>
                    </div>

                    {/* Audit timeline */}
                    <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-5">
                        <h4 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-3 flex items-center gap-2">
                            <Clock className="w-4 h-4"  /> {t('Audit History')}
                        </h4>
                        <div className="space-y-3">
                            {doc.audit_logs?.map((log) => (
                                <div key={log.id} className="flex items-start gap-3">
                                    <div className={`w-2 h-2 rounded-full mt-1.5 flex-shrink-0 ${actionColors[log.action] || 'bg-gray-400'}`} />
                                    <div className="flex-1 min-w-0">
                                        <div className="text-sm text-gray-700 dark:text-slate-200">
                                            <span className="font-medium">{log.user?.name || t('System')}</span>
                                            {' '}{t(actionLabels[log.action] || log.action).toLowerCase()}
                                        </div>
                                        {log.reason && <div className="text-xs text-gray-500 dark:text-slate-400 mt-0.5">{log.reason}</div>}
                                        <div className="text-xs text-gray-400 dark:text-slate-500">
                                            {formatDateTime(log.created_at) || '—'}
                                        </div>
                                    </div>
                                </div>
                            ))}
                            {(!doc.audit_logs || doc.audit_logs.length === 0) && (
                                <p className="text-sm text-gray-400 dark:text-slate-500">{t('No audit logs.')}</p>
                            )}
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
