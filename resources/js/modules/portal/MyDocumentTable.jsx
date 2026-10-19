import React from 'react';
import { DataTable } from '../../components/shared';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import StatusBadge, { ExpiryBadge } from '../hrmbot/document/components/DocumentStatusBadge';
import DocumentTypeBadge from '../hrmbot/document/components/DocumentTypeBadge';
import { Eye, RefreshCw, Ban, Download } from 'lucide-react';

export default function MyDocumentTable({ documents = [], onView, onReplace, onWithdraw, loading }) {
    const { formatDate } = useDateFormatter();
    const columns = [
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
            render: (row) => (
                <span className="text-xs text-gray-500 dark:text-slate-400">
                    v{row.current_version?.version_number || '—'}
                </span>
            ),
        },
        {
            key: 'submitted',
            label: 'Submitted',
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
                        onReplace && ['rejected', 'changes_requested', 'approved'].includes(row.status) && row.document_type?.allow_replacement && { label: 'Upload New Version', icon: RefreshCw, variant: 'info', onClick: () => onReplace(row) },
                        row.current_version && { label: 'Download', icon: Download, href: `api/self/documents/versions/${row.current_version.id}/download` },
                        onWithdraw && ['pending_review', 'changes_requested', 'rejected'].includes(row.status) && { label: 'Withdraw', icon: Ban, danger: true, onClick: () => onWithdraw(row) },
                    ]}
                />
            ),
        },
    ];

    return (
        <DataTable
            columns={columns}
            data={documents}
            loading={loading}
            searchable
            searchKeys={['document_type.name']}
            emptyMessage="No documents found"
        />
    );
}
