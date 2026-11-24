import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Mail, MessageSquare } from 'lucide-react';
import { useToast, Button, FormContainer, FormSection, FormLabel, useCompanySettings, useT } from '../../../components/shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function GatewaysSettingsPage({ readOnly = false }) {
    const { company, refresh, loading: settingsLoading } = useCompanySettings();
    const [settings, setSettings] = useState({ email_gateway_config: {}, sms_gateway_config: {} });
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    useEffect(() => {
        if (company) {
            setSettings({
                email_gateway_config: company.email_gateway_config || {},
                sms_gateway_config: company.sms_gateway_config || {},
            });
        }
    }, [company]);

    const cfgField = (cfgKey, field, label, type = 'text') => (
        <div>
            <FormLabel>{t(label)}</FormLabel>
            <input
                type={type}
                value={settings?.[cfgKey]?.[field] ?? ''}
                onChange={(e) => setSettings({
                    ...settings,
                    [cfgKey]: { ...(settings?.[cfgKey] || {}), [field]: e.target.value },
                })}
                className={`${inputCls} mt-1.5`}
            />
        </div>
    );

    const saveSettings = async () => {
        if (!company) return;
        setSaving(true);
        try {
            // Only send secrets when the operator actually typed new values —
            // the API never echoes them back.
            const payload = { name: company.name };
            for (const key of ['email_gateway_config', 'sms_gateway_config']) {
                const cfg = { ...(settings[key] || {}) };
                for (const secret of ['password', 'api_key', 'api_secret', 'token']) {
                    if (cfg[secret] === '' || cfg[secret] === undefined) delete cfg[secret];
                }
                payload[key] = cfg;
            }
            await axios.put(`api/companies/${company.id}`, payload);
            toast.success(t('Gateway settings saved'));
            await refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save gateway settings'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={t('Gateways')}
            description={t('Configure the email and SMS gateways used for notifications and integrations.')}
            loading={settingsLoading}
        >
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <fieldset disabled={readOnly} className="contents">
                <FormSection title={t('Email Gateway')} icon={Mail} columns={1}>
                    <p className="text-xs text-slate-500">{t('From-overrides for outgoing mail — SMTP itself comes from the app\u2019s mail config (.env).')}</p>
                    {cfgField('email_gateway_config', 'from_address', 'From Address', 'email')}
                    {cfgField('email_gateway_config', 'from_name', 'From Name')}
                    {cfgField('email_gateway_config', 'reply_to', 'Reply-To', 'email')}
                </FormSection>
                <FormSection title={t('SMS Gateway')} icon={MessageSquare} columns={1}>
                    <p className="text-xs text-slate-500">{t('Generic HTTP gateway — the dispatcher POSTs {payload} JSON to this endpoint.', { payload: '{to, message}' })}</p>
                    {cfgField('sms_gateway_config', 'endpoint', 'Endpoint URL')}
                    {cfgField('sms_gateway_config', 'api_key', 'API Key (leave blank to keep)', 'password')}
                    {cfgField('sms_gateway_config', 'sender_id', 'Sender ID')}
                </FormSection>
                </fieldset>
                {!readOnly && (
                    <div className="lg:col-span-2 flex justify-end">
                        <Button variant="primary" size="sm" onClick={saveSettings} disabled={saving || !company}>
                            {saving ? t('Saving…') : t('Save')}
                        </Button>
                    </div>
                )}
            </div>
        </FormContainer>
    );
}
