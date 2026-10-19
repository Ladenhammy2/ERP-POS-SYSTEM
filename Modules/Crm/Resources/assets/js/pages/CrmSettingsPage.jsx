import React, { useCallback, useEffect, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2, SlidersHorizontal, MapPin, GitBranch, Tags, Plug, Mail, MessageSquare } from 'lucide-react';
import { DataTable, Modal, Button, DeleteConfirmation, useToast, FormLabel, FormSection, AsyncSelect } from '@shared';

const SECTIONS = [
    { key: 'general', label: 'General', icon: SlidersHorizontal },
    { key: 'sources', label: 'Lead Sources', icon: MapPin },
    { key: 'stages', label: 'Life Stages', icon: GitBranch },
    { key: 'categories', label: 'Follow-up Categories', icon: Tags },
    { key: 'gateways', label: 'Gateways', icon: Plug },
];

export default function CrmSettingsPage() {
    const toast = useToast();
    const [section, setSection] = useState('general');
    const [settings, setSettings] = useState(null);
    const [meta, setMeta] = useState({ sources: [], lifeStages: [], categories: [] });
    const [saving, setSaving] = useState(false);
    const [itemForm, setItemForm] = useState(null); // {kind, id?, name, ...}
    const [deleting, setDeleting] = useState(null); // {kind, id, name}

    const load = useCallback(async () => {
        try {
            const [settingsRes, metaRes] = await Promise.all([
                axios.get('crm/api/settings'),
                axios.get('crm/api/contacts/meta'),
            ]);
            const s = settingsRes.data.data || {};
            setSettings({
                default_lead_source_id: s.default_lead_source_id || '',
                default_life_stage_id: s.default_life_stage_id || '',
                auto_assign_leads: !!s.auto_assign_leads,
                assignment_mode: s.assignment_mode || 'round_robin',
                contact_retention_days: s.contact_retention_days ?? '',
                email_gateway_config: s.email_gateway_config || {},
                sms_gateway_config: s.sms_gateway_config || {},
            });
            setMeta(metaRes.data.data || { sources: [], lifeStages: [], categories: [] });
        } catch (e) {
            toast.error('Failed to load CRM settings');
        }
    }, [toast]);

    useEffect(() => { load(); }, [load]);

    const saveSettings = async () => {
        setSaving(true);
        try {
            // Only send secrets when the operator actually typed new values —
            // the API never echoes them back.
            const payload = { ...settings };
            // Empty retention input means "never anonymize".
            payload.contact_retention_days = settings.contact_retention_days === '' ? null : settings.contact_retention_days;
            for (const key of ['email_gateway_config', 'sms_gateway_config']) {
                const cfg = { ...(payload[key] || {}) };
                for (const secret of ['password', 'api_key', 'api_secret', 'token']) {
                    if (cfg[secret] === '' || cfg[secret] === undefined) delete cfg[secret];
                }
                payload[key] = cfg;
            }
            await axios.put('crm/api/settings', payload);
            toast.success('Settings saved');
        } catch (e) {
            toast.error(e.response?.data?.message || 'Failed to save settings');
        } finally {
            setSaving(false);
        }
    };

    const kindConfig = {
        source: { url: 'sources', fields: [{ key: 'name', label: 'Name *' }, { key: 'description', label: 'Description' }] },
        stage: { url: 'life-stages', fields: [{ key: 'name', label: 'Name *' }, { key: 'display_order', label: 'Display Order', type: 'number' }, { key: 'is_default', label: 'Default stage', type: 'checkbox' }] },
        category: { url: 'followup-categories', fields: [{ key: 'name', label: 'Name *' }, { key: 'color_code', label: 'Color', type: 'color' }] },
    };

    const KIND_META = {
        source: { label: 'Lead Source', icon: MapPin },
        stage: { label: 'Life Stage', icon: GitBranch },
        category: { label: 'Follow-up Category', icon: Tags },
    };

    const saveItem = async () => {
        const cfg = kindConfig[itemForm.kind];
        try {
            if (itemForm.id) {
                await axios.put(`crm/api/${cfg.url}/${itemForm.id}`, itemForm);
            } else {
                await axios.post(`crm/api/${cfg.url}`, itemForm);
            }
            toast.success('Saved');
            setItemForm(null);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Save failed');
        }
    };

    const destroyItem = async () => {
        const cfg = kindConfig[deleting.kind];
        try {
            await axios.delete(`crm/api/${cfg.url}/${deleting.id}`);
            toast.success('Deleted');
            setDeleting(null);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Delete failed');
        }
    };

    const itemRows = { source: meta.sources, stage: meta.lifeStages, category: meta.categories };

    const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

    const cfgField = (cfgKey, field, label, type = 'text') => (
        <div>
            <FormLabel>{label}</FormLabel>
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

    const renderCrudSection = (kind, title, extraCols = []) => (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <p className="text-sm text-slate-500">{title}</p>
                <Button icon={Plus} onClick={() => setItemForm({ kind })}>Add</Button>
            </div>
            <DataTable
                title={title}
                columns={[
                    { key: 'name', label: 'Name', render: (r) => <span className="font-medium">{r.name}</span> },
                    ...extraCols,
                ]}
                data={itemRows[kind] || []}
                loading={false}
                searchable
                emptyMessage="None configured."
                rowActions={[
                    { label: 'Edit', icon: Pencil, onClick: (r) => setItemForm({ kind, ...r }) },
                    { label: 'Delete', icon: Trash2, danger: true, onClick: (r) => setDeleting({ kind, id: r.id, name: r.name }) },
                ]}
                showAddedOn={false}
            />
        </div>
    );

    if (!settings) return <p className="text-sm text-slate-400 py-8 text-center">Loading…</p>;

    return (
        <div className="space-y-4">
            <div>
                <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">CRM Settings</h1>
                <p className="text-sm text-slate-500 dark:text-slate-400">Pipeline metadata, defaults, auto-assignment and gateway configuration</p>
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {SECTIONS.map((s) => {
                        const Icon = s.icon;
                        const isActive = section === s.key;
                        return (
                            <button key={s.key} onClick={() => setSection(s.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-emerald-600 text-emerald-600 dark:text-emerald-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}>
                                <Icon className="w-4 h-4" />
                                {s.label}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {section === 'general' && (
                <div className="space-y-6 max-w-2xl">
                    <FormSection title="Defaults" icon={SlidersHorizontal}>
                        <div>
                            <FormLabel>Default Lead Source</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={meta.sources}
                                    value={settings.default_lead_source_id}
                                    onChange={(v) => setSettings({ ...settings, default_lead_source_id: v || null })}
                                    placeholder="Select source"
                                />
                            </div>
                        </div>
                        <div>
                            <FormLabel>Default Life Stage</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={meta.lifeStages}
                                    value={settings.default_life_stage_id}
                                    onChange={(v) => setSettings({ ...settings, default_life_stage_id: v || null })}
                                    placeholder="Select life stage"
                                />
                            </div>
                        </div>
                    </FormSection>
                    <FormSection title="Auto-Assignment" icon={GitBranch}>
                        <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 sm:col-span-2">
                            <input type="checkbox" checked={settings.auto_assign_leads} onChange={(e) => setSettings({ ...settings, auto_assign_leads: e.target.checked })} />
                            Auto-assign new leads
                        </label>
                        {settings.auto_assign_leads && (
                            <div>
                                <FormLabel>Assignment Mode</FormLabel>
                                <select value={settings.assignment_mode} onChange={(e) => setSettings({ ...settings, assignment_mode: e.target.value })} className={`${inputCls} mt-1.5`}>
                                    <option value="round_robin">Round Robin</option>
                                    <option value="least_loaded">Least Loaded</option>
                                </select>
                            </div>
                        )}
                    </FormSection>
                    <FormSection title="Data Retention" icon={Tags}>
                        <div className="sm:col-span-2">
                            <FormLabel>Anonymize contacts after (days inactive)</FormLabel>
                            <input
                                type="number" min="30" step="1"
                                value={settings.contact_retention_days}
                                onChange={(e) => setSettings({ ...settings, contact_retention_days: e.target.value })}
                                placeholder="Leave blank to keep contacts forever"
                                className={`${inputCls} mt-1.5 max-w-xs`}
                            />
                            <p className="text-xs text-slate-500 mt-1.5">
                                Contacts inactive longer than this are anonymized nightly — names, phones, emails and addresses are erased while history and financial records are kept. Minimum 30 days; converted customers are never anonymized.
                            </p>
                        </div>
                    </FormSection>
                    <div className="flex justify-end">
                        <Button variant="primary" size="sm" onClick={saveSettings} disabled={saving}>{saving ? 'Saving…' : 'Save'}</Button>
                    </div>
                </div>
            )}

            {section === 'sources' && renderCrudSection('source', 'Lead Sources')}
            {section === 'stages' && renderCrudSection('stage', 'Life Stages', [
                { key: 'display_order', label: 'Order', className: 'text-center', render: (r) => <span className="text-xs">{r.display_order}</span> },
                { key: 'is_default', label: 'Default', className: 'text-center', render: (r) => r.is_default ? <span className="text-xs text-green-600 font-medium">Yes</span> : <span className="text-xs text-slate-400">—</span> },
            ])}
            {section === 'categories' && renderCrudSection('category', 'Follow-up Categories', [
                { key: 'color_code', label: 'Color', render: (r) => r.color_code ? (
                    <span className="inline-flex items-center gap-2 text-xs font-mono">
                        <span className="w-4 h-4 rounded" style={{ backgroundColor: r.color_code }} />
                        {r.color_code}
                    </span>
                ) : <span className="text-xs text-slate-400">—</span> },
            ])}

            {section === 'gateways' && (
                <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                    <FormSection title="Email Gateway" icon={Mail} columns={1}>
                        <p className="text-xs text-slate-500">From-overrides for proposals &amp; campaigns — SMTP itself comes from the app's mail config.</p>
                        {cfgField('email_gateway_config', 'from_address', 'From Address', 'email')}
                        {cfgField('email_gateway_config', 'from_name', 'From Name')}
                        {cfgField('email_gateway_config', 'reply_to', 'Reply-To', 'email')}
                    </FormSection>
                    <FormSection title="SMS Gateway" icon={MessageSquare} columns={1}>
                        <p className="text-xs text-slate-500">Generic HTTP gateway — the dispatcher POSTs <code>{'{to, message}'}</code> JSON to this endpoint.</p>
                        {cfgField('sms_gateway_config', 'endpoint', 'Endpoint URL')}
                        {cfgField('sms_gateway_config', 'api_key', 'API Key (leave blank to keep)', 'password')}
                        {cfgField('sms_gateway_config', 'sender_id', 'Sender ID')}
                    </FormSection>
                    <div className="lg:col-span-2 flex justify-end">
                        <Button variant="primary" size="sm" onClick={saveSettings} disabled={saving}>{saving ? 'Saving…' : 'Save'}</Button>
                    </div>
                </div>
            )}

            {/* Item form */}
            <Modal isOpen={!!itemForm} onClose={() => setItemForm(null)} title={`${itemForm?.id ? 'Edit' : 'Add'} ${itemForm ? KIND_META[itemForm.kind].label : ''}`} size="sm">
                {itemForm && (
                    <div className="space-y-6">
                        <FormSection title={KIND_META[itemForm.kind].label} icon={KIND_META[itemForm.kind].icon} columns={1}>
                            {kindConfig[itemForm.kind].fields.map((f) => (
                                <div key={f.key}>
                                    {f.type === 'checkbox' ? (
                                        <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                                            <input type="checkbox" checked={!!itemForm[f.key]} onChange={(e) => setItemForm({ ...itemForm, [f.key]: e.target.checked })} />
                                            {f.label}
                                        </label>
                                    ) : (
                                        <>
                                            <FormLabel>{f.label}</FormLabel>
                                            <input
                                                type={f.type || 'text'}
                                                value={itemForm[f.key] ?? ''}
                                                onChange={(e) => setItemForm({ ...itemForm, [f.key]: f.type === 'number' ? Number(e.target.value) : e.target.value })}
                                                className={`${inputCls} mt-1.5`}
                                            />
                                        </>
                                    )}
                                </div>
                            ))}
                        </FormSection>
                        <div className="flex justify-end gap-2">
                            <Button variant="danger_outline" size="sm" onClick={() => setItemForm(null)}>Cancel</Button>
                            <Button variant="primary" size="sm" onClick={saveItem}>
                                {itemForm.id ? 'Update' : 'Add'}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={destroyItem}
                itemName={deleting?.name || ''}
            />
        </div>
    );
}
