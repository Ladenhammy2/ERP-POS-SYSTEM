import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Save, Mail, Send } from 'lucide-react';
import { Button, FormLabel, useToast, useT } from '@shared';
import { canImplied } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const Card = ({ title, children }) => (
    <div className="bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-700 rounded-xl p-5 space-y-4">
        <h3 className="text-sm font-semibold text-slate-800 dark:text-slate-100">{title}</h3>
        {children}
    </div>
);

export default function SettingsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const canManage = canImplied(permissions, 'notifications.manage');
    const [form, setForm] = useState(null);
    const [internalUsers, setInternalUsers] = useState([]);
    const [saving, setSaving] = useState(false);
    const [testEmail, setTestEmail] = useState('');
    const [testing, setTesting] = useState(false);

    const load = useCallback(async () => {
        try {
            const { data } = await axios.get('notifications/api/settings');
            const s = data.data || {};
            setForm({
                email_mode: s.email_mode || 'system',
                email_from_name: s.email_from_name || '',
                email_from_address: s.email_from_address || '',
                smtp_config: s.smtp_config || {},
                sms_config: s.sms_config || {},
                whatsapp_config: s.whatsapp_config || {},
                internal_recipient_ids: s.internal_recipient_ids || [],
                low_stock_schedule: s.low_stock_schedule || 'hourly',
                daily_summary_time: s.daily_summary_time || '21:00',
                expiry_alert_schedule: s.expiry_alert_schedule || 'daily',
                expiry_alert_days: s.expiry_alert_days ?? 30,
            });
            setInternalUsers(data.internal_users || []);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to load settings'));
        }
    }, []);

    useEffect(() => { load(); }, [load]);

    const setCfg = (key, field, value) =>
        setForm((f) => ({ ...f, [key]: { ...(f[key] || {}), [field]: value } }));

    const save = async () => {
        setSaving(true);
        try {
            await axios.put('notifications/api/settings', form);
            toast.success(t('Notification settings saved'));
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setSaving(false);
        }
    };

    const sendTest = async () => {
        setTesting(true);
        try {
            const { data } = await axios.post('notifications/api/settings/test-email', { email: testEmail });
            toast.success(data.message || t('Test email sent'));
        } catch (e) {
            toast.error(e.response?.data?.message || t('Test email failed'));
        } finally {
            setTesting(false);
        }
    };

    if (!form) {
        return <div className="py-12 text-center text-sm text-slate-500 dark:text-slate-400">{t('Loading settings…')}</div>;
    }

    return (
        <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <Card title={t('Email')}>
                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Mailer')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.email_mode}
                            onChange={(e) => setForm({ ...form, email_mode: e.target.value })}>
                            <option value="system">{t('System default mailer')}</option>
                            <option value="custom">{t('Custom SMTP')}</option>
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('From Name')}</FormLabel>
                        <input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.email_from_name}
                            onChange={(e) => setForm({ ...form, email_from_name: e.target.value })} placeholder={form.email_mode === 'system' ? t('System default') : ''} />
                    </div>
                    <div className="col-span-2">
                        <FormLabel>{t('From Address')}</FormLabel>
                        <input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.email_from_address}
                            onChange={(e) => setForm({ ...form, email_from_address: e.target.value })} placeholder="notifications@example.com" />
                    </div>
                </div>

                {form.email_mode === 'custom' && (
                    <div className="grid grid-cols-2 gap-4 pt-2 border-t border-gray-100 dark:border-slate-800">
                        <div><FormLabel>{t('SMTP Host')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.smtp_config.host || ''} onChange={(e) => setCfg('smtp_config', 'host', e.target.value)} /></div>
                        <div><FormLabel>{t('Port')}</FormLabel><input type="number" className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.smtp_config.port || ''} onChange={(e) => setCfg('smtp_config', 'port', e.target.value)} /></div>
                        <div>
                            <FormLabel>{t('Encryption')}</FormLabel>
                            <select className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.smtp_config.encryption || 'tls'} onChange={(e) => setCfg('smtp_config', 'encryption', e.target.value)}>
                                <option value="tls">TLS</option><option value="ssl">SSL</option><option value="none">{t('None')}</option>
                            </select>
                        </div>
                        <div><FormLabel>{t('Username')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.smtp_config.username || ''} onChange={(e) => setCfg('smtp_config', 'username', e.target.value)} /></div>
                        <div className="col-span-2"><FormLabel>{t('Password')}</FormLabel><input type="password" className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.smtp_config.password || ''} onChange={(e) => setCfg('smtp_config', 'password', e.target.value)} /></div>
                    </div>
                )}

                <div className="flex items-end gap-3 pt-2 border-t border-gray-100 dark:border-slate-800">
                    <div className="flex-1">
                        <FormLabel>{t('Send Test Email')}</FormLabel>
                        <input type="email" className={`${inputCls} mt-1.5`} disabled={!canManage} value={testEmail}
                            onChange={(e) => setTestEmail(e.target.value)} placeholder="you@example.com" />
                    </div>
                    <Button icon={Send} size="sm" variant="secondary" disabled={!canManage || !testEmail} loading={testing} onClick={sendTest}>{t('Send Test')}</Button>
                </div>
            </Card>

            <Card title={t('SMS Gateway')}>
                <div className="grid grid-cols-2 gap-4">
                    <div className="col-span-2"><FormLabel>{t('Gateway URL')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.sms_config.url || ''} onChange={(e) => setCfg('sms_config', 'url', e.target.value)} placeholder="https://sms.provider.com/api/send" /></div>
                    <div>
                        <FormLabel>{t('Method')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.sms_config.method || 'post'} onChange={(e) => setCfg('sms_config', 'method', e.target.value)}>
                            <option value="post">POST</option><option value="get">GET</option>
                        </select>
                    </div>
                    <div><FormLabel>{t('Sender ID')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.sms_config.sender_id || ''} onChange={(e) => setCfg('sms_config', 'sender_id', e.target.value)} /></div>
                    <div><FormLabel>{t('To Param')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.sms_config.to_param || 'to'} onChange={(e) => setCfg('sms_config', 'to_param', e.target.value)} /></div>
                    <div><FormLabel>{t('Message Param')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.sms_config.message_param || 'message'} onChange={(e) => setCfg('sms_config', 'message_param', e.target.value)} /></div>
                    <div className="col-span-2"><FormLabel>{t('Authorization Header (optional)')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.sms_config.headers?.Authorization || ''} onChange={(e) => setCfg('sms_config', 'headers', { ...(form.sms_config.headers || {}), Authorization: e.target.value })} placeholder="Bearer …" /></div>
                </div>
            </Card>

            <Card title={t('WhatsApp Gateway')}>
                <div className="grid grid-cols-2 gap-4">
                    <div className="col-span-2"><FormLabel>{t('API URL')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.whatsapp_config.url || ''} onChange={(e) => setCfg('whatsapp_config', 'url', e.target.value)} placeholder="https://wa.provider.com/api/send" /></div>
                    <div><FormLabel>{t('Token / Key')}</FormLabel><input type="password" className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.whatsapp_config.token || ''} onChange={(e) => setCfg('whatsapp_config', 'token', e.target.value)} /></div>
                    <div><FormLabel>{t('Instance ID')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.whatsapp_config.instance_id || ''} onChange={(e) => setCfg('whatsapp_config', 'instance_id', e.target.value)} /></div>
                    <div><FormLabel>{t('Phone Param')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.whatsapp_config.phone_param || 'phone'} onChange={(e) => setCfg('whatsapp_config', 'phone_param', e.target.value)} /></div>
                    <div><FormLabel>{t('Message Param')}</FormLabel><input className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.whatsapp_config.body_param || 'message'} onChange={(e) => setCfg('whatsapp_config', 'body_param', e.target.value)} /></div>
                </div>
            </Card>

            <Card title={t('Internal Recipients & Schedules')}>
                <div>
                    <FormLabel>{t('Internal alert recipients')}</FormLabel>
                    <p className="text-xs text-slate-500 dark:text-slate-400 mb-2">{t('Users who receive low-stock and daily-summary alerts. Empty = company admins + notification managers.')}</p>
                    <div className="mt-1.5 max-h-44 overflow-y-auto border border-gray-200 dark:border-slate-700 rounded-lg divide-y divide-gray-100 dark:divide-slate-800">
                        {internalUsers.length === 0 && (
                            <p className="px-3 py-2 text-xs text-slate-400">{t('No users found for this company.')}</p>
                        )}
                        {internalUsers.map((u) => {
                            const checked = form.internal_recipient_ids.includes(u.id);
                            return (
                                <label key={u.id} className={`flex items-center gap-2.5 px-3 py-2 text-sm text-slate-700 dark:text-slate-300 ${canManage ? 'cursor-pointer hover:bg-slate-50 dark:hover:bg-slate-800/50' : 'opacity-60'}`}>
                                    <input type="checkbox" disabled={!canManage} checked={checked}
                                        onChange={(e) => setForm({
                                            ...form,
                                            internal_recipient_ids: e.target.checked
                                                ? [...form.internal_recipient_ids, u.id]
                                                : form.internal_recipient_ids.filter((id) => id !== u.id),
                                        })} />
                                    <span className="flex-1">{u.name}</span>
                                    <span className="text-xs text-slate-400">{u.email}</span>
                                </label>
                            );
                        })}
                    </div>
                </div>
                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Low-stock schedule')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.low_stock_schedule} onChange={(e) => setForm({ ...form, low_stock_schedule: e.target.value })}>
                            <option value="hourly">{t('Hourly')}</option><option value="daily">{t('Daily (at summary time)')}</option><option value="weekly">{t('Weekly (Mon at summary time)')}</option><option value="off">{t('Off')}</option>
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Daily summary time')}</FormLabel>
                        <input type="time" className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.daily_summary_time} onChange={(e) => setForm({ ...form, daily_summary_time: e.target.value })} />
                    </div>
                    <div>
                        <FormLabel>{t('Expiry alert schedule')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.expiry_alert_schedule} onChange={(e) => setForm({ ...form, expiry_alert_schedule: e.target.value })}>
                            <option value="hourly">{t('Hourly')}</option><option value="daily">{t('Daily (at summary time)')}</option><option value="weekly">{t('Weekly (Mon at summary time)')}</option><option value="off">{t('Off')}</option>
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Expiry alert window (days)')}</FormLabel>
                        <input type="number" min="1" max="365" className={`${inputCls} mt-1.5`} disabled={!canManage} value={form.expiry_alert_days} onChange={(e) => setForm({ ...form, expiry_alert_days: e.target.value })} />
                    </div>
                </div>
            </Card>

            {canManage && (
                <div className="lg:col-span-2 flex justify-end">
                    <Button icon={Save} loading={saving} onClick={save}>{t('Save Settings')}</Button>
                </div>
            )}
        </div>
    );
}
