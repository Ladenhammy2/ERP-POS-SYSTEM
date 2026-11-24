import React, { useState, useMemo } from 'react';
import axios from 'axios';
import { useToast } from './ToastProvider';
import { useDateFormatter } from './useDateFormatter';
import { useT } from './LocaleProvider';
import DataTable from './DataTable';
import Button from './Button';
import Modal from './Modal';
import DeleteConfirmation from './DeleteConfirmation';
import useServerTable from './useServerTable';
import { Bell, Video, CheckCheck, Check, Eye, MailOpen, Trash2, Calendar, Clock, User, MapPin, Link as LinkIcon } from 'lucide-react';

const TYPE_OPTIONS = [
    { value: 'meeting', label: t('Meeting') },
    { value: 'general', label: t('General') },
];

const STATUS_OPTIONS = [
    { value: 'unread', label: t('Unread') },
    { value: 'read', label: t('Read') },
];

export default function NotificationsPage({ onNavigateToMeeting = null }) {
    const { formatDateWithDay, formatDateTime } = useDateFormatter();
    const t = useT();
    const [actionLoading, setActionLoading] = useState(false);
    const [viewing, setViewing] = useState(null);
    const [deleting, setDeleting] = useState(null);
    const [deleteLoading, setDeleteLoading] = useState(false);
    const toast = useToast();
    const table = useServerTable('api/notifications', {
        defaultSort: 'created_at',
        defaultDir: 'desc',
        defaultPageSize: 20,
    });
    const unreadCount = table.extra.unread_count || 0;

    const handleMarkAsRead = async (id) => {
        try {
            await axios.post(`api/notifications/${id}/read`);
            table.refresh();
        } catch {
            toast.error(t('Failed to mark as read'));
        }
    };

    const handleMarkAllAsRead = async () => {
        setActionLoading(true);
        try {
            await axios.post('api/notifications/read-all');
            table.refresh();
            toast.success(t('All notifications marked as read'));
        } catch {
            toast.error(t('Failed to mark all as read'));
        } finally {
            setActionLoading(false);
        }
    };

    const handleMarkAsUnread = async (id) => {
        try {
            await axios.post(`api/notifications/${id}/unread`);
            table.refresh();
        } catch {
            toast.error(t('Failed to mark as unread'));
        }
    };

    const handleDelete = async () => {
        if (!deleting) return;
        setDeleteLoading(true);
        try {
            await axios.delete(`api/notifications/${deleting.id}`);
            table.refresh();
            toast.success(t('Notification deleted'));
            setDeleting(null);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to delete notification'));
        } finally {
            setDeleteLoading(false);
        }
    };

    const handleNotificationClick = (n) => {
        if (!n.read_at) {
            handleMarkAsRead(n.id);
        }
        if (n.data?.meeting_id && onNavigateToMeeting) {
            onNavigateToMeeting(n);
        } else {
            setViewing(n);
        }
    };

    const typeOf = (n) => (n.data?.meeting_date ? 'meeting' : 'general');
    const statusOf = (n) => (n.read_at ? 'read' : 'unread');

    const titleOf = (n) => {
        const d = n.data || {};
        const prefix = d.is_reminder
            ? (d.reminder_type === '30m' ? t('Starting in 30 min:') : d.reminder_type === '1h' ? t('Starting in 1 hour:') : t('Reminder:')) + ' '
            : '';
        return prefix + (d.title || t('Notification'));
    };

    const columns = useMemo(() => [
        {
            key: 'notification',
            label: t('Notification'),
            sortable: false,
            render: (n) => {
                const isMeeting = typeOf(n) === 'meeting';
                const isUnread = !n.read_at;
                return (
                    <div className="flex items-start gap-3">
                        <div className={`flex-shrink-0 w-9 h-9 rounded-lg flex items-center justify-center ${isMeeting ? 'bg-blue-100 dark:bg-blue-900/30' : 'bg-gray-100 dark:bg-slate-800'}`}>
                            {isMeeting
                                ? <Video className="w-4 h-4 text-blue-600 dark:text-blue-400" />
                                : <Bell className="w-4 h-4 text-gray-400" />}
                        </div>
                        <div className="min-w-0">
                            <div className="flex items-center gap-2">
                                {isUnread && <span className="w-2 h-2 rounded-full bg-indigo-500 flex-shrink-0" />}
                                <p className={`text-sm ${isUnread ? 'font-semibold text-gray-800 dark:text-white' : 'font-medium text-gray-700 dark:text-slate-300'}`}>
                                    {titleOf(n)}
                                </p>
                            </div>
                            {n.data?.message && (
                                <p className="text-xs text-gray-500 dark:text-slate-400 mt-0.5 whitespace-pre-line line-clamp-3">{n.data.message}</p>
                            )}
                            {isMeeting && (
                                <div className="mt-2 grid grid-cols-2 gap-x-4 gap-y-1 text-xs text-gray-500 dark:text-slate-400">
                                    <div className="flex items-center gap-1.5">
                                        <Calendar className="w-3.5 h-3.5" />
                                        <span>{formatDateWithDay(n.data.meeting_date) || '—'}</span>
                                    </div>
                                    <div className="flex items-center gap-1.5">
                                        <Clock className="w-3.5 h-3.5" />
                                        <span>{n.data.start_time} – {n.data.end_time}</span>
                                    </div>
                                    {n.data.organizer && (
                                        <div className="flex items-center gap-1.5">
                                            <User className="w-3.5 h-3.5" />
                                            <span>{n.data.organizer}</span>
                                        </div>
                                    )}
                                    {n.data.location && (
                                        <div className="flex items-center gap-1.5">
                                            <MapPin className="w-3.5 h-3.5" />
                                            <span className="truncate">{n.data.location}</span>
                                        </div>
                                    )}
                                    {n.data.meeting_link && (
                                        <div className="flex items-center gap-1.5">
                                            <LinkIcon className="w-3.5 h-3.5" />
                                            <a href={n.data.meeting_link} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()} className="text-blue-600 dark:text-blue-400 hover:underline truncate">
                                                {t('Join link')}
                                            </a>
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>
                );
            },
            accessor: (n) => `${titleOf(n)} ${n.data?.message || ''}`,
        },
        {
            key: 'type',
            label: t('Type'),
            sortable: false,
            render: (n) => (
                <span className={`inline-flex items-center px-2 py-0.5 text-xs font-medium rounded-full ${
                    typeOf(n) === 'meeting'
                        ? 'bg-blue-50 text-blue-600 dark:bg-blue-900/30 dark:text-blue-400'
                        : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                }`}>
                    {typeOf(n) === 'meeting' ? t('Meeting') : t('General')}
                </span>
            ),
            accessor: (n) => typeOf(n),
        },
        {
            key: 'status',
            label: t('Status'),
            sortable: false,
            render: (n) => (
                <span className={`inline-flex items-center px-2 py-0.5 text-xs font-medium rounded-full ${
                    !n.read_at
                        ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-400'
                        : 'bg-slate-100 text-slate-500 dark:bg-slate-800 dark:text-slate-400'
                }`}>
                    {!n.read_at ? t('Unread') : t('Read')}
                </span>
            ),
            accessor: (n) => statusOf(n),
        },
        { key: 'created_at', label: t('Received'), format: 'datetime', sortable: true },
    ], [formatDateWithDay, t]);

    const tableFilters = useMemo(() => [
        { key: 'type', label: t('Type'), options: TYPE_OPTIONS, accessor: (n) => typeOf(n) },
        { key: 'status', label: t('Status'), options: STATUS_OPTIONS, accessor: (n) => statusOf(n) },
    ], []);

    const rowActions = useMemo(() => [
        {
            key: 'view',
            label: t('View'),
            icon: Eye,
            onClick: (n) => setViewing(n),
        },
        {
            key: 'view-meeting',
            label: t('View Meeting'),
            icon: Video,
            variant: 'info',
            show: (n) => !!n.data?.meeting_id && !!onNavigateToMeeting,
            onClick: (n) => {
                if (!n.read_at) handleMarkAsRead(n.id);
                onNavigateToMeeting(n);
            },
        },
        {
            key: 'mark-read',
            label: t('Mark as Read'),
            icon: Check,
            variant: 'success',
            show: (n) => !n.read_at,
            onClick: (n) => handleMarkAsRead(n.id),
        },
        {
            key: 'mark-unread',
            label: t('Mark as Unread'),
            icon: MailOpen,
            variant: 'warning',
            show: (n) => !!n.read_at,
            onClick: (n) => handleMarkAsUnread(n.id),
        },
        {
            key: 'delete',
            label: t('Delete'),
            icon: Trash2,
            danger: true,
            onClick: (n) => setDeleting(n),
        },
    ], [onNavigateToMeeting, t]);

    return (
        <div className="space-y-6">
            <DataTable
                {...table.tableProps}
                title={t('Notifications')}
                columns={columns}
                searchPlaceholder="Search notifications…"
                filters={tableFilters}
                emptyMessage={t('No notifications yet.')}
                rowActions={rowActions}
                rowClassName={(n) => (!n.read_at ? 'bg-indigo-50/40 dark:bg-indigo-900/10' : '')}
                onRowClick={handleNotificationClick}
                actions={unreadCount > 0 && (
                    <Button icon={CheckCheck} size="sm" variant="secondary" loading={actionLoading} onClick={handleMarkAllAsRead}>
                        {t('Mark all read')}
                    </Button>
                )}
            />

            <Modal
                isOpen={!!viewing}
                onClose={() => setViewing(null)}
                title={t('Notification Details')}
                size="2xl"
                footer={viewing && (
                    <div className="flex justify-end gap-3">
                        {viewing.data?.meeting_id && onNavigateToMeeting && (
                            <Button
                                icon={Video}
                                size="sm"
                                onClick={() => {
                                    const n = viewing;
                                    setViewing(null);
                                    onNavigateToMeeting(n);
                                }}
                            >
                                {t('View Meeting')}
                            </Button>
                        )}
                        {!viewing.read_at && (
                            <Button
                                icon={Check}
                                size="sm"
                                variant="secondary"
                                onClick={() => {
                                    handleMarkAsRead(viewing.id);
                                    setViewing((v) => (v ? { ...v, read_at: new Date().toISOString() } : v));
                                }}
                            >
                                {t('Mark as Read')}
                            </Button>
                        )}
                    </div>
                )}
            >
                {viewing && (
                    <div className="space-y-4">
                        <div className="flex items-start gap-3">
                            <div className={`flex-shrink-0 w-10 h-10 rounded-lg flex items-center justify-center ${typeOf(viewing) === 'meeting' ? 'bg-blue-100 dark:bg-blue-900/30' : 'bg-gray-100 dark:bg-slate-800'}`}>
                                {typeOf(viewing) === 'meeting'
                                    ? <Video className="w-5 h-5 text-blue-600 dark:text-blue-400" />
                                    : <Bell className="w-5 h-5 text-gray-400" />}
                            </div>
                            <div className="min-w-0 flex-1">
                                <h4 className="text-base font-semibold text-gray-800 dark:text-white">{titleOf(viewing)}</h4>
                                <p className="text-xs text-gray-400 dark:text-slate-500 mt-0.5">
                                    {formatDateTime(viewing.created_at)} · {typeOf(viewing) === 'meeting' ? t('Meeting') : t('General')} · {viewing.read_at ? t('Read') : t('Unread')}
                                </p>
                            </div>
                        </div>
                        {viewing.data?.message && (
                            Array.isArray(viewing.data?.items) && viewing.data.items.length > 0 ? (
                                <div className="space-y-3">
                                    <p className="text-sm text-gray-600 dark:text-slate-300">
                                        {viewing.data.message.split('\n')[0]}
                                    </p>
                                    <div className="border border-gray-200 dark:border-slate-700 rounded-lg overflow-hidden">
                                        <div className="max-h-96 overflow-y-auto">
                                            <table className="min-w-full divide-y divide-gray-200 dark:divide-slate-700">
                                                <thead className="bg-gray-50 dark:bg-slate-800 sticky top-0">
                                                    <tr>
                                                        <th className="px-3 py-2 text-right text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase w-10">#</th>
                                                        <th className="px-3 py-2 text-left text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase">{t('Product')}</th>
                                                        <th className="px-3 py-2 text-right text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase">{t('In Stock')}</th>
                                                        <th className="px-3 py-2 text-right text-xs font-semibold text-gray-500 dark:text-slate-400 uppercase">{t('Reorder Level')}</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-gray-100 dark:divide-slate-800 bg-white dark:bg-slate-900">
                                                    {viewing.data.items.map((item, i) => (
                                                        <tr key={i} className="hover:bg-gray-50 dark:hover:bg-slate-800/50">
                                                            <td className="px-3 py-2 text-xs text-gray-400 dark:text-slate-500 text-right">{i + 1}</td>
                                                            <td className="px-3 py-2 text-sm text-gray-700 dark:text-slate-300">{item.name}</td>
                                                            <td className="px-3 py-2 text-sm text-right font-medium text-red-600 dark:text-red-400">{item.qty}</td>
                                                            <td className="px-3 py-2 text-sm text-right text-gray-600 dark:text-slate-400">{item.total}</td>
                                                        </tr>
                                                    ))}
                                                </tbody>
                                            </table>
                                        </div>
                                    </div>
                                </div>
                            ) : (
                                <p className="text-sm text-gray-600 dark:text-slate-300 whitespace-pre-line bg-gray-50 dark:bg-slate-800/50 rounded-lg p-3">
                                    {viewing.data.message}
                                </p>
                            )
                        )}
                        {typeOf(viewing) === 'meeting' && (
                            <div className="grid grid-cols-2 gap-3 text-sm text-gray-600 dark:text-slate-300">
                                <div className="flex items-center gap-2">
                                    <Calendar className="w-4 h-4 text-gray-400" />
                                    <span>{formatDateWithDay(viewing.data.meeting_date) || '—'}</span>
                                </div>
                                <div className="flex items-center gap-2">
                                    <Clock className="w-4 h-4 text-gray-400" />
                                    <span>{viewing.data.start_time} – {viewing.data.end_time}</span>
                                </div>
                                {viewing.data.organizer && (
                                    <div className="flex items-center gap-2">
                                        <User className="w-4 h-4 text-gray-400" />
                                        <span>{viewing.data.organizer}</span>
                                    </div>
                                )}
                                {viewing.data.location && (
                                    <div className="flex items-center gap-2">
                                        <MapPin className="w-4 h-4 text-gray-400" />
                                        <span>{viewing.data.location}</span>
                                    </div>
                                )}
                                {viewing.data.meeting_link && (
                                    <div className="flex items-center gap-2 sm:col-span-2">
                                        <LinkIcon className="w-4 h-4 text-gray-400" />
                                        <a href={viewing.data.meeting_link} target="_blank" rel="noopener noreferrer" className="text-blue-600 dark:text-blue-400 hover:underline break-all">
                                            {viewing.data.meeting_link}
                                        </a>
                                    </div>
                                )}
                            </div>
                        )}
                    </div>
                )}
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                title={t('Delete notification?')}
                message="Are you sure you want to delete this notification? This action cannot be undone."
                confirmText="Delete"
                loading={deleteLoading}
                onConfirm={handleDelete}
                onCancel={() => setDeleting(null)}
            />
        </div>
    );
}
