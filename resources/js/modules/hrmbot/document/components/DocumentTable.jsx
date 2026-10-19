import React from 'react';
import { DataTable, EMPLOYEE_FILTER, DEPARTMENT_FILTER } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { StatusBadge, ExpiryBadge } from './DocumentStatusBadge';
import DocumentTypeBadge from './DocumentTypeBadge';
import { Eye, Check, X, AlertCircle, Download } from 'lucide-react';

export default function DocumentTable({ table, onReview, onView, onApprove, onReject, permissions = [] }) {
    const { formatDate } = useDateFormatter();
    // {ns}.manage implies the namespace's codes server-side — mirror it here.
    const can = (code) => permissions.includes(code) || permissions.includes('document.manage');
    const canApprove = can('document.approve');
    const canReject = can('document.reject');
    const canDownload = can('document.download');
    const columns = [
        {
            key: 'employee',
            label: 'Employee',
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
            label: 'Document Type',
            render: (row) => (
                <div className="flex flex-col gap-1">
                    <span className="text-sm font-medium text-gray-900 dark:text-slate-100">{row.document_type?.name}</span>
                    {row.document_type && <DocumentTypeBadge category={row.document_type.category} />}
                </div>
            ),
        },
        {
            key: 'status',
            label: 'Status',
            render: (row) => <StatusBadge status={row.status} />,
        },
        {
            key: 'expiry',
            label: 'Expiry',
            render: (row) => <ExpiryBadge daysUntilExpiry={row.days_until_expiry} status={row.status} />,
        },
        {
            key: 'version',
            label: 'Version',
            hideOnMobile: true,
            render: (row) => (
                <span className="text-xs text-gray-500 dark:text-slate-400">
                    v{row.current_version?.version_number || '—'}
                </span>
            ),
        },
        {
            key: 'submitted',
            label: 'Submitted',
            hideOnMobile: true,
            render: (row) => (
                <span className="text-xs text-gray-500 dark:text-slate-400">
                    {formatDate(row.created_at) || '—'}
                </span>
            ),
        },
        {
            key: 'actions',
            label: 'Actions',
            render: (row) => (
                <DataTable.ActionMenu
                    actions={[
                        onView && { label: 'View', icon: Eye, onClick: () => onView(row) },
                        onReview && (canApprove || canReject) && row.status === 'pending_review' && { label: 'Review', icon: AlertCircle, variant: 'indigo', onClick: () => onReview(row) },
                        onApprove && canApprove && row.status === 'pending_review' && { label: 'Approve', icon: Check, variant: 'success', onClick: () => onApprove(row) },
                        onReject && canReject && row.status === 'pending_review' && { label: 'Reject', icon: X, danger: true, onClick: () => onReject(row) },
                        canDownload && row.current_version && { label: 'Download', icon: Download, href: `api/documents/versions/${row.current_version.id}/download` },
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
            emptyMessage="No documents found"
        />
    );
}
