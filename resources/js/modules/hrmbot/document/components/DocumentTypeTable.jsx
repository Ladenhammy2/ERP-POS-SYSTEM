import React from 'react';
import { DataTable, useT } from '../../../../components/shared';
import DocumentTypeBadge from './DocumentTypeBadge';
import { Edit, Trash2 } from 'lucide-react';

export default function DocumentTypeTable({ table, onEdit, onDelete }) {
    const t = useT();
    const columns = [
        {
            key: 'name',
            label: t('Name'),
            render: (row) => (
                <div>
                    <div className="font-medium text-gray-900 dark:text-slate-100">{row.name}</div>
                    {row.description && <div className="text-xs text-gray-400 dark:text-slate-500 truncate max-w-xs">{row.description}</div>}
                </div>
            ),
        },
        {
            key: 'category',
            label: t('Category'),
            render: (row) => <DocumentTypeBadge category={row.category} />,
        },
        {
            key: 'required',
            label: t('Required'),
            render: (row) => row.is_required
                ? <span className="text-xs font-medium text-red-600 dark:text-red-400">{t('Yes')}</span>
                : <span className="text-xs text-gray-400 dark:text-slate-500">{t('No')}</span>,
        },
        {
            key: 'expiry',
            label: t('Expiry'),
            render: (row) => row.requires_expiry
                ? <span className="text-xs text-gray-600 dark:text-slate-300">{t('{d}d warning', { d: row.expiry_warning_days })}</span>
                : <span className="text-xs text-gray-400 dark:text-slate-500">—</span>,
        },
        {
            key: 'extensions',
            label: t('Allowed Files'),
            render: (row) => (
                <div className="flex flex-wrap gap-1">
                    {(row.allowed_extensions || []).map((ext) => (
                        <span key={ext} className="px-1.5 py-0.5 text-xs bg-gray-100 dark:bg-slate-700 text-gray-600 dark:text-slate-300 rounded">
                            {ext}
                        </span>
                    ))}
                </div>
            ),
        },
        {
            key: 'max_size',
            label: t('Max Size'),
            render: (row) => <span className="text-xs text-gray-600 dark:text-slate-300">{row.max_file_size_kb ? `${(row.max_file_size_kb / 1024).toFixed(0)} MB` : '—'}</span>,
        },
        {
            key: 'documents',
            label: t('Documents'),
            render: (row) => <span className="text-xs text-gray-600 dark:text-slate-300">{row.documents_count ?? 0}</span>,
        },
        {
            key: 'status',
            label: t('Status'),
            render: (row) => row.is_active
                ? <span className="text-xs font-medium text-green-600 dark:text-green-400">{t('Active')}</span>
                : <span className="text-xs font-medium text-gray-400 dark:text-slate-500">{t('Inactive')}</span>,
        },
        {
            key: 'actions',
            label: t('Actions'),
            render: (row) => (
                <DataTable.ActionMenu
                    actions={[
                        onEdit && { label: t('Edit'), icon: Edit, variant: 'indigo', onClick: () => onEdit(row) },
                        onDelete && {
                            label: (row.documents_count ?? 0) > 0 ? t('Delete (has documents)') : t('Delete'),
                            icon: Trash2,
                            danger: true,
                            disabled: (row.documents_count ?? 0) > 0,
                            onClick: () => onDelete(row),
                        },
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
            exportFilename="document-types"
            filters={[
                {
                    key: 'category',
                    label: t('Category'),
                    options: ['identity', 'employment', 'education', 'tax', 'payroll', 'compliance', 'medical', 'performance', 'disciplinary', 'training', 'other'].map((value) => ({ label: t(value.replaceAll('_', ' ')), value })),
                },
                { key: 'is_active', label: t('Status'), options: [{ label: t('Active'), value: '1' }, { label: t('Inactive'), value: '0' }] },
            ]}
            emptyMessage={t('No document types found')}
        />
    );
}
