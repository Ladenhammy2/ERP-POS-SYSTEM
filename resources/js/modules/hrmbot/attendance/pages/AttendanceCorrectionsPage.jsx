import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import { DataTable, useServerTable, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { Check, X } from 'lucide-react';

const statusColors = {
    PENDING: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    APPROVED: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    REJECTED: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

export default function AttendanceCorrectionsPage({ permissions = [] }) {
    const { formatDate, formatDateTime } = useDateFormatter();
    const [reviewItem, setReviewItem] = useState(null);
    const [rejectionReason, setRejectionReason] = useState('');
    const [actionLoading, setActionLoading] = useState(false);
    const toast = useToast();
    const t = useT();
    const table = useServerTable('api/attendance/corrections', { defaultSort: 'target_date' });

    const handleApprove = async (item) => {
        setActionLoading(true);
        try {
            await axios.post(`api/attendance/corrections/${item.id}/approve`);
            toast.success(t('Correction approved'));
            setReviewItem(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to approve'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleReject = async () => {
        if (!rejectionReason.trim()) {
            toast.error(t('Please provide a rejection reason'));
            return;
        }
        setActionLoading(true);
        try {
            await axios.post(`api/attendance/corrections/${reviewItem.id}/reject`, { rejection_reason: rejectionReason });
            toast.success(t('Correction rejected'));
            setReviewItem(null);
            setRejectionReason('');
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to reject'));
        } finally {
            setActionLoading(false);
        }
    };

    const canManage = permissions.includes('attendance.correction.approve');

    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            isTitle: true,
            render: (row) => `${row.employee?.first_name || ''} ${row.employee?.last_name || ''}`,
        },
        {
            key: 'correction_type',
            label: t('Type'),
            render: (row) => t(row.correction_type?.replace(/_/g, ' ')),
        },
        {
            key: 'target_date',
            label: t('Target Date'),
            render: (row) => formatDate(row.target_date) || row.target_date || '—',
        },
        {
            key: 'requested_event_type',
            label: t('Event'),
            render: (row) => row.requested_event_type ? t(row.requested_event_type.replace(/_/g, ' ')) : '—',
        },
        {
            key: 'requested_time',
            label: t('Requested Time'),
            render: (row) => row.requested_time ? formatDateTime(row.requested_time) : '—',
        },
        {
            key: 'reason',
            label: t('Reason'),
            hideOnMobile: true,
            render: (row) => row.reason?.length > 50 ? row.reason.substring(0, 50) + '...' : row.reason,
        },
        {
            key: 'status',
            label: t('Status'),
            render: (row) => (
                <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${statusColors[row.status] || ''}`}>
                    {t(row.status)}
                </span>
            ),
        },
    ];

    const filterConfig = [
        {
            key: 'status',
            label: t('Status'),
            options: [
                { label: t('Pending'), value: 'PENDING' },
                { label: t('Approved'), value: 'APPROVED' },
                { label: t('Rejected'), value: 'REJECTED' },
            ],
        },
    ];

    const rowActions = canManage ? [
        { icon: Check, label: t('Review'), onClick: (item) => setReviewItem(item), show: (row) => row.status === 'PENDING' },
    ] : [];

    return (
        <div className="space-y-6">
            <div>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Attendance Corrections')}</h2>
                <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Review and approve time correction requests.')}</p>
            </div>

            <DataTable
                columns={columns}
                {...table.tableProps}
                searchable={true}
                searchPlaceholder="Search corrections..."
                exportable={true}
                exportFilename="attendance_corrections"
                filters={filterConfig}
                rowActions={rowActions}
            />

            {reviewItem && (
                <Modal isOpen={true} onClose={() => { setReviewItem(null); setRejectionReason(''); }} title={t('Review Correction Request')} size="md">
                    <div className="space-y-4">
                        <div className="space-y-2 text-sm">
                            <div className="flex justify-between">
                                <span className="text-gray-400 dark:text-slate-500">{t('Employee:')}</span>
                                <span className="text-gray-700 dark:text-slate-300">{reviewItem.employee?.first_name} {reviewItem.employee?.last_name}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-gray-400 dark:text-slate-500">{t('Type:')}</span>
                                <span className="text-gray-700 dark:text-slate-300">{t(reviewItem.correction_type?.replace(/_/g, ' '))}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-gray-400 dark:text-slate-500">{t('Target Date:')}</span>
                                <span className="text-gray-700 dark:text-slate-300">{formatDate(reviewItem.target_date) || reviewItem.target_date}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-gray-400 dark:text-slate-500">{t('Event:')}</span>
                                <span className="text-gray-700 dark:text-slate-300">{reviewItem.requested_event_type ? t(reviewItem.requested_event_type.replace(/_/g, ' ')) : '—'}</span>
                            </div>
                            <div className="flex justify-between">
                                <span className="text-gray-400 dark:text-slate-500">{t('Requested Time:')}</span>
                                <span className="text-gray-700 dark:text-slate-300">{reviewItem.requested_time ? formatDateTime(reviewItem.requested_time) : '—'}</span>
                            </div>
                            {reviewItem.correction_type === 'STATUS_OVERRIDE' && (
                                <div className="flex justify-between">
                                    <span className="text-gray-400 dark:text-slate-500">{t('Requested Status:')}</span>
                                    <span className="text-gray-700 dark:text-slate-300">{reviewItem.requested_status ? t(reviewItem.requested_status.replace(/_/g, ' ')) : '—'}</span>
                                </div>
                            )}
                            <div>
                                <span className="text-gray-400 dark:text-slate-500">{t('Reason:')}</span>
                                <p className="text-gray-700 dark:text-slate-300 mt-1">{reviewItem.reason}</p>
                            </div>
                        </div>

                        <div>
                            <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Rejection Reason (only if rejecting)')}</label>
                            <textarea
                                value={rejectionReason}
                                onChange={(e) => setRejectionReason(e.target.value)}
                                rows={3}
                                className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                                placeholder={t('Provide a reason if rejecting...')}
                            />
                        </div>

                        <div className="flex justify-end gap-3 pt-2">
                            <button
                                onClick={handleReject}
                                disabled={actionLoading}
                                className="px-4 py-2 bg-red-600 text-white rounded-lg text-sm font-medium hover:bg-red-700 transition disabled:opacity-50"
                            >
                                {t('Reject')}
                            </button>
                            <button
                                onClick={() => handleApprove(reviewItem)}
                                disabled={actionLoading}
                                className="px-4 py-2 bg-green-600 text-white rounded-lg text-sm font-medium hover:bg-green-700 transition disabled:opacity-50"
                            >
                                {actionLoading ? t('Processing...') : t('Approve')}
                            </button>
                        </div>
                    </div>
                </Modal>
            )}
        </div>
    );
}
