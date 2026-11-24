import React from 'react';
import { DataTable, EMPLOYEE_FILTER, DEPARTMENT_FILTER, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { StatusBadge, ExpiryBadge } from './DocumentStatusBadge';
import DocumentTypeBadge from './DocumentTypeBadge';
import { Eye, Check, X, AlertCircle, Download } from 'lucide-react';

export default function DocumentTable({ table, onReview, onView, onApprove, onReject, permissions = [] }) {
    const t = useT();
    const { formatDate } = useDateFormatter();
    // {ns}.manage implies the namespace's codes server-side — mirror it here.
    const can = (code) => permissions.includes(code) || permissions.includes('document.manage');
    const canApprove = can('document.approve');
    const canReject = can('document.reject');
    const canDownload = can('document.download');
    const columns = [
        {
            key: 'employee',
            label: t('Employee'),
            isTitle: true,
            render: (row) => (
                <div>
                    <div className="font-medium text-gray-900 dark:text-slate-100">
                        {row.employee ? `${row.employee.first_name} ${row.employee.last_name}` : '—'}
                    </div>
                    {row.employee?.department && (
                        <div className="text-xs text-gray-400 dark:text-slate-500">{row.employee.department.name}</div>
                    )}
                </div>
            ),
        },
        {
            key: 'document_type',
            label: t('Document Type'),
            render: (row) => (
                <div className="flex flex-col gap-1">
                    <span className="text-sm font-medium text-gray-900 dark:text-slate-100">{row.document_type?.name}</span>
                    {row.document_type && <DocumentTypeBadge category={row.document_type.category} />}
                </div>
            ),
        },
        {
            key: 'status',
            label: t('Status'),
            render: (row) => <StatusBadge status={row.status} />,
        },
        {
            key: 'expiry',
            label: t('Expiry'),
            render: (row) => <ExpiryBadge daysUntilExpiry={row.days_until_expiry} status={row.status} />,
        },
        {
            key: 'version',
            label: t('Version'),
            hideOnMobile: true,
            render: (row) => (
                <span className="text-xs text-gray-500 dark:text-slate-400">
                    v{row.current_version?.version_number || '—'}
                </span>
            ),
        },
        {
            key: 'submitted',
            label: t('Submitted'),
            hideOnMobile: true,
            render: (row) => (
                <span className="text-xs text-gray-500 dark:text-slate-400">
                    {formatDate(row.created_at) || '—'}
                </span>
            ),
        },
        {
            key: 'actions',
            label: t('Actions'),
            render: (row) => (
                <DataTable.ActionMenu
                    actions={[
                        onView && { label: t('View'), icon: Eye, onClick: () => onView(row) },
                        onReview && (canApprove || canReject) && row.status === 'pending_review' && { label: t('Review'), icon: AlertCircle, variant: 'indigo', onClick: () => onReview(row) },
                        onApprove && canApprove && row.status === 'pending_review' && { label: t('Approve'), icon: Check, variant: 'success', onClick: () => onApprove(row) },
                        onReject && canReject && row.status === 'pending_review' && { label: t('Reject'), icon: X, danger: true, onClick: () => onReject(row) },
                        canDownload && row.current_version && { label: t('Download'), icon: Download, href: `api/documents/versions/${row.current_version.id}/download` },
                    ]}
                />
            ),
        },
    ];

    return (
        <DataTable
            columns={columns}
            {...table.tableProps}
            searchable
            exportable
            exportFilename="employee-documents"
            filters={[EMPLOYEE_FILTER, DEPARTMENT_FILTER]}
            emptyMessage={t('No documents found')}
        />
    );
}
