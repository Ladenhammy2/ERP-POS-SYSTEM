import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { ChevronDown, ChevronRight, Save, Tag } from 'lucide-react';
import { Button, FormLabel, RichTextEditor, useToast, useT } from '@shared';
import { canImplied } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';



function Toggle({ checked, onChange, disabled, label }) {
    return (
        <label className={`inline-flex items-center gap-2 text-xs font-medium ${disabled ? 'opacity-50' : 'cursor-pointer'}`}>
            <button
                type="button"
                disabled={disabled}
                onClick={() => onChange(!checked)}
                className={`relative w-9 h-5 rounded-full transition-colors ${checked ? 'bg-indigo-600' : 'bg-slate-300 dark:bg-slate-600'}`}
            >
                <span className={`absolute top-0.5 left-0.5 w-4 h-4 rounded-full bg-white transition-transform ${checked ? 'translate-x-4' : ''}`} />
            </button>
            {label}
        </label>
    );
}

export default function TemplatesPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const AUDIENCE_LABELS = {
        customer: t('Customer Notifications'),
        supplier: t('Supplier Notifications'),
        internal: t('Internal / Staff Notifications'),
    };
    const CHANNELS = [
        { key: 'email', label: t('Email'), flag: 'auto_send_email', bodyField: 'email_body' },
        { key: 'sms', label: t('SMS'), flag: 'auto_send_sms', bodyField: 'sms_body' },
        { key: 'whatsapp', label: t('WhatsApp'), flag: 'auto_send_whatsapp', bodyField: 'whatsapp_body' },
        { key: 'in_app', label: t('In-App'), flag: 'auto_send_in_app', bodyField: 'in_app_body' },
        { key: 'push', label: t('Mobile Push'), flag: 'auto_send_push', bodyField: 'in_app_body' },
    ];
    const TRIGGER_LABELS = {
        new_sale: t('New Sale'),
        sale_payment_received: t('Sale Payment Received'),
        sale_return: t('Sales Return'),
        completed_sale_edited: t('Completed Sale Edited'),
        proforma_sent: t('Proforma Sent'),
        quotation_sent: t('Quotation Sent'),
        statement_ledger: t('Statement Ledger'),
        purchase_order: t('New Purchase Order'),
        purchase_payment_paid: t('Purchase Payment Paid'),
        low_stock_alert: t('Low Stock Alert'),
        expiry_alert: t('Batch Expiry Alert'),
        daily_sales_summary: t('Daily Sales Summary'),
        security_alert: t('Security Alert'),
    };
    const canManage = canImplied(permissions, 'notifications.manage');
    const [templates, setTemplates] = useState([]);
    const [loading, setLoading] = useState(true);
    const [openKey, setOpenKey] = useState(null);
    const [drafts, setDrafts] = useState({});
    const [saving, setSaving] = useState(null);
    // Last-focused body field receives clicked tags: { trigger, field }
    const lastFocus = useRef(null);

    const load = useCallback(async () => {
        setLoading(true);
        try {
            const { data } = await axios.get('notifications/api/templates');
            setTemplates(data.data || []);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to load templates'));
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => { load(); }, [load]);

    const grouped = useMemo(() => {
        const groups = { customer: [], supplier: [], internal: [] };
        templates.forEach((tpl) => (groups[tpl.audience] || groups.customer).push(tpl));
        return groups;
    }, [templates]);

    const draftFor = (tpl) => drafts[tpl.template_for] || {
        email_subject: tpl.email_subject || '',
        email_body: tpl.email_body || '',
        sms_body: tpl.sms_body || '',
        whatsapp_body: tpl.whatsapp_body || '',
        in_app_title: tpl.in_app_title || '',
        in_app_body: tpl.in_app_body || '',
        auto_send_email: !!tpl.auto_send_email,
        auto_send_sms: !!tpl.auto_send_sms,
        auto_send_whatsapp: !!tpl.auto_send_whatsapp,
        auto_send_in_app: !!tpl.auto_send_in_app,
        auto_send_push: !!tpl.auto_send_push,
        is_active: tpl.is_active !== false,
    };

    const setDraft = (key, patch) =>
        setDrafts((d) => ({ ...d, [key]: { ...draftFor(templates.find((tpl) => tpl.template_for === key) || {}), ...d[key], ...patch } }));

    const insertTag = (tpl, tag) => {
        const target = lastFocus.current?.trigger === tpl.template_for ? lastFocus.current.field : 'email_body';
        const current = draftFor(tpl)[target] || '';
        setDraft(tpl.template_for, { [target]: current + tag });
    };

    const save = async (tpl) => {
        setSaving(tpl.template_for);
        try {
            await axios.put(`notifications/api/templates/${tpl.template_for}`, draftFor(tpl));
            toast.success(t('{label} template saved', { label: tpl.label }));
            setDrafts((d) => { const next = { ...d }; delete next[tpl.template_for]; return next; });
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setSaving(null);
        }
    };

    const focusTracker = (key, field) => ({
        onFocus: () => { lastFocus.current = { trigger: key, field }; },
    });

    if (loading) {
        return <div className="py-12 text-center text-sm text-slate-500 dark:text-slate-400">{t('Loading templates…')}</div>;
    }

    return (
        <div className="space-y-8">
            {Object.entries(AUDIENCE_LABELS).map(([audience, heading]) => (
                <div key={audience} className="space-y-3">
                    <h3 className="text-sm font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400">{heading}</h3>
                    <div className="space-y-2">
                        {grouped[audience].map((tpl) => {
                            const open = openKey === tpl.template_for;
                            const draft = draftFor(tpl);
                            const enabledChannels = CHANNELS.filter((c) => draft[c.flag]).map((c) => c.label);

                            return (
                                <div key={tpl.template_for} className="bg-white dark:bg-slate-900 border border-gray-200 dark:border-slate-700 rounded-xl overflow-hidden">
                                    <button
                                        onClick={() => setOpenKey(open ? null : tpl.template_for)}
                                        className="w-full flex items-center gap-3 px-4 py-3 text-left hover:bg-slate-50 dark:hover:bg-slate-800/50"
                                    >
                                        {open ? <ChevronDown className="w-4 h-4 text-slate-400" /> : <ChevronRight className="w-4 h-4 text-slate-400" />}
                                        <span className="flex-1 font-medium text-sm text-slate-800 dark:text-slate-100">{TRIGGER_LABELS[tpl.template_for] || tpl.label}</span>
                                        {!draft.is_active && <span className="text-xs px-2 py-0.5 rounded-full bg-slate-100 dark:bg-slate-700 text-slate-500">{t('Disabled')}</span>}
                                        {enabledChannels.length > 0 && (
                                            <span className="text-xs text-slate-500 dark:text-slate-400">{t('Auto:')} {enabledChannels.join(', ')}</span>
                                        )}
                                    </button>

                                    {open && (
                                        <div className="border-t border-gray-200 dark:border-slate-700 p-4 grid grid-cols-1 lg:grid-cols-4 gap-4">
                                            <div className="lg:col-span-3 space-y-4">
                                                <div className="flex flex-wrap gap-4 items-center">
                                                    {CHANNELS.map((c) => (
                                                        <Toggle key={c.key} disabled={!canManage} checked={draft[c.flag]}
                                                            onChange={(v) => setDraft(tpl.template_for, { [c.flag]: v })}
                                                            label={t('Auto-send {channel}', { channel: c.label })} />
                                                    ))}
                                                    <Toggle disabled={!canManage} checked={draft.is_active}
                                                        onChange={(v) => setDraft(tpl.template_for, { is_active: v })}
                                                        label={t('Template active')} />
                                                </div>

                                                <div>
                                                    <FormLabel>{t('Email Subject')}</FormLabel>
                                                    <input className={`${inputCls} mt-1.5`} disabled={!canManage}
                                                        value={draft.email_subject}
                                                        onChange={(e) => setDraft(tpl.template_for, { email_subject: e.target.value })}
                                                        {...focusTracker(tpl.template_for, 'email_subject')} />
                                                </div>

                                                <div>
                                                    <FormLabel>{t('Email Body (HTML)')}</FormLabel>
                                                    <div className="mt-1.5" onFocusCapture={() => { lastFocus.current = { trigger: tpl.template_for, field: 'email_body' }; }}>
                                                        <RichTextEditor value={draft.email_body} minHeight="140px"
                                                            onChange={canManage ? (v) => setDraft(tpl.template_for, { email_body: v }) : undefined} />
                                                    </div>
                                                </div>

                                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                    <div>
                                                        <FormLabel>{t('SMS Body')}</FormLabel>
                                                        <textarea rows={3} className={`${inputCls} mt-1.5`} disabled={!canManage}
                                                            value={draft.sms_body}
                                                            onChange={(e) => setDraft(tpl.template_for, { sms_body: e.target.value })}
                                                            {...focusTracker(tpl.template_for, 'sms_body')} />
                                                    </div>
                                                    <div>
                                                        <FormLabel>{t('WhatsApp Body')}</FormLabel>
                                                        <textarea rows={3} className={`${inputCls} mt-1.5`} disabled={!canManage}
                                                            value={draft.whatsapp_body}
                                                            onChange={(e) => setDraft(tpl.template_for, { whatsapp_body: e.target.value })}
                                                            {...focusTracker(tpl.template_for, 'whatsapp_body')} />
                                                    </div>
                                                </div>

                                                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                                                    <div>
                                                        <FormLabel>{t('In-App / Push Title')}</FormLabel>
                                                        <input className={`${inputCls} mt-1.5`} disabled={!canManage}
                                                            value={draft.in_app_title}
                                                            onChange={(e) => setDraft(tpl.template_for, { in_app_title: e.target.value })}
                                                            {...focusTracker(tpl.template_for, 'in_app_title')} />
                                                    </div>
                                                    <div className="md:col-span-2">
                                                        <FormLabel>{t('In-App / Push Body')}</FormLabel>
                                                        <textarea rows={2} className={`${inputCls} mt-1.5`} disabled={!canManage}
                                                            value={draft.in_app_body}
                                                            onChange={(e) => setDraft(tpl.template_for, { in_app_body: e.target.value })}
                                                            {...focusTracker(tpl.template_for, 'in_app_body')} />
                                                    </div>
                                                </div>

                                                {canManage && (
                                                    <div className="flex justify-end">
                                                        <Button icon={Save} size="sm" loading={saving === tpl.template_for} onClick={() => save(tpl)}>
                                                            {t('Save Template')}
                                                        </Button>
                                                    </div>
                                                )}
                                            </div>

                                            {/* Available tags */}
                                            <div className="border-l border-gray-200 dark:border-slate-700 pl-4">
                                                <p className="text-xs font-semibold uppercase tracking-wide text-slate-500 dark:text-slate-400 mb-2 flex items-center gap-1.5">
                                                    <Tag className="w-3.5 h-3.5" /> {t('Available Tags')}
                                                </p>
                                                <p className="text-xs text-slate-400 mb-2">{t('Click to append to the last-focused field.')}</p>
                                                <div className="flex flex-wrap gap-1.5">
                                                    {(tpl.available_tags || []).map((tag) => (
                                                        <button key={tag} type="button" disabled={!canManage}
                                                            onClick={() => insertTag(tpl, tag)}
                                                            className="text-xs font-mono px-2 py-1 rounded bg-indigo-50 dark:bg-indigo-900/30 text-indigo-700 dark:text-indigo-300 hover:bg-indigo-100 dark:hover:bg-indigo-900/50 disabled:opacity-50">
                                                            {tag}
                                                        </button>
                                                    ))}
                                                </div>
                                            </div>
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                </div>
            ))}
        </div>
    );
}
