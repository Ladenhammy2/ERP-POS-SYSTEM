import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { BRANCH_FILTER, USER_FILTER } from '../../../../components/shared';
import { Pencil, Trash2, Plus, Eye } from 'lucide-react';
import { getCategoryMeta, getStatusMeta, getLocationMeta } from './activityConstants';
import { useT } from '../../../../components/shared';

export default function ActivityTable({ table, onEdit, onDelete, onAdd, onView }) {
    const t = useT();
    const { formatDate, formatTime } = useDateFormatter();
    const [itemToDelete, setItemToDelete] = useState(null);
    const [deleting, setDeleting] = useState(null);

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const columns = [
        {
            key: 'title',
            label: t('Title'),
            sortable: true,
            render: (row) => (
                <div>
                    <div className="font-medium text-gray-800 dark:text-slate-200">{row.title}</div>
                    {row.description && (
                        <div className="text-xs text-gray-400 dark:text-slate-500 truncate max-w-xs">{row.description}</div>
                    )}
                </div>
            ),
        },
        {
            key: 'category',
            label: t('Category'),
            sortable: true,
            render: (row) => {
                const cat = getCategoryMeta(row.category);
                const Icon = cat.icon;
                return (
                    <span className={`inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-medium ${cat.color}`}>
                        <Icon className="w-3.5 h-3.5" />
                        {t(cat.label)}
                    </span>
                );
            },
        },
        {
            key: 'start_datetime',
            label: t('Date & Time'),
            sortable: true,
            render: (row) => (
                <div className="text-sm">
                    <div className="text-gray-700 dark:text-slate-300">
                        {formatDate(row.start_datetime) || '—'}
                    </div>
                    <div className="text-xs text-gray-400 dark:text-slate-500">
                        {row.start_datetime ? formatTime(row.start_datetime) : ''}
                        {' – '}
                        {row.end_datetime ? formatTime(row.end_datetime) : ''}
                    </div>
                </div>
            ),
        },
        {
            key: 'location_type',
            label: t('Location'),
            sortable: true,
            render: (row) => {
                const loc = getLocationMeta(row.location_type);
                const Icon = loc.icon;
                return (
                    <span className="inline-flex items-center gap-1.5 text-sm text-gray-700 dark:text-slate-300">
                        <Icon className="w-3.5 h-3.5" />
                        {t(loc.label)}
                    </span>
                );
            },
        },
        {
            key: 'participants',
            label: t('Participants'),
            sortable: false,
            render: (row) => {
                const attending = (row.participants || []).filter((p) => p.rsvp_status === 'Attending').length;
                const capacity = row.max_capacity || '∞';
                return (
                    <span className="text-sm text-gray-700 dark:text-slate-300">
                        {attending} / {capacity}
                    </span>
                );
            },
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => {
                const st = getStatusMeta(row.status);
                return (
                    <span className={`inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium ${st.color}`}>
                        {t(st.label)}
                    </span>
                );
            },
        },
        {
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            render: (row) => (
                <DataTable.ActionMenu
                    row={row}
                    actions={[
                        {
                            label: t('View'),
                            icon: Eye,
                            onClick: () => onView?.(row),
                        },
                        {
                            label: t('Edit'),
                            icon: Pencil,
                            variant: 'indigo',
                            onClick: () => onEdit?.(row),
                        },
                        {
                            label: t('Delete'),
                            icon: Trash2,
                            variant: 'danger',
                            disabled: deleting === row.id,
                            onClick: () => setItemToDelete(row),
                        },
                    ]}
                />
            ),
        },
    ];

    return (
        <>
            <DataTable
                title={t('Activities')}
                columns={columns}
                {...table.tableProps}
                searchable
                exportFilename="activities"
                filters={[
                    BRANCH_FILTER,
                    {
                        key: 'category',
                        label: t('Category'),
                        options: ['TeamBuilding', 'Wellness', 'CSR', 'Social', 'Workshop', 'Training'].map((value) => ({ label: t(value), value })),
                    },
                    {
                        key: 'location_type',
                        label: t('Location'),
                        options: ['InPerson', 'Virtual', 'Hybrid'].map((value) => ({ label: t(value), value })),
                    },
                    {
                        key: 'status',
                        label: t('Status'),
                        options: ['Draft', 'Published', 'Ongoing', 'Completed', 'Cancelled'].map((value) => ({ label: t(value), value })),
                    },
                    { ...USER_FILTER, key: 'organizer_user_id', label: t('Organizer') },
                ]}
                emptyMessage={t('No activities found.')}
                actions={
                    <Button onClick={onAdd} icon={Plus} variant="primary">
                        {t('Add Activity')}
                    </Button>
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete "{name}"?', { name: itemToDelete.title })}
                    message={t('Are you sure you want to delete this activity? This action cannot be undone.')}
                    onConfirm={handleConfirmDelete}
                    onCancel={() => setItemToDelete(null)}
                    loading={deleting === itemToDelete?.id}
                />
            )}
        </>
    );
}
