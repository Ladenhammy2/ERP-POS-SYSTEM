import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Eye, Pencil, Trash2, Rocket, BarChart, Megaphone, Filter, MessageSquare, CalendarClock, Inbox, XCircle } from 'lucide-react';
import {
    DataTable, Modal, Button, DeleteConfirmation, FilterDropdown,
    useToast, fetchAllPages, useServerTable, useDateFormatter, FormLabel, FormSection,
    useIdempotentSubmit, useT,
} from '@shared';
import { canImplied } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const STATUS_BADGE = {
    draft: 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
    scheduled: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    processing: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    completed: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    failed: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const EMPTY_FORM = {
    name: '', campaign_type: 'email', target_type: 'all_leads', target_filter: {},
    subject: '', message_body: '', scheduled_at: '', launch: false,
};

export default function CampaignsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const TARGET_LABEL = {
        all_leads: t('All Leads'), all_customers: t('All Customers'), source_wise: t('By Source'),
        life_stage_wise: t('By Life Stage'), custom_group: t('Custom Group'),
    };
    const STATUS_LABELS = {
        draft: t('Draft'), scheduled: t('Scheduled'), processing: t('Processing'),
        completed: t('Completed'), failed: t('Failed'),
    };
    const DELIVERY_LABELS = {
        pending: t('Pending'), queued: t('Queued'), sent: t('Sent'),
        delivered: t('Delivered'), failed: t('Failed'), bounced: t('Bounced'),
    };
    const { formatDateTime } = useDateFormatter();
    const canManage = canImplied(permissions, 'crm.campaigns.manage');
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const [meta, setMeta] = useState({ sources: [], lifeStages: [] });
    const [contacts, setContacts] = useState([]);
    const campaignsTable = useServerTable('crm/api/campaigns');
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(null);
    const [analytics, setAnalytics] = useState(null);
    const [logsModal, setLogsModal] = useState(null);

    useEffect(() => {
        axios.get('crm/api/contacts/meta').then((r) => setMeta(r.data.data || {})).catch(() => {});
        fetchAllPages('crm/api/contacts').then((rows) => setContacts(rows)).catch(() => {});
    }, []);

    const openForm = (campaign = null) => {
        setEditing(campaign);
        setForm(campaign ? {
            name: campaign.name,
            campaign_type: campaign.campaign_type,
            target_type: campaign.target_type,
            target_filter: campaign.target_filter || {},
            subject: campaign.subject || '',
            message_body: campaign.message_body,
            scheduled_at: (campaign.scheduled_at || '').replace(' ', 'T').slice(0, 16),
            launch: false,
        } : EMPTY_FORM);
        setFormOpen(true);
    };

    const save = () => guard(async () => {
        setSaving(true);
        const payload = {
            ...form,
            scheduled_at: form.scheduled_at ? form.scheduled_at.replace('T', ' ') : null,
        };
        try {
            if (editing) {
                await axios.put(`crm/api/campaigns/${editing.id}`, payload);
                toast.success(t('Campaign updated'));
            } else {
                const res = await axios.post('crm/api/campaigns', { ...payload, client_request_id: requestId() });
                toast.success(res.data.message || t('Campaign created'));
                rotateRequestId();
            }
            setFormOpen(false);
            campaignsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to save campaign'));
        } finally {
            setSaving(false);
        }
    });

    const launch = async (campaign) => {
        try {
            const res = await axios.post(`crm/api/campaigns/${campaign.id}/launch`);
            toast.success(res.data.message || t('Campaign launched'));
            campaignsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Launch failed'));
        }
    };

    const cancel = async (campaign) => {
        try {
            const res = await axios.post(`crm/api/campaigns/${campaign.id}/cancel`);
            toast.success(res.data.message || t('Campaign cancelled'));
            campaignsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Cancel failed'));
        }
    };

    const openAnalytics = async (campaign) => {
        try {
            const res = await axios.get(`crm/api/campaigns/${campaign.id}/analytics`);
            setAnalytics(res.data.data);
        } catch (e) {
            toast.error(t('Failed to load analytics'));
        }
    };

    const openLogs = async (campaign) => {
        try {
            const res = await axios.get(`crm/api/campaigns/${campaign.id}`);
            setLogsModal(res.data);
        } catch (e) {
            toast.error(t('Failed to load delivery log'));
        }
    };

    const destroy = async () => {
        try {
            await axios.delete(`crm/api/campaigns/${deleting.id}`);
            toast.success(t('Campaign deleted'));
            setDeleting(null);
            campaignsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Delete failed'));
        }
    };

    const columns = useMemo(() => [
        { key: 'name', label: t('Name'), render: (r) => <span className="font-medium whitespace-nowrap">{r.name}</span> },
        { key: 'campaign_type', label: t('Type'), sortable: true, className: 'text-center', render: (r) => (
            <span className="inline-flex px-2 py-0.5 rounded-full text-xs font-medium uppercase bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300">{r.campaign_type}</span>
        ) },
        { key: 'target_type', label: t('Audience'), render: (r) => <span className="text-xs whitespace-nowrap">{TARGET_LABEL[r.target_type] || r.target_type}</span> },
        { key: 'total_recipients', label: t('Recipients'), className: 'text-right', render: (r) => <span className="text-xs font-medium">{r.total_recipients ?? 0}</span> },
        { key: 'sent_count', label: t('Sent'), className: 'text-right', render: (r) => <span className="text-xs text-green-600 font-medium">{r.sent_count ?? 0}</span> },
        { key: 'failed_count', label: t('Failed'), className: 'text-right', render: (r) => <span className="text-xs text-red-600 font-medium">{r.failed_count ?? 0}</span> },
        { key: 'pending_count', label: t('Pending'), className: 'text-right', render: (r) => <span className="text-xs text-amber-600 font-medium">{r.pending_count ?? 0}</span> },
        { key: 'status', label: t('Status'), sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${STATUS_BADGE[r.status] || ''}`}>{STATUS_LABELS[r.status] || r.status}</span>
        ) },
        { key: 'scheduled_at', label: t('Scheduled'), render: (r) => <span className="text-xs whitespace-nowrap">{r.scheduled_at ? formatDateTime(r.scheduled_at) : '—'}</span> },
    ], [formatDateTime, t]);

    const rowActions = useMemo(() => [
        { label: t('Analytics'), icon: BarChart, onClick: openAnalytics },
        { label: t('Delivery Log'), icon: Eye, onClick: openLogs },
        ...(canManage ? [
            { label: t('Launch'), icon: Rocket, show: (r) => ['draft', 'scheduled'].includes(r.status), onClick: launch },
            { label: t('Cancel Schedule'), icon: XCircle, show: (r) => r.status === 'scheduled', onClick: cancel },
            { label: t('Edit'), icon: Pencil, show: (r) => ['draft', 'scheduled'].includes(r.status), onClick: (r) => openForm(r) },
            { label: t('Delete'), icon: Trash2, danger: true, show: (r) => r.status === 'draft', onClick: (r) => setDeleting(r) },
        ] : []),
    ], [canManage, t]);

    const filterConfig = useMemo(() => [
        { key: 'status', label: t('Status'), options: Object.keys(STATUS_LABELS).map((s) => ({ value: s, label: STATUS_LABELS[s] })) },
        { key: 'campaign_type', label: t('Type'), options: [{ value: 'email', label: t('Email') }, { value: 'sms', label: t('SMS') }] },
    ], []);

    const toggleFilterId = (key, id) => {
        const current = form.target_filter?.[key] || [];
        const next = current.includes(id) ? current.filter((x) => x !== id) : [...current, id];
        setForm({ ...form, target_filter: { ...(form.target_filter || {}), [key]: next } });
    };

    const contactName = (c) => `${c.first_name || ''} ${c.last_name || ''}`.trim() || c.company_name || `#${c.id}`;

    return (
        <div className="space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Campaigns')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Email & SMS campaigns — dispatched in batches by the scheduler')}</p>
                </div>
                {canManage && <Button icon={Plus} onClick={() => openForm()}>{t('New Campaign')}</Button>}
            </div>

            <FilterDropdown variant="section" storageKey="crm:campaign-filters" filters={filterConfig} values={campaignsTable.filterValues} onChange={campaignsTable.onFilterChange} onClear={() => campaignsTable.onFilterChange({})} />

            <DataTable
                title={t('Campaigns')}
                columns={columns}
                {...campaignsTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="crm-campaigns"
                emptyMessage={t('No campaigns yet.')}
                rowActions={rowActions}
                showAddedOn={false}
            />

            {/* Create/Edit */}
            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? t('Edit Campaign') : t('New Campaign')} size="lg">
                <div className="space-y-6">
                    <FormSection title={t('Campaign Details')} icon={Megaphone}>
                        <div className="sm:col-span-2">
                            <FormLabel>{t('Name')} *</FormLabel>
                            <input value={form.name} onChange={(e) => setForm({ ...form, name: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        <div>
                            <FormLabel>{t('Channel')} *</FormLabel>
                            <select value={form.campaign_type} onChange={(e) => setForm({ ...form, campaign_type: e.target.value })}
                                className={`${inputCls} mt-1.5`}>
                                <option value="email">{t('Email')}</option>
                                <option value="sms">{t('SMS')}</option>
                            </select>
                        </div>
                        <div>
                            <FormLabel>{t('Audience')} *</FormLabel>
                            <select value={form.target_type} onChange={(e) => setForm({ ...form, target_type: e.target.value, target_filter: {} })}
                                className={`${inputCls} mt-1.5`}>
                                {Object.entries(TARGET_LABEL).map(([v, l]) => <option key={v} value={v}>{t(l)}</option>)}
                            </select>
                        </div>
                    </FormSection>

                    {form.target_type !== 'all_leads' && form.target_type !== 'all_customers' && (
                        <FormSection title={t('Audience Filter')} icon={Filter} columns={1}>
                            {form.target_type === 'source_wise' && (
                                <div>
                                    <FormLabel>{t('Sources')}</FormLabel>
                                    <div className="flex flex-wrap gap-2 mt-1.5">
                                        {(meta.sources || []).map((s) => {
                                            const active = (form.target_filter?.source_ids || []).includes(s.id);
                                            return (
                                                <button key={s.id} type="button" onClick={() => toggleFilterId('source_ids', s.id)}
                                                    className={`px-2.5 py-1 rounded-full text-xs border ${active ? 'bg-indigo-600 text-white border-indigo-600' : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300'}`}>
                                                    {s.name}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}
                            {form.target_type === 'life_stage_wise' && (
                                <div>
                                    <FormLabel>{t('Life Stages')}</FormLabel>
                                    <div className="flex flex-wrap gap-2 mt-1.5">
                                        {(meta.lifeStages || []).map((s) => {
                                            const active = (form.target_filter?.life_stage_ids || []).includes(s.id);
                                            return (
                                                <button key={s.id} type="button" onClick={() => toggleFilterId('life_stage_ids', s.id)}
                                                    className={`px-2.5 py-1 rounded-full text-xs border ${active ? 'bg-indigo-600 text-white border-indigo-600' : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300'}`}>
                                                    {s.name}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}
                            {form.target_type === 'custom_group' && (
                                <div>
                                    <FormLabel>{t('Contacts')}</FormLabel>
                                    <div className="flex flex-wrap gap-2 max-h-32 overflow-y-auto mt-1.5">
                                        {contacts.map((c) => {
                                            const active = (form.target_filter?.contact_ids || []).includes(c.id);
                                            return (
                                                <button key={c.id} type="button" onClick={() => toggleFilterId('contact_ids', c.id)}
                                                    className={`px-2.5 py-1 rounded-full text-xs border ${active ? 'bg-indigo-600 text-white border-indigo-600' : 'border-slate-200 dark:border-slate-700 text-slate-600 dark:text-slate-300'}`}>
                                                    {contactName(c)}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            )}
                        </FormSection>
                    )}

                    <FormSection title={t('Message')} icon={MessageSquare} columns={1}>
                        {form.campaign_type === 'email' && (
                            <div>
                                <FormLabel>{t('Subject')} *</FormLabel>
                                <input value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })}
                                    className={`${inputCls} mt-1.5`} />
                            </div>
                        )}
                        <div>
                            <FormLabel>{t('Message')} *</FormLabel>
                            <textarea value={form.message_body} onChange={(e) => setForm({ ...form, message_body: e.target.value })} rows={5}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                    </FormSection>

                    <FormSection title={t('Schedule')} icon={CalendarClock}>
                        <div>
                            <FormLabel>{t('Schedule For')}</FormLabel>
                            <input type="datetime-local" value={form.scheduled_at} onChange={(e) => setForm({ ...form, scheduled_at: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        {!editing && (
                            <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 self-end pb-1.5">
                                <input type="checkbox" checked={form.launch} onChange={(e) => setForm({ ...form, launch: e.target.checked })} />
                                {t('Launch immediately')} {form.scheduled_at ? t('(at scheduled time)') : ''}
                            </label>
                        )}
                    </FormSection>

                    <div className="flex justify-end gap-2">
                        <Button variant="danger_outline" size="sm" onClick={() => setFormOpen(false)}>{t('Cancel')}</Button>
                        <Button variant="primary" size="sm" onClick={save} disabled={saving}>
                            {saving ? t('Saving…') : editing ? t('Update Campaign') : t('Create Campaign')}
                        </Button>
                    </div>
                </div>
            </Modal>

            {/* Analytics */}
            <Modal isOpen={!!analytics} onClose={() => setAnalytics(null)} title={analytics?.campaign?.name || t('Analytics')} size="sm">
                {analytics && (
                    <FormSection title={t('Delivery Summary')} icon={BarChart} columns={2}>
                        {[
                            [t('Total'), analytics.total, 'text-slate-800 dark:text-slate-200'],
                            [t('Sent'), analytics.sent, 'text-green-600'],
                            [t('Pending'), analytics.pending, 'text-amber-600'],
                            [t('Failed'), analytics.failed + analytics.bounced, 'text-red-600'],
                        ].map(([label, value, cls]) => (
                            <div key={label} className="bg-white dark:bg-slate-800 border border-slate-200 dark:border-slate-700 rounded-lg p-3 text-center">
                                <div className={`text-2xl font-bold ${cls}`}>{value}</div>
                                <div className="text-xs text-slate-500">{label}</div>
                            </div>
                        ))}
                    </FormSection>
                )}
            </Modal>

            {/* Delivery log */}
            <Modal isOpen={!!logsModal} onClose={() => setLogsModal(null)} title={t('Delivery Log')} size="lg">
                {logsModal && (
                    <FormSection title={t('Recipients')} icon={Inbox} columns={1}>
                        <ul className="divide-y divide-slate-200 dark:divide-slate-700 max-h-96 overflow-y-auto text-sm">
                            {(logsModal.logs || []).map((log) => (
                                <li key={log.id} className="py-2 flex items-center justify-between gap-3">
                                    <div className="min-w-0">
                                        <p className="font-medium truncate">{contactName(log.contact)}</p>
                                        <p className="text-xs text-slate-400 truncate">{log.recipient_address}{log.error_message ? ` — ${log.error_message}` : ''}</p>
                                    </div>
                                    <span className={`shrink-0 inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${
                                        log.delivery_status === 'sent' ? 'bg-green-100 text-green-700' :
                                        log.delivery_status === 'pending' ? 'bg-amber-100 text-amber-700' : 'bg-red-100 text-red-700'
                                    }`}>{DELIVERY_LABELS[log.delivery_status] || log.delivery_status}</span>
                                </li>
                            ))}
                        </ul>
                    </FormSection>
                )}
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={destroy}
                itemName={deleting?.name || ''}
            />
        </div>
    );
}
