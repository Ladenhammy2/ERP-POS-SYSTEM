import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2, Bell, ListChecks, Palette, FileCog, ShieldAlert } from 'lucide-react';
import {
    Button, Modal, FormLabel, FormSection, AsyncSelect, DeleteConfirmation, useToast, fetchAllPages,
} from '@shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const SUBTABS = [
    { key: 'statuses', label: 'Statuses', icon: Palette },
    { key: 'checklists', label: 'Checklists', icon: ListChecks },
    { key: 'notifications', label: 'Notifications', icon: Bell },
    { key: 'documents', label: 'Documents & Billing', icon: FileCog },
    { key: 'imei', label: 'IMEI Blocklist', icon: ShieldAlert },
];

export default function RepairSettingsPage({ permissions = [] }) {
    const toast = useToast();
    const [sub, setSub] = useState('statuses');
    const [settings, setSettings] = useState(null);
    const [statuses, setStatuses] = useState([]);
    const [checklists, setChecklists] = useState([]);
    const [brands, setBrands] = useState([]);
    const [saving, setSaving] = useState(false);

    const [statusModal, setStatusModal] = useState(false);
    const [editingStatus, setEditingStatus] = useState(null);
    const [statusForm, setStatusForm] = useState({ name: '', color: '#6b7280', is_default: false, is_terminal: false, releases_device: false, notify_customer: false });
    const [deletingStatus, setDeletingStatus] = useState(null);

    const [checklistModal, setChecklistModal] = useState(false);
    const [editingChecklist, setEditingChecklist] = useState(null);
    const [checklistForm, setChecklistForm] = useState({ name: '', brand_id: '', itemsText: '' });
    const [deletingChecklist, setDeletingChecklist] = useState(null);

    const [imeiFlags, setImeiFlags] = useState([]);
    const [imeiForm, setImeiForm] = useState({ serial_imei: '', reason: '' });

    const load = useCallback(async () => {
        try {
            const [s, st, c, b] = await Promise.all([
                axios.get('repair/api/settings'),
                axios.get('repair/api/statuses'),
                axios.get('repair/api/checklists'),
                fetchAllPages('repair/api/brands'),
            ]);
            setSettings(s.data.data);
            setStatuses(st.data.data || []);
            setChecklists(c.data.data || []);
            setBrands(b);
        } catch (e) {
            toast.error(e.response?.data?.message || 'Failed to load settings');
        }
    }, [toast]);

    useEffect(() => { load(); }, [load]);

    const saveSettings = async (patch) => {
        setSaving(true);
        try {
            await axios.put('repair/api/settings', patch);
            toast.success('Settings saved');
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Save failed');
        } finally {
            setSaving(false);
        }
    };

    const saveStatus = async () => {
        setSaving(true);
        try {
            if (editingStatus) {
                await axios.put(`repair/api/statuses/${editingStatus.id}`, statusForm);
            } else {
                await axios.post('repair/api/statuses', statusForm);
            }
            toast.success('Status saved');
            setStatusModal(false);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Save failed');
        } finally {
            setSaving(false);
        }
    };

    const loadImeiFlags = useCallback(async () => {
        try {
            const r = await axios.get('repair/api/imei-flags');
            setImeiFlags(r.data.data || []);
        } catch { /* settings-manage only */ }
    }, []);

    useEffect(() => { if (sub === 'imei') loadImeiFlags(); }, [sub, loadImeiFlags]);

    const addImeiFlag = async () => {
        setSaving(true);
        try {
            await axios.post('repair/api/imei-flags', imeiForm);
            toast.success('Serial flagged — it will be refused at intake');
            setImeiForm({ serial_imei: '', reason: '' });
            loadImeiFlags();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Could not add flag');
        } finally {
            setSaving(false);
        }
    };

    const removeImeiFlag = async (flag) => {
        try {
            await axios.delete(`repair/api/imei-flags/${flag.id}`);
            toast.success('Flag removed');
            loadImeiFlags();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Could not remove flag');
        }
    };

    const saveChecklist = async () => {
        setSaving(true);
        try {
            const payload = {
                name: checklistForm.name,
                brand_id: checklistForm.brand_id || null,
                items: checklistForm.itemsText.split('\n').map((l) => l.trim()).filter(Boolean).map((label) => ({ label })),
            };
            if (editingChecklist) {
                await axios.put(`repair/api/checklists/${editingChecklist.id}`, payload);
            } else {
                await axios.post('repair/api/checklists', payload);
            }
            toast.success('Checklist saved');
            setChecklistModal(false);
            load();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Save failed');
        } finally {
            setSaving(false);
        }
    };

    if (!settings) return <div className="text-gray-500 dark:text-slate-400">Loading settings…</div>;

    const toggle = (key, label) => (
        <label className="flex items-center justify-between text-sm text-gray-700 dark:text-slate-300 py-1.5">
            <span>{label}</span>
            <input type="checkbox" className="rounded border-gray-300 text-indigo-600" checked={!!settings[key]} onChange={(e) => setSettings({ ...settings, [key]: e.target.checked })} />
        </label>
    );

    return (
        <div className="space-y-6">
            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {SUBTABS.map((t) => {
                        const Icon = t.icon;
                        return (
                            <button key={t.key} onClick={() => setSub(t.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2 text-sm font-medium border-b-2 transition-colors ${sub === t.key ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400' : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400'}`}>
                                <Icon className="w-4 h-4" />{t.label}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {sub === 'statuses' && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-700 p-5 space-y-4">
                    <div className="flex justify-between items-center">
                        <h3 className="font-semibold text-gray-800 dark:text-white">Repair Statuses</h3>
                        <Button icon={Plus} size="sm" onClick={() => { setEditingStatus(null); setStatusForm({ name: '', color: '#6b7280', is_default: false, is_terminal: false, releases_device: false, notify_customer: false }); setStatusModal(true); }}>Add Status</Button>
                    </div>
                    <ul className="divide-y divide-gray-100 dark:divide-slate-700">
                        {statuses.map((s) => (
                            <li key={s.id} className="py-2.5 flex items-center gap-3 text-sm">
                                <span className="w-3 h-3 rounded-full" style={{ backgroundColor: s.color }} />
                                <span className="font-medium text-gray-800 dark:text-white flex-1">{s.name}</span>
                                {s.is_default && <span className="text-xs text-indigo-600">intake default</span>}
                                {s.is_terminal && <span className="text-xs text-emerald-600">terminal</span>}
                                {s.releases_device && <span className="text-xs text-rose-600">hands device back · paid only</span>}
                                {s.notify_customer && <span className="text-xs text-amber-600">notifies customer</span>}
                                <button onClick={() => { setEditingStatus(s); setStatusForm({ name: s.name, color: s.color, is_default: s.is_default, is_terminal: s.is_terminal, releases_device: !!s.releases_device, notify_customer: s.notify_customer }); setStatusModal(true); }} className="text-gray-400 hover:text-indigo-600"><Pencil className="w-4 h-4" /></button>
                                <button onClick={() => setDeletingStatus(s)} className="text-gray-400 hover:text-red-600"><Trash2 className="w-4 h-4" /></button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {sub === 'checklists' && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-700 p-5 space-y-4">
                    <div className="flex justify-between items-center">
                        <h3 className="font-semibold text-gray-800 dark:text-white">Inspection Checklists</h3>
                        <Button icon={Plus} size="sm" onClick={() => { setEditingChecklist(null); setChecklistForm({ name: '', brand_id: '', itemsText: '' }); setChecklistModal(true); }}>Add Checklist</Button>
                    </div>
                    <ul className="divide-y divide-gray-100 dark:divide-slate-700">
                        {checklists.map((c) => (
                            <li key={c.id} className="py-2.5 flex items-center gap-3 text-sm">
                                <span className="font-medium text-gray-800 dark:text-white flex-1">{c.name}</span>
                                <span className="text-xs text-gray-400">{c.items?.length || 0} items{c.brand ? ` · ${c.brand.name}` : ''}</span>
                                <button onClick={() => { setEditingChecklist(c); setChecklistForm({ name: c.name, brand_id: c.brand_id || '', itemsText: (c.items || []).map((i) => i.label).join('\n') }); setChecklistModal(true); }} className="text-gray-400 hover:text-indigo-600"><Pencil className="w-4 h-4" /></button>
                                <button onClick={() => setDeletingChecklist(c)} className="text-gray-400 hover:text-red-600"><Trash2 className="w-4 h-4" /></button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {sub === 'notifications' && (
                <FormSection title="Customer Status Notifications">
                    <p className="text-sm text-gray-500 dark:text-slate-400 mb-4">
                        Sent when a job moves into a status marked "notifies customer". Delivery uses the Notifications module gateways when installed.
                        Tags: {'{job_sheet_no} {contact_name} {status_name} {device_name} {serial_imei} {expected_delivery} {technician_name} {business_name}'}
                    </p>
                    <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <div>
                            <FormLabel>Subject</FormLabel>
                            <input className={`${inputCls} mt-1.5`} value={settings.notify_subject || ''} onChange={(e) => setSettings({ ...settings, notify_subject: e.target.value })} />
                        </div>
                        <div className="space-y-1 md:pt-6">
                            {toggle('notify_email_enabled', 'Email')}
                            {toggle('notify_sms_enabled', 'SMS')}
                            {toggle('notify_whatsapp_enabled', 'WhatsApp')}
                            {toggle('notify_in_app_enabled', 'In-app (technician)')}
                        </div>
                        <div><FormLabel>Email Body (HTML)</FormLabel><textarea rows={4} className={`${inputCls} mt-1.5`} value={settings.notify_email_body || ''} onChange={(e) => setSettings({ ...settings, notify_email_body: e.target.value })} /></div>
                        <div><FormLabel>SMS Body</FormLabel><textarea rows={4} className={`${inputCls} mt-1.5`} value={settings.notify_sms_body || ''} onChange={(e) => setSettings({ ...settings, notify_sms_body: e.target.value })} /></div>
                        <div><FormLabel>WhatsApp Body</FormLabel><textarea rows={4} className={`${inputCls} mt-1.5`} value={settings.notify_whatsapp_body || ''} onChange={(e) => setSettings({ ...settings, notify_whatsapp_body: e.target.value })} /></div>
                    </div>
                    <div className="mt-4"><Button onClick={() => saveSettings(settings)} disabled={saving}>{saving ? 'Saving…' : 'Save Notifications'}</Button></div>
                </FormSection>
            )}

            {sub === 'documents' && (
                <div className="grid grid-cols-1 md:grid-cols-2 gap-6">
                    <FormSection title="Job Sheet Documents">
                        <div className="grid grid-cols-2 gap-3">
                            <div><FormLabel>ID Prefix</FormLabel><input className={`${inputCls} mt-1.5`} value={settings.job_sheet_prefix || ''} onChange={(e) => setSettings({ ...settings, job_sheet_prefix: e.target.value })} placeholder="REP" /></div>
                            <div>
                                <FormLabel>Barcode on Receipt</FormLabel>
                                <select className={`${inputCls} mt-1.5`} value={settings.barcode_type} onChange={(e) => setSettings({ ...settings, barcode_type: e.target.value })}>
                                    <option value="qr">QR Code</option><option value="code128">CODE128 Barcode</option><option value="none">None</option>
                                </select>
                            </div>
                            <div>
                                <FormLabel>Receipt Paper</FormLabel>
                                <select className={`${inputCls} mt-1.5`} value={settings.paper_size} onChange={(e) => setSettings({ ...settings, paper_size: e.target.value })}>
                                    <option value="A4">A4</option><option value="A5">A5</option><option value="thermal">Thermal 80mm</option>
                                </select>
                            </div>
                        </div>
                        <div className="mt-3">
                            <FormLabel>Terms &amp; Conditions (printed on intake receipt)</FormLabel>
                            <textarea rows={5} className={`${inputCls} mt-1.5`} value={settings.terms_and_conditions || ''} onChange={(e) => setSettings({ ...settings, terms_and_conditions: e.target.value })} />
                        </div>
                    </FormSection>

                    <FormSection title="Billing Defaults">
                        <div className="space-y-4">
                            <div>
                                <FormLabel>Labor Charge Product</FormLabel>
                                <AsyncSelect value={settings.labor_product_id} onChange={(v) => setSettings({ ...settings, labor_product_id: v })} endpoint="repair/api/lookup/products" itemLabel={(p) => `${p.name} (${p.sku})`} placeholder="Service product for labor…" />
                            </div>
                            <div>
                                <FormLabel>Diagnostic Fee Product</FormLabel>
                                <AsyncSelect value={settings.diagnostic_product_id} onChange={(v) => setSettings({ ...settings, diagnostic_product_id: v })} endpoint="repair/api/lookup/products" itemLabel={(p) => `${p.name} (${p.sku})`} placeholder="Service product for diagnostics…" />
                            </div>
                            <div>
                                <FormLabel>Status After Invoicing</FormLabel>
                                <select className={`${inputCls} mt-1.5`} value={settings.post_invoice_status_id || ''} onChange={(e) => setSettings({ ...settings, post_invoice_status_id: e.target.value || null })}>
                                    <option value="">Keep current status</option>
                                    {statuses.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                                </select>
                            </div>
                            <div>
                                <FormLabel>Suggested Deposit (% of estimate)</FormLabel>
                                <input type="number" min="0" max="100" step="0.01" className={`${inputCls} mt-1.5`} value={settings.deposit_suggest_percent || 0} onChange={(e) => setSettings({ ...settings, deposit_suggest_percent: e.target.value })} />
                                <p className="text-xs text-gray-500 mt-1">Pre-fills the deposit form on the job view. 0 = no suggestion; deposits stay optional.</p>
                            </div>
                            <div>
                                <FormLabel>Default Warranty (days)</FormLabel>
                                <input type="number" min="0" max="3650" className={`${inputCls} mt-1.5`} value={settings.default_warranty_days ?? 0} onChange={(e) => setSettings({ ...settings, default_warranty_days: e.target.value })} />
                                <p className="text-xs text-gray-500 mt-1">Pre-fills warranty on intake; the clock starts when the device is handed back. 0 = no warranty.</p>
                            </div>
                            <div>
                                <FormLabel>Data Retention (days after closing)</FormLabel>
                                <input type="number" min="0" max="3650" className={`${inputCls} mt-1.5`} value={settings.data_retention_days ?? 0} onChange={(e) => setSettings({ ...settings, data_retention_days: e.target.value })} />
                                <p className="text-xs text-gray-500 mt-1">Serial/IMEI and device passwords on closed jobs are anonymized after this many days. 0 = keep forever. Jobs under warranty or with unpaid invoices are never anonymized.</p>
                            </div>
                        </div>
                    </FormSection>
                </div>
            )}

            {sub === 'documents' && (
                <div className="flex justify-end"><Button onClick={() => saveSettings(settings)} disabled={saving}>{saving ? 'Saving…' : 'Save Settings'}</Button></div>
            )}

            {sub === 'imei' && (
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-700 p-5 space-y-4">
                    <div>
                        <h3 className="font-semibold text-gray-800 dark:text-white">IMEI / Serial Blocklist</h3>
                        <p className="text-xs text-gray-500 dark:text-slate-400 mt-1">
                            Flagged serials (stolen devices, fraud returns, refused service) are refused at intake across all branches. Matches ignore spaces, dashes and letter case.
                        </p>
                    </div>
                    <div className="grid grid-cols-1 md:grid-cols-3 gap-3 items-end">
                        <div><FormLabel required>Serial / IMEI</FormLabel><input className={`${inputCls} mt-1.5`} value={imeiForm.serial_imei} onChange={(e) => setImeiForm({ ...imeiForm, serial_imei: e.target.value })} placeholder="356938035643809" /></div>
                        <div className="md:col-span-2"><FormLabel required>Reason</FormLabel><input className={`${inputCls} mt-1.5`} value={imeiForm.reason} onChange={(e) => setImeiForm({ ...imeiForm, reason: e.target.value })} placeholder="e.g. Reported stolen — police ref 123/2026" /></div>
                    </div>
                    <div><Button icon={Plus} size="sm" onClick={addImeiFlag} disabled={saving || !imeiForm.serial_imei || imeiForm.reason.trim().length < 5}>Flag Serial</Button></div>
                    <ul className="divide-y divide-gray-100 dark:divide-slate-700">
                        {imeiFlags.length === 0 && <li className="py-3 text-sm text-gray-400">No flagged serials.</li>}
                        {imeiFlags.map((f) => (
                            <li key={f.id} className="py-2.5 flex items-center gap-3 text-sm">
                                <span className="font-mono font-medium text-gray-800 dark:text-white">{f.serial_imei}</span>
                                <span className="flex-1 text-gray-500 dark:text-slate-400">{f.reason}</span>
                                <span className="text-xs text-gray-400">{f.created_by}</span>
                                <button onClick={() => removeImeiFlag(f)} className="text-gray-400 hover:text-red-600"><Trash2 className="w-4 h-4" /></button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {/* Status modal */}
            <Modal isOpen={statusModal} onClose={() => setStatusModal(false)} title={editingStatus ? 'Edit Status' : 'Add Status'} size="sm">
                <div className="space-y-4">
                    <div><FormLabel required>Name</FormLabel><input className={`${inputCls} mt-1.5`} value={statusForm.name} onChange={(e) => setStatusForm({ ...statusForm, name: e.target.value })} /></div>
                    <div><FormLabel>Color</FormLabel><input type="color" className="mt-1.5 h-9 w-16 rounded border border-gray-300" value={statusForm.color} onChange={(e) => setStatusForm({ ...statusForm, color: e.target.value })} /></div>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={statusForm.is_default} onChange={(e) => setStatusForm({ ...statusForm, is_default: e.target.checked })} className="rounded border-gray-300 text-indigo-600" /> Intake default</label>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={statusForm.is_terminal} onChange={(e) => setStatusForm({ ...statusForm, is_terminal: e.target.checked })} className="rounded border-gray-300 text-indigo-600" /> Terminal state (Delivered / Cancelled)</label>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={statusForm.releases_device} onChange={(e) => setStatusForm({ ...statusForm, releases_device: e.target.checked, is_terminal: e.target.checked || statusForm.is_terminal })} className="rounded border-gray-300 text-indigo-600" /> Hands the device back to the customer (requires a fully paid invoice)</label>
                    <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={statusForm.notify_customer} onChange={(e) => setStatusForm({ ...statusForm, notify_customer: e.target.checked })} className="rounded border-gray-300 text-indigo-600" /> Notify customer on entry</label>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setStatusModal(false)}>Cancel</Button>
                    <Button onClick={saveStatus} disabled={saving || !statusForm.name}>{saving ? 'Saving…' : 'Save'}</Button>
                </div>
            </Modal>

            {/* Checklist modal */}
            <Modal isOpen={checklistModal} onClose={() => setChecklistModal(false)} title={editingChecklist ? 'Edit Checklist' : 'Add Checklist'} size="md">
                <div className="space-y-4">
                    <div><FormLabel required>Name</FormLabel><input className={`${inputCls} mt-1.5`} value={checklistForm.name} onChange={(e) => setChecklistForm({ ...checklistForm, name: e.target.value })} placeholder="e.g. Smartphone Intake" /></div>
                    <div>
                        <FormLabel>Brand (optional)</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={checklistForm.brand_id} onChange={(e) => setChecklistForm({ ...checklistForm, brand_id: e.target.value })}>
                            <option value="">All brands</option>
                            {brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </select>
                    </div>
                    <div><FormLabel required>Items (one per line)</FormLabel><textarea rows={6} className={`${inputCls} mt-1.5`} value={checklistForm.itemsText} onChange={(e) => setChecklistForm({ ...checklistForm, itemsText: e.target.value })} placeholder={'Powers on\nScreen intact\nCamera works'} /></div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setChecklistModal(false)}>Cancel</Button>
                    <Button onClick={saveChecklist} disabled={saving || !checklistForm.name || !checklistForm.itemsText.trim()}>{saving ? 'Saving…' : 'Save'}</Button>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!deletingStatus}
                title="Delete Status"
                message={`Delete status "${deletingStatus?.name}"? Job sheets using it must be reassigned first.`}
                onConfirm={async () => {
                    try { await axios.delete(`repair/api/statuses/${deletingStatus.id}`); toast.success('Status deleted'); setDeletingStatus(null); load(); }
                    catch (e) { toast.error(e.response?.data?.message || 'Delete failed'); }
                }}
                onCancel={() => setDeletingStatus(null)}
            />
            <DeleteConfirmation
                isOpen={!!deletingChecklist}
                title="Delete Checklist"
                message={`Delete checklist "${deletingChecklist?.name}"?`}
                onConfirm={async () => {
                    try { await axios.delete(`repair/api/checklists/${deletingChecklist.id}`); toast.success('Checklist deleted'); setDeletingChecklist(null); load(); }
                    catch (e) { toast.error(e.response?.data?.message || 'Delete failed'); }
                }}
                onCancel={() => setDeletingChecklist(null)}
            />
        </div>
    );
}
