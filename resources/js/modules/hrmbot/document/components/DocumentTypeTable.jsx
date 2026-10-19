import React from 'react';
import { DataTable } from '../../../../components/shared';
import DocumentTypeBadge from './DocumentTypeBadge';
import { Edit, Trash2 } from 'lucide-react';

export default function DocumentTypeTable({ table, onEdit, onDelete }) {
    const columns = [
        {
            key: 'name',
            label: 'Name',
            render: (row) => (
                <div>
                    <div className="font-medium text-gray-900 dark:text-slate-100">{row.name}</div>
                    {row.description && <div className="text-xs text-gray-400 dark:text-slate-500 truncate max-w-xs">{row.description}</div>}
                </div>
            ),
        },
        {
            key: 'category',
            label: 'Category',
            render: (row) => <DocumentTypeBadge category={row.category} />,
        },
        {
            key: 'required',
            label: 'Required',
            render: (row) => row.is_required
                ? <span className="text-xs font-medium text-red-600 dark:text-red-400">Yes</span>
                : <span className="text-xs text-gray-400 dark:text-slate-500">No</span>,
        },
        {
            key: 'expiry',
            label: 'Expiry',
            render: (row) => row.requires_expiry
                ? <span className="text-xs text-gray-600 dark:text-slate-300">{row.expiry_warning_days}d warning</span>
                : <span className="text-xs text-gray-400 dark:text-slate-500">—</span>,
        },
        {
            key: 'extensions',
            label: 'Allowed Files',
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
            label: 'Max Size',
            render: (row) => <span className="text-xs text-gray-600 dark:text-slate-300">{row.max_file_size_kb ? `${(row.max_file_size_kb / 1024).toFixed(0)} MB` : '—'}</span>,
        },
        {
            key: 'documents',
            label: 'Documents',
            render: (row) => <span className="text-xs text-gray-600 dark:text-slate-300">{row.documents_count ?? 0}</span>,
        },
        {
            key: 'status',
            label: 'Status',
            render: (row) => row.is_active
                ? <span className="text-xs font-medium text-green-600 dark:text-green-400">Active</span>
                : <span className="text-xs font-medium text-gray-400 dark:text-slate-500">Inactive</span>,
        },
        {
            key: 'actions',
            label: 'Actions',
            render: (row) => (
                <DataTable.ActionMenu
                    actions={[
                        onEdit && { label: 'Edit', icon: Edit, variant: 'indigo', onClick: () => onEdit(row) },
                        onDelete && {
                            label: (row.documents_count ?? 0) > 0 ? 'Delete (has documents)' : 'Delete',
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
                    label: 'Category',
                    options: ['identity', 'employment', 'education', 'tax', 'payroll', 'compliance', 'medical', 'performance', 'disciplinary', 'training', 'other'].map((value) => ({ label: value.replaceAll('_', ' '), value })),
                },
                { key: 'is_active', label: 'Status', options: [{ label: 'Active', value: '1' }, { label: 'Inactive', value: '0' }] },
            ]}
            emptyMessage="No document types found"
        />
    );
}
