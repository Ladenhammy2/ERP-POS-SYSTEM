import React from 'react';
import { DataTable } from '../../components/shared';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import StatusBadge, { ExpiryBadge } from '../hrmbot/document/components/DocumentStatusBadge';
import DocumentTypeBadge from '../hrmbot/document/components/DocumentTypeBadge';
import { Eye, RefreshCw, Ban, Download } from 'lucide-react';
import { t } from '@app/lib/translate';

export default function MyDocumentTable({ documents = [], onView, onReplace, onWithdraw, loading }) {
    const { formatDate } = useDateFormatter();
    const columns = [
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
            render: (row) => (
                <span className="text-xs text-gray-500 dark:text-slate-400">
                    v{row.current_version?.version_number || '—'}
                </span>
            ),
        },
        {
            key: 'submitted',
            label: t('Submitted'),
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
                        onReplace && ['rejected', 'changes_requested', 'approved'].includes(row.status) && row.document_type?.allow_replacement && { label: t('Upload New Version'), icon: RefreshCw, variant: 'info', onClick: () => onReplace(row) },
                        row.current_version && { label: t('Download'), icon: Download, href: `api/self/documents/versions/${row.current_version.id}/download` },
                        onWithdraw && ['pending_review', 'changes_requested', 'rejected'].includes(row.status) && { label: t('Withdraw'), icon: Ban, danger: true, onClick: () => onWithdraw(row) },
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
