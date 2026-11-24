import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { RefreshCw, Eye } from 'lucide-react';
import { DataTable, Modal, Button, FormLabel, useToast, useServerTable, useDateFormatter, useT } from '@shared';
import { canImplied } from '../permissions';

const STATUS_STYLES = {
    queued: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    sending: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    sent: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    failed: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

export default function LogsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const CHANNEL_LABELS = { email: t('Email'), sms: t('SMS'), whatsapp: t('WhatsApp'), in_app: t('In-App'), push: t('Mobile Push') };
    const STATUS_LABELS = { queued: t('Queued'), sending: t('Sending'), sent: t('Sent'), failed: t('Failed') };
    const CHANNEL_OPTIONS = [
        { value: 'email', label: CHANNEL_LABELS.email },
        { value: 'sms', label: CHANNEL_LABELS.sms },
        { value: 'whatsapp', label: CHANNEL_LABELS.whatsapp },
        { value: 'in_app', label: CHANNEL_LABELS.in_app },
        { value: 'push', label: CHANNEL_LABELS.push },
    ];
    const STATUS_OPTIONS = [
        { value: 'queued', label: STATUS_LABELS.queued },
        { value: 'sending', label: STATUS_LABELS.sending },
        { value: 'sent', label: STATUS_LABELS.sent },
        { value: 'failed', label: STATUS_LABELS.failed },
    ];
    const { formatDateTime } = useDateFormatter();
    const canManage = canImplied(permissions, 'notifications.manage');
    const logsTable = useServerTable('notifications/api/logs', {
        defaultSort: 'created_at',
        defaultDir: 'desc',
    });
    const [viewing, setViewing] = useState(null);
    const [resending, setResending] = useState(null);

    const resend = async (row) => {
        setResending(row.id);
        try {
            await axios.post(`notifications/api/logs/${row.id}/resend`);
            toast.success(t('Notification re-queued'));
            logsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Resend failed'));
        } finally {
            setResending(null);
        }
    };

    const columns = useMemo(() => [
        { key: 'created_at', label: t('Date'), format: 'datetime', sortable: true },
        { key: 'channel', label: t('Channel'), render: (row) => (
            <span className="text-xs font-medium px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-700 text-slate-700 dark:text-slate-300">
                {CHANNEL_LABELS[row.channel] || row.channel}
            </span>
        ) },
        { key: 'template_for', label: t('Trigger'), sortable: true },
        { key: 'recipient', label: t('Recipient'), accessor: (row) => row.recipient_name || row.recipient_address || '' },
        { key: 'subject', label: t('Subject') },
        { key: 'status', label: t('Status'), render: (row) => (
            <span className={`text-xs font-medium px-2 py-0.5 rounded-full ${STATUS_STYLES[row.status] || ''}`}>
                {STATUS_LABELS[row.status] || row.status}
            </span>
        ) },
    ], [t]);

    const tableFilters = useMemo(() => [
        { key: 'channel', label: t('Channel'), options: CHANNEL_OPTIONS, accessor: (row) => row.channel },
        { key: 'status', label: t('Status'), options: STATUS_OPTIONS, accessor: (row) => row.status },
    ], [t]);

    const rowActions = useMemo(() => {
        const actions = [
            { key: 'view', label: t('View'), icon: Eye, onClick: (row) => setViewing(row) },
        ];
        if (canManage) {
            actions.push({
                key: 'resend',
                label: t('Resend'),
                icon: RefreshCw,
                onClick: (row) => resend(row),
                disabled: (row) => resending === row.id,
            });
        }
        return actions;
    }, [canManage, resending, logsTable, t]);

    return (
        <div className="space-y-6">
            <DataTable
                title={t('Delivery Logs')}
                columns={columns}
                permissions={permissions}
                {...logsTable.tableProps}
                searchable
                exportable
                searchPlaceholder={t('Search recipient or subject…')}
                filters={tableFilters}
                exportFilename="notification-logs"
                emptyMessage={t('No notifications sent yet.')}
                rowActions={rowActions}
                actions={<Button icon={RefreshCw} size="sm" variant="secondary" onClick={() => logsTable.refresh()}>{t('Refresh')}</Button>}
            />

            <Modal isOpen={!!viewing} onClose={() => setViewing(null)} title={t('Notification — {channel}', { channel: CHANNEL_LABELS[viewing?.channel] || viewing?.channel || '' })} size="lg">
                {viewing && (
                    <div className="space-y-4">
                        <div className="grid grid-cols-2 gap-4 text-sm">
                            <div><FormLabel>{t('Recipient')}</FormLabel><p className="mt-1 text-slate-800 dark:text-slate-200">{viewing.recipient_name || viewing.recipient_address}</p></div>
                            <div><FormLabel>{t('Address')}</FormLabel><p className="mt-1 text-slate-800 dark:text-slate-200">{viewing.recipient_address}</p></div>
                            <div><FormLabel>{t('Trigger')}</FormLabel><p className="mt-1 font-mono text-xs text-slate-800 dark:text-slate-200">{viewing.template_for}</p></div>
                            <div><FormLabel>{t('Status')}</FormLabel><p className={`mt-1 inline-block text-xs font-medium px-2 py-0.5 rounded-full ${STATUS_STYLES[viewing.status] || ''}`}>{STATUS_LABELS[viewing.status] || viewing.status}</p></div>
                            <div><FormLabel>{t('Sent')}</FormLabel><p className="mt-1 text-slate-800 dark:text-slate-200">{formatDateTime(viewing.created_at)}</p></div>
                        </div>
                        {viewing.subject && <div><FormLabel>{t('Subject')}</FormLabel><p className="mt-1 text-sm text-slate-800 dark:text-slate-200">{viewing.subject}</p></div>}
                        <div>
                            <FormLabel>{t('Message')}</FormLabel>
                            {viewing.channel === 'email' ? (
                                /* Sandboxed iframe: bodies are sanitized server-side, but stored
                                   bodies predate that and override bodies are user-controlled —
                                   raw HTML in-page would run script inside the viewer's session. */
                                <iframe
                                    title={t('Message body')}
                                    sandbox=""
                                    srcDoc={viewing.message_body}
                                    className="mt-1 border border-gray-200 dark:border-slate-700 rounded-lg bg-white w-full h-64"
                                />
                            ) : (
                                <pre className="mt-1 p-3 border border-gray-200 dark:border-slate-700 rounded-lg bg-slate-50 dark:bg-slate-800 text-sm whitespace-pre-wrap text-slate-800 dark:text-slate-200">{viewing.message_body}</pre>
                            )}
                        </div>
                        {viewing.error_message && (
                            <div className="p-3 rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800">
                                <FormLabel>{t('Error')}</FormLabel>
                                <p className="mt-1 text-sm text-red-700 dark:text-red-300">{viewing.error_message}</p>
                            </div>
                        )}
                    </div>
                )}
            </Modal>
        </div>
    );
}
