import React, { useState } from 'react';
import DataTable from '../../../../components/shared/DataTable';
import DeleteConfirmation from '../../../../components/shared/DeleteConfirmation';
import Button from '../../../../components/shared/Button';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { USER_FILTER } from '../../../../components/shared';
import { Pencil, Trash2, Plus, Eye, PauseCircle, PlayCircle, CheckCircle2, XCircle } from 'lucide-react';
import { StatusBadge, TypeBadge } from './meetingStatus';
import { useT } from '../../../../components/shared';

const TRANSITIONABLE = ['scheduled', 'started', 'postponed'];

export default function MeetingTable({ table, onEdit, onDelete, onAdd, onView, onTransition, permissions = [] }) {
    const t = useT();
    const { formatDateWithDay, formatWallTime } = useDateFormatter();
    const [itemToDelete, setItemToDelete] = useState(null);
    const [itemToCancel, setItemToCancel] = useState(null);
    const [deleting, setDeleting] = useState(null);

    const handleConfirmDelete = async () => {
        if (!itemToDelete) return;
        setDeleting(itemToDelete.id);
        await onDelete?.(itemToDelete);
        setDeleting(null);
        setItemToDelete(null);
    };

    const handleConfirmCancel = async () => {
        if (!itemToCancel) return;
        setDeleting(itemToCancel.id);
        await onTransition?.(itemToCancel, 'cancel');
        setDeleting(null);
        setItemToCancel(null);
    };

    const canEdit = permissions.includes('meetings.edit');

    const rowActions = [
        {
            label: t('View'),
            icon: Eye,
            onClick: (row) => onView?.(row),
        },
        {
            label: t('Edit'),
            icon: Pencil,
            show: canEdit,
            onClick: (row) => onEdit?.(row),
        },
        {
            label: t('Postpone'),
            icon: PauseCircle,
            show: canEdit,
            disabled: (row) => row.status !== 'scheduled',
            onClick: (row) => onTransition?.(row, 'postpone'),
        },
        {
            label: t('Resume'),
            icon: PlayCircle,
            show: canEdit,
            disabled: (row) => row.status !== 'postponed',
            onClick: (row) => onTransition?.(row, 'resume'),
        },
        {
            label: t('Mark Completed'),
            icon: CheckCircle2,
            show: canEdit,
            disabled: (row) => !TRANSITIONABLE.includes(row.status),
            onClick: (row) => onTransition?.(row, 'complete'),
        },
        {
            label: t('Cancel Meeting'),
            icon: XCircle,
            danger: true,
            show: canEdit,
            disabled: (row) => !TRANSITIONABLE.includes(row.status) || deleting === row.id,
            onClick: (row) => setItemToCancel(row),
        },
        {
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            show: permissions.includes('meetings.delete'),
            disabled: (row) => deleting === row.id,
            onClick: (row) => setItemToDelete(row),
        },
    ];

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
            key: 'meeting_date',
            label: t('Date'),
            sortable: true,
            render: (row) => (
                <div className="text-sm">
                    <div className="text-gray-700 dark:text-slate-300">{formatDateWithDay(row.meeting_date) || '—'}</div>
                    <div className="text-xs text-gray-400 dark:text-slate-500">{formatWallTime(row.start_time)} – {formatWallTime(row.end_time)}</div>
                </div>
            ),
        },
        {
            key: 'type',
            label: t('Type'),
            sortable: true,
            render: (row) => <TypeBadge type={row.type} />,
        },
        {
            key: 'organizer',
            label: t('Organizer'),
            sortable: false,
            render: (row) => (
                <span className="text-sm text-gray-700 dark:text-slate-300">
                    {row.organizer?.name || '—'}
                </span>
            ),
        },
        {
            key: 'location',
            label: t('Location / Link'),
            sortable: false,
            render: (row) => (
                <div className="text-sm">
                    {row.type === 'virtual' ? (
                        row.meeting_link ? (
                            <a href={row.meeting_link} target="_blank" rel="noopener noreferrer" className="text-indigo-600 dark:text-indigo-400 hover:underline truncate max-w-[200px] inline-block">
                                {row.meeting_link}
                            </a>
                        ) : <span className="text-gray-400">—</span>
                    ) : (
                        <span className="text-gray-700 dark:text-slate-300">{row.location || '—'}</span>
                    )}
                </div>
            ),
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: true,
            render: (row) => <StatusBadge status={row.status} />,
        },
        {
            key: 'actions',
            label: t('Actions'),
            sortable: false,
            render: (row) => <DataTable.ActionMenu actions={rowActions} row={row} />,
        },
    ];

    return (
        <>
            <DataTable
                title={t('Meetings')}
                columns={columns}
                {...table.tableProps}
                searchable
                exportFilename="meetings"
                filters={[
                    { key: 'status', label: t('Status'), options: ['scheduled', 'completed', 'cancelled', 'postponed'].map((value) => ({ label: t(value), value })) },
                    { key: 'type', label: t('Type'), options: ['physical', 'virtual', 'hybrid'].map((value) => ({ label: t(value), value })) },
                    { ...USER_FILTER, key: 'organizer_user_id', label: t('Organizer') },
                ]}
                emptyMessage={t('No meetings scheduled yet.')}
                actions={
                    permissions.includes('meetings.create') && (
                        <Button onClick={onAdd} icon={Plus} variant="primary">
                            {t('Add Meeting')}
                        </Button>
                    )
                }
            />
            {!!itemToDelete && (
                <DeleteConfirmation
                    isOpen={!!itemToDelete}
                    title={t('Delete "{name}"?', { name: itemToDelete.title })}
                    message={t('Are you sure you want to delete this meeting? This action cannot be undone.')}
                    onConfirm={handleConfirmDelete}
                    onCancel={() => setItemToDelete(null)}
                    loading={deleting === itemToDelete?.id}
                />
            )}
            {!!itemToCancel && (
                <DeleteConfirmation
                    isOpen={!!itemToCancel}
                    title={t('Cancel "{name}"?', { name: itemToCancel.title })}
                    message={t('Cancel this meeting? It will be marked as cancelled and will no longer start automatically.')}
                    onConfirm={handleConfirmCancel}
                    onCancel={() => setItemToCancel(null)}
                    loading={deleting === itemToCancel?.id}
                />
            )}
        </>
    );
}
