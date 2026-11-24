import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Send } from 'lucide-react';
import Modal from './Modal';
import Button from './Button';
import FormLabel from './FormLabel';
import { useToast } from './ToastProvider';
import { useT } from './LocaleProvider';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const CHANNELS = [
    { key: 'email', label: t('Email') },
    { key: 'sms', label: t('SMS') },
    { key: 'whatsapp', label: t('WhatsApp') },
    { key: 'in_app', label: t('In-App (staff)') },
    { key: 'push', label: t('Mobile Push (staff)') },
];

/**
 * Manual "Send Notification" modal — talks to the Notifications module's
 * notifications/api/preview + notifications/api/send endpoints.
 *
 * Only render this when the module is enabled (enabledModules includes
 * 'Notifications') — the endpoints 404 when the folder is removed, so the
 * parent guards with useEnabledModules().
 *
 * Props:
 *   isOpen, onClose
 *   trigger       — template key, e.g. 'new_sale'
 *   documentType  — 'sale' | 'purchase_order' | 'proforma' | 'quotation' | ...
 *   documentId    — row id
 *   title         — modal heading
 *   canOverride   — holder of notifications.override (exact-match): may edit
 *                   recipient/subject/bodies. Without it the fields lock —
 *                   the server 403s any deviation from the template preview.
 */
export default function SendNotificationModal({ isOpen, onClose, trigger, documentType, documentId, title = 'Send Notification', canOverride = false }) {
    const toast = useToast();
    const t = useT();
    const [loading, setLoading] = useState(false);
    const [sending, setSending] = useState(false);
    const [channels, setChannels] = useState(['email']);
    const [email, setEmail] = useState('');
    const [phone, setPhone] = useState('');
    const [subject, setSubject] = useState('');
    const [bodies, setBodies] = useState({});
    const [activeChannel, setActiveChannel] = useState('email');

    useEffect(() => {
        if (!isOpen || !documentId) return;

        setLoading(true);
        axios.post('notifications/api/preview', {
            trigger,
            document_type: documentType,
            document_id: documentId,
        }).then(({ data }) => {
            const b = data.bodies || {};
            setBodies({
                email: b.email?.body || '',
                sms: b.sms?.body || '',
                whatsapp: b.whatsapp?.body || '',
                in_app: b.in_app?.body || '',
                push: b.push?.body || '',
            });
            setSubject(b.email?.subject || b.in_app?.subject || '');
            setEmail(data.recipient?.email || '');
            setPhone(data.recipient?.phone || '');

            // Pre-check the channels whose auto-send flags are on.
            const tpl = data.template;
            const pre = CHANNELS.filter((c) => tpl?.[`auto_send_${c.key}`]).map((c) => c.key);
            setChannels(pre.length ? pre : ['in_app']);
            setActiveChannel(pre[0] || 'in_app');
        }).catch((e) => {
            toast.error(e.response?.data?.message || t('Preview failed'));
            onClose?.();
        }).finally(() => setLoading(false));
    }, [isOpen, documentId, trigger, documentType]);

    const toggleChannel = (key) =>
        setChannels((cs) => cs.includes(key) ? cs.filter((c) => c !== key) : [...cs, key]);

    const send = async () => {
        setSending(true);
        try {
            const { data } = await axios.post('notifications/api/send', {
                trigger,
                document_type: documentType,
                document_id: documentId,
                channels,
                email: email || undefined,
                phone: phone || undefined,
                subject: subject || undefined,
                bodies,
            });
            toast.success(data.message || t('Notification queued'));
            onClose?.();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Send failed'));
        } finally {
            setSending(false);
        }
    };

    return (
        <Modal isOpen={isOpen} onClose={onClose} title={title} size="lg">
            {loading ? (
                <div className="py-10 text-center text-sm text-slate-500 dark:text-slate-400">{t('Loading preview…')}</div>
            ) : (
                <div className="space-y-4">
                    <div>
                        <FormLabel>{t('Channels')}</FormLabel>
                        <div className="flex flex-wrap gap-3 mt-1.5">
                            {CHANNELS.map((c) => (
                                <label key={c.key} className="inline-flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 cursor-pointer">
                                    <input type="checkbox" checked={channels.includes(c.key)} onChange={() => toggleChannel(c.key)} />
                                    {t(c.label)}
                                </label>
                            ))}
                        </div>
                    </div>

                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <FormLabel>{t('Recipient Email')}</FormLabel>
                            <input type="email" className={`${inputCls} mt-1.5`} value={email} onChange={(e) => setEmail(e.target.value)}
                                disabled={!canOverride} placeholder={t('customer@example.com')} />
                        </div>
                        <div>
                            <FormLabel>{t('Recipient Phone (SMS/WhatsApp)')}</FormLabel>
                            <input className={`${inputCls} mt-1.5`} value={phone} onChange={(e) => setPhone(e.target.value)}
                                disabled={!canOverride} placeholder={t('+255…')} />
                        </div>
                    </div>

                    <div>
                        <FormLabel>{t('Subject')}</FormLabel>
                        <input className={`${inputCls} mt-1.5`} value={subject} onChange={(e) => setSubject(e.target.value)}
                            disabled={!canOverride} />
                    </div>

                    <div>
                        <FormLabel>{t('Message')}</FormLabel>
                        <div className="flex gap-1 mt-1.5 mb-2 border-b border-gray-200 dark:border-slate-700">
                            {channels.map((key) => (
                                <button key={key} type="button" onClick={() => setActiveChannel(key)}
                                    className={`px-3 py-1.5 text-xs font-medium border-b-2 -mb-px ${activeChannel === key ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400' : 'border-transparent text-slate-500'}`}>
                                    {t(CHANNELS.find((c) => c.key === key)?.label || '')}
                                </button>
                            ))}
                        </div>
                        {channels.length === 0 ? (
                            <p className="text-xs text-slate-400">{t('Select at least one channel.')}</p>
                        ) : (
                            <textarea rows={6} className={inputCls} key={activeChannel}
                                value={bodies[activeChannel] || ''}
                                disabled={!canOverride}
                                onChange={(e) => setBodies((b) => ({ ...b, [activeChannel]: e.target.value }))} />
                        )}
                    </div>

                    <div className="flex justify-end gap-2">
                        <Button variant="secondary" onClick={onClose}>{t('Cancel')}</Button>
                        <Button icon={Send} loading={sending} disabled={channels.length === 0} onClick={send}>{t('Send')}</Button>
                    </div>
                </div>
            )}
        </Modal>
    );
}
