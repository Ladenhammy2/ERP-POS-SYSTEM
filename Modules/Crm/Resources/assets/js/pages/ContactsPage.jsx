import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Eye, Pencil, Trash2, UserCheck, KeyRound, User, GitBranch, MapPin, SlidersHorizontal, Receipt, CalendarClock, FileText } from 'lucide-react';
import {
    DataTable, Modal, Button, FilterDropdown,
    useToast, useServerTable, useDateFormatter, FormLabel, FormSection, AsyncSelect,
    BRANCH_FILTER, useIdempotentSubmit, useT,
} from '@shared';
import { canImplied, canExact } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const TYPE_BADGE = {
    lead: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    customer: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    supplier: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-400',
    both: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
};

const EMPTY_FORM = {
    type: 'lead', prefix: '', first_name: '', last_name: '', company_name: '',
    email: '', mobile: '', alternate_number: '', tax_number: '',
    source_id: '', life_stage_id: '', assigned_to: '',
    address_line_1: '', address_line_2: '', city: '', state: '', country: '', zip_code: '',
    custom_field1: '', custom_field2: '', custom_field3: '', custom_field4: '',
    marketing_opt_in: false,
};

export default function ContactsPage({ permissions = [], focusContactId = null, onClearFocus }) {
    const toast = useToast();
    const t = useT();
    const TYPE_LABELS = {
        lead: t('Lead'), customer: t('Customer'), supplier: t('Supplier'), both: t('Both'),
    };
    const PAYMENT_LABELS = {
        paid: t('Paid'), partial: t('Partial'), due: t('Due'), overdue: t('Overdue'), unpaid: t('Unpaid'),
    };
    const FOLLOWUP_STATUS_LABELS = {
        scheduled: t('Scheduled'), completed: t('Completed'),
        cancelled: t('Cancelled'), overdue: t('Overdue'),
    };
    const PROPOSAL_STATUS_LABELS = {
        draft: t('Draft'), sent: t('Sent'), accepted: t('Accepted'),
        declined: t('Declined'), revised: t('Revised'),
    };
    const { formatDate } = useDateFormatter();
    // Backend gates all contact writes under the single crm.leads.manage code.
    const canManage = canImplied(permissions, 'crm.leads.manage');
    const canCreate = canManage;
    const canEdit = canManage;
    // Permanent deletion is a separate EXACT-MATCH grant — crm.manage does
    // not imply it server-side (config security.exact_match_permissions).
    const canDelete = canExact(permissions, 'crm.contacts.delete');
    // Portal-credential minting is also exact-match (crm.portal.manage).
    const canPortal = canExact(permissions, 'crm.portal.manage');
    const canConvert = canManage;

    const [meta, setMeta] = useState({ sources: [], lifeStages: [], users: [] });
    const contactsTable = useServerTable('crm/api/contacts');
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const [deleting, setDeleting] = useState(null);
    const [deleteReason, setDeleteReason] = useState('');
    const [detail, setDetail] = useState(null);
    const [loginForm, setLoginForm] = useState(null);
    const [generatedPassword, setGeneratedPassword] = useState(null);

    const fetchMeta = useCallback(async () => {
        try {
            const res = await axios.get('crm/api/contacts/meta');
            setMeta(res.data.data || { sources: [], lifeStages: [], categories: [], users: [] });
        } catch (e) { /* non-fatal */ }
    }, []);

    useEffect(() => { fetchMeta(); }, [fetchMeta]);

    const openDetail = useCallback(async (id) => {
        try {
            const res = await axios.get(`crm/api/contacts/${id}`);
            setDetail({ ...res.data.data, sales: res.data.sales || [] });
        } catch (e) {
            toast.error(t('Failed to load contact'));
        }
    }, [toast]);

    useEffect(() => {
        if (focusContactId) {
            openDetail(focusContactId);
            onClearFocus?.();
        }
    }, [focusContactId, openDetail, onClearFocus]);

    const openForm = (contact = null) => {
        setEditing(contact);
        setForm(contact ? {
            ...EMPTY_FORM,
            ...Object.fromEntries(Object.keys(EMPTY_FORM).map((k) => [k, contact[k] ?? ''])),
        } : EMPTY_FORM);
        setFormOpen(true);
    };

    const save = () => guard(async () => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`crm/api/contacts/${editing.id}`, form);
                toast.success(t('Contact updated'));
            } else {
                const res = await axios.post('crm/api/contacts', { ...form, client_request_id: requestId() });
                toast.success(res.data?.replayed ? t('Contact already created') : t('Contact created'));
                rotateRequestId();
                const dupes = res.data?.duplicates;
                if (dupes?.length) {
                    toast.warning(t('Possible duplicate of: {names} — review before use.', { names: dupes.map((d) => d.name).join(', ') }));
                }
            }
            setFormOpen(false);
            contactsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to save contact'));
        } finally {
            setSaving(false);
        }
    });

    const convert = async (contact) => {
        try {
            await axios.post(`crm/api/contacts/${contact.id}/convert`);
            toast.success(t('Lead converted to customer'));
            contactsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Conversion failed'));
        }
    };

    const destroy = async () => {
        try {
            await axios.delete(`crm/api/contacts/${deleting.id}`, { data: { reason: deleteReason } });
            toast.success(t('Contact deleted'));
            setDeleting(null);
            setDeleteReason('');
            contactsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Delete failed'));
        }
    };

    const saveLogin = async () => {
        const existing = loginForm.contact.portalLogin || loginForm.contact.portal_login;
        try {
            let res;
            if (existing) {
                res = await axios.put(`crm/api/contact-logins/${existing.id}`, {
                    username: loginForm.username,
                    password: loginForm.password || undefined,
                    generate_password: loginForm.generate_password || undefined,
                    is_active: loginForm.is_active,
                });
            } else {
                res = await axios.post('crm/api/contact-logins', {
                    contact_id: loginForm.contact.id,
                    username: loginForm.username,
                    password: loginForm.password || undefined,
                    is_active: loginForm.is_active,
                });
            }
            const generated = res.data?.generated_password;
            if (generated) {
                setGeneratedPassword(generated);
            } else {
                toast.success(t('Portal login saved'));
                setLoginForm(null);
            }
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to save login'));
        }
    };

    const displayName = (c) => `${c.first_name || ''} ${c.last_name || ''}`.trim() || c.company_name || `#${c.id}`;

    const columns = useMemo(() => [
        { key: 'name', label: t('Name'), render: (r) => (
            <button onClick={(e) => { e.stopPropagation(); openDetail(r.id); }} className="font-medium text-blue-600 hover:underline dark:text-blue-400 whitespace-nowrap">
                {displayName(r)}
            </button>
        ) },
        { key: 'company_name', label: t('Company'), render: (r) => <span className="text-xs whitespace-nowrap">{r.company_name || '—'}</span> },
        { key: 'type', label: t('Type'), sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${TYPE_BADGE[r.type] || ''}`}>{TYPE_LABELS[r.type] || r.type}</span>
        ) },
        { key: 'source', label: t('Source'), render: (r) => <span className="text-xs whitespace-nowrap">{r.source?.name || '—'}</span> },
        { key: 'life_stage', label: t('Stage'), render: (r) => <span className="text-xs whitespace-nowrap">{r.lifeStage?.name || '—'}</span> },
        { key: 'assigned_to', label: t('Assigned'), render: (r) => <span className="text-xs whitespace-nowrap">{r.assignee?.name || '—'}</span> },
        { key: 'mobile', label: t('Mobile'), render: (r) => <span className="text-xs font-mono whitespace-nowrap">{r.mobile || '—'}</span> },
        { key: 'email', label: t('Email'), render: (r) => <span className="text-xs whitespace-nowrap">{r.email || '—'}</span> },
    ], [openDetail]);

    const rowActions = useMemo(() => [
        { label: t('View'), icon: Eye, onClick: (r) => openDetail(r.id) },
        ...(canEdit ? [{ label: t('Edit'), icon: Pencil, onClick: (r) => openForm(r) }] : []),
        ...(canConvert ? [{ label: t('Convert to Customer'), icon: UserCheck, show: (r) => r.type === 'lead' && r.contact_status !== 'converted', onClick: convert }] : []),
        ...(canPortal ? [{ label: t('Portal Login'), icon: KeyRound, onClick: async (r) => {
            try {
                const res = await axios.get(`crm/api/contacts/${r.id}`);
                const contact = res.data.data;
                const existing = contact.portalLogin || contact.portal_login;
                setLoginForm({
                    contact,
                    username: existing?.username || contact.email || '',
                    password: '',
                    is_active: existing ? !!existing.is_active : true,
                });
            } catch (e) {
                toast.error(t('Failed to load contact'));
            }
        } }] : []),
        ...(canDelete ? [{ label: t('Delete'), icon: Trash2, danger: true, onClick: (r) => setDeleting(r) }] : []),
    ], [canEdit, canConvert, canDelete, canPortal, openDetail]);

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'type', label: t('Type'), options: [
            { value: 'lead', label: t('Leads') }, { value: 'customer', label: t('Customers') },
            { value: 'supplier', label: t('Suppliers') }, { value: 'both', label: t('Both') },
        ] },
        { key: 'source_id', label: t('Source'), options: meta.sources.map((s) => ({ value: String(s.id), label: s.name })) },
        { key: 'life_stage_id', label: t('Life Stage'), options: meta.lifeStages.map((s) => ({ value: String(s.id), label: s.name })) },
        { key: 'assigned_to', label: t('Assigned To'), options: meta.users.map((u) => ({ value: String(u.id), label: u.name })) },
        { key: 'contact_status', label: t('Status'), options: [
            { value: 'active', label: t('Active') }, { value: 'inactive', label: t('Inactive') }, { value: 'converted', label: t('Converted') },
        ] },
    ], [meta]);

    const field = (label, key, type = 'text', span = '') => (
        <div className={span}>
            <FormLabel>{label}</FormLabel>
            <input
                type={type}
                value={form[key] ?? ''}
                onChange={(e) => setForm({ ...form, [key]: e.target.value })}
                className={`${inputCls} mt-1.5`}
            />
        </div>
    );

    const selectField = (label, key, options, span = '') => (
        <div className={span}>
            <FormLabel>{label}</FormLabel>
            <div className="mt-1.5">
                <AsyncSelect
                    options={options.map((o) => ({ id: o.value, name: o.label }))}
                    value={form[key] ?? ''}
                    onChange={(v) => setForm({ ...form, [key]: v })}
                    placeholder={t('Select {label}', { label })}
                    dropdownFixed
                />
            </div>
        </div>
    );

    return (
        <div className="space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Leads & Customers')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Contacts with pipeline stages, assignment and follow-up history')}</p>
                </div>
                {canCreate && <Button icon={Plus} onClick={() => openForm()}>{t('New Contact')}</Button>}
            </div>

            <FilterDropdown variant="section" storageKey="crm:contact-filters" filters={filterConfig} values={contactsTable.filterValues} onChange={contactsTable.onFilterChange} onClear={() => contactsTable.onFilterChange({})} />

            <DataTable
                title={t('Leads & Customers')}
                columns={columns}
                {...contactsTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="crm-contacts"
                emptyMessage={t('No contacts yet — add your first lead.')}
                rowActions={rowActions}
                onRowClick={(r) => openDetail(r.id)}
                showAddedOn={false}
            />

            {/* Create/Edit */}
            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? t('Edit Contact') : t('New Contact')} size="2xl">
                <div className="space-y-6">
                    <FormSection title={t('Contact Information')} icon={User}>
                        {selectField(t('Type'), 'type', [
                            { value: 'lead', label: t('Lead') }, { value: 'customer', label: t('Customer') },
                            { value: 'supplier', label: t('Supplier') }, { value: 'both', label: t('Both') },
                        ])}
                        {field(t('Prefix'), 'prefix')}
                        {field(t('First Name'), 'first_name')}
                        {field(t('Last Name'), 'last_name')}
                        {field(t('Company Name'), 'company_name')}
                        {field(t('Tax Number'), 'tax_number')}
                        {field(t('Email'), 'email', 'email')}
                        {field(t('Mobile'), 'mobile')}
                        {field(t('Alternate Number'), 'alternate_number')}
                        <div className="sm:col-span-2">
                            <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                                <input
                                    type="checkbox"
                                    checked={!!form.marketing_opt_in}
                                    onChange={(e) => setForm({ ...form, marketing_opt_in: e.target.checked })}
                                />
                                {t('Marketing consent (opt-in) — include this contact in email/SMS campaigns')}
                            </label>
                            {editing?.unsubscribed_at && (
                                <p className="text-xs text-red-500 mt-1">
                                    {t('This contact unsubscribed on {date} — they will not receive campaigns.', { date: formatDate(editing.unsubscribed_at) })}
                                </p>
                            )}
                        </div>
                    </FormSection>

                    <FormSection title={t('Pipeline')} icon={GitBranch}>
                        {selectField(t('Source'), 'source_id', meta.sources.map((s) => ({ value: s.id, label: s.name })))}
                        {selectField(t('Life Stage'), 'life_stage_id', meta.lifeStages.map((s) => ({ value: s.id, label: s.name })))}
                        {selectField(t('Assigned To'), 'assigned_to', meta.users.map((u) => ({ value: u.id, label: u.name })))}
                    </FormSection>

                    <FormSection title={t('Address')} icon={MapPin}>
                        {field(t('Address Line 1'), 'address_line_1', 'text', 'sm:col-span-2')}
                        {field(t('Address Line 2'), 'address_line_2', 'text', 'sm:col-span-2')}
                        {field(t('City'), 'city')}
                        {field(t('State'), 'state')}
                        {field(t('Country'), 'country')}
                        {field(t('ZIP'), 'zip_code')}
                    </FormSection>

                    <FormSection title={t('Custom Fields')} icon={SlidersHorizontal}>
                        {field(t('Custom Field 1'), 'custom_field1')}
                        {field(t('Custom Field 2'), 'custom_field2')}
                        {field(t('Custom Field 3'), 'custom_field3')}
                        {field(t('Custom Field 4'), 'custom_field4')}
                    </FormSection>

                    <div className="flex justify-end gap-2">
                        <Button variant="danger_outline" size="sm" onClick={() => setFormOpen(false)}>{t('Cancel')}</Button>
                        <Button variant="primary" size="sm" onClick={save} disabled={saving}>
                            {saving ? t('Saving…') : editing ? t('Update Contact') : t('Create Contact')}
                        </Button>
                    </div>
                </div>
            </Modal>

            {/* Detail */}
            <Modal isOpen={!!detail} onClose={() => setDetail(null)} title={detail ? displayName(detail) : ''} size="xl">
                {detail && (
                    <div className="space-y-6">
                        <FormSection title={t('Overview')} icon={User} columns={4}>
                            <div><div className="text-xs text-slate-400">{t('Type')}</div><div className="text-sm font-medium capitalize">{t(detail.type)}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Stage')}</div><div className="text-sm font-medium">{detail.lifeStage?.name || '—'}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Source')}</div><div className="text-sm font-medium">{detail.source?.name || '—'}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Assigned')}</div><div className="text-sm font-medium">{detail.assignee?.name || '—'}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Email')}</div><div className="text-sm font-medium">{detail.email || '—'}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Mobile')}</div><div className="text-sm font-medium font-mono">{detail.mobile || '—'}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Created')}</div><div className="text-sm font-medium">{formatDate(detail.created_at)}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Status')}</div><div className="text-sm font-medium capitalize">{t(detail.contact_status)}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Marketing')}</div>
                                <div className={`text-sm font-medium ${detail.unsubscribed_at ? 'text-red-500' : ''}`}>
                                    {detail.unsubscribed_at ? t('Unsubscribed {date}', { date: formatDate(detail.unsubscribed_at) }) : (detail.marketing_opt_in ? t('Opted in') : t('No consent'))}
                                </div>
                            </div>
                            {detail.customer && (
                                <div className="sm:col-span-2 lg:col-span-4">
                                    <div className="text-xs text-slate-400">{t('Linked Customer')}</div>
                                    <div className="text-sm font-medium text-green-600 dark:text-green-400">{detail.customer.name} ({detail.customer.code})</div>
                                </div>
                            )}
                        </FormSection>

                        {(detail.sales || []).length > 0 && (
                            <FormSection title={t('Invoices')} icon={Receipt} columns={1}>
                                <ul className="space-y-1 max-h-40 overflow-y-auto">
                                    {detail.sales.map((s) => (
                                        <li key={s.id} className="text-sm flex justify-between gap-2">
                                            <span className="font-mono">{s.invoice_no}</span>
                                            <span className="text-xs text-slate-400 whitespace-nowrap">{PAYMENT_LABELS[s.payment_status] || s.payment_status}</span>
                                        </li>
                                    ))}
                                </ul>
                            </FormSection>
                        )}

                        <FormSection title={t('Follow-ups')} icon={CalendarClock} columns={1}>
                            {(detail.followups || []).length === 0 && <p className="text-xs text-slate-400">{t('None')}</p>}
                            <ul className="space-y-1 max-h-48 overflow-y-auto">
                                {(detail.followups || []).map((f) => (
                                    <li key={f.id} className="text-sm flex justify-between gap-2">
                                        <span className="truncate">{f.title}</span>
                                        <span className="text-xs text-slate-400 whitespace-nowrap capitalize">{FOLLOWUP_STATUS_LABELS[f.status] || f.status}</span>
                                    </li>
                                ))}
                            </ul>
                        </FormSection>

                        <FormSection title={t('Proposals')} icon={FileText} columns={1}>
                            {(detail.proposals || []).length === 0 && <p className="text-xs text-slate-400">{t('None')}</p>}
                            <ul className="space-y-1 max-h-48 overflow-y-auto">
                                {(detail.proposals || []).map((p) => (
                                    <li key={p.id} className="text-sm flex items-center justify-between gap-2">
                                        <div className="min-w-0">
                                            <div className="truncate">{p.subject}</div>
                                            <div className="text-[11px] text-slate-400">
                                                {p.sent_at ? t('Sent {date}', { date: formatDate(p.sent_at) }) : t('Not sent')}
                                                {p.creator?.name ? ` · ${p.creator.name}` : ''}
                                            </div>
                                        </div>
                                        <div className="flex items-center gap-1.5 shrink-0">
                                            <span className="text-xs text-slate-400 whitespace-nowrap capitalize">{PROPOSAL_STATUS_LABELS[p.status] || p.status}</span>
                                            <button type="button" title={t('View proposal PDF')}
                                                onClick={() => window.open(`crm/api/proposals/${p.id}/pdf`, '_blank')}
                                                className="p-1 rounded text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 dark:hover:bg-slate-700 transition">
                                                <FileText className="w-3.5 h-3.5" />
                                            </button>
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        </FormSection>
                    </div>
                )}
            </Modal>

            {/* Portal login */}
            <Modal isOpen={!!loginForm} onClose={() => setLoginForm(null)} title={t('Portal Login — {name}', { name: loginForm ? displayName(loginForm.contact) : '' })} size="sm">
                {loginForm && (
                    <div className="space-y-6">
                        <FormSection title={t('Portal Access')} icon={KeyRound} columns={1}>
                            <div>
                                <FormLabel>{t('Username')}</FormLabel>
                                <input value={loginForm.username} onChange={(e) => setLoginForm({ ...loginForm, username: e.target.value })}
                                    className={`${inputCls} mt-1.5`} />
                            </div>
                            <div>
                                <FormLabel>{loginForm.contact.portalLogin || loginForm.contact.portal_login ? t('New password (optional)') : t('Password (optional — blank auto-generates)')}</FormLabel>
                                <input type="password" value={loginForm.password} onChange={(e) => setLoginForm({ ...loginForm, password: e.target.value })}
                                    className={`${inputCls} mt-1.5`} />
                                <p className="text-[11px] text-slate-400 mt-1">{t('Leave blank to auto-generate a strong password. Changing the password signs the customer out of the portal.')}</p>
                            </div>
                            <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300">
                                <input type="checkbox" checked={loginForm.is_active} onChange={(e) => setLoginForm({ ...loginForm, is_active: e.target.checked })} />
                                {t('Active')}
                            </label>
                        </FormSection>
                        <div className="flex justify-end gap-2">
                            <Button variant="danger_outline" size="sm" onClick={() => setLoginForm(null)}>{t('Cancel')}</Button>
                            <Button variant="primary" size="sm" onClick={saveLogin}>{t('Save Login')}</Button>
                        </div>
                    </div>
                )}
            </Modal>

            {/* Generated password — shown exactly once */}
            <Modal isOpen={!!generatedPassword} onClose={() => { setGeneratedPassword(null); setLoginForm(null); }} title={t('Portal Password Generated')} size="sm">
                <div className="space-y-4">
                    <p className="text-sm text-slate-600 dark:text-slate-300">
                        {t('Share this password with the customer now — it will not be shown again. The previous password no longer works and any open portal sessions were signed out.')}
                    </p>
                    <div className="flex items-center gap-2">
                        <code className="flex-1 px-3 py-2 rounded-lg bg-slate-100 dark:bg-slate-800 font-mono text-sm select-all">{generatedPassword}</code>
                        <Button variant="secondary" size="sm" onClick={() => { navigator.clipboard?.writeText(generatedPassword); toast.success(t('Copied')); }}>{t('Copy')}</Button>
                    </div>
                    <div className="flex justify-end">
                        <Button variant="primary" size="sm" onClick={() => { setGeneratedPassword(null); setLoginForm(null); }}>{t('Done')}</Button>
                    </div>
                </div>
            </Modal>

            {/* Delete — requires a reason; contacts with history are refused server-side */}
            <Modal isOpen={!!deleting} onClose={() => { setDeleting(null); setDeleteReason(''); }} title={t('Delete Contact')} size="sm">
                {deleting && (
                    <div className="space-y-4">
                        <p className="text-sm text-slate-600 dark:text-slate-300">
                            {t('Permanently delete {name}?', { name: displayName(deleting) })}{' '}
                            {t('Contacts with follow-ups, proposals, campaign records or a linked customer/supplier cannot be deleted — set them inactive instead.')}
                        </p>
                        <div>
                            <FormLabel>{t('Reason (required)')}</FormLabel>
                            <input value={deleteReason} onChange={(e) => setDeleteReason(e.target.value)}
                                placeholder={t('Why is this contact being deleted?')}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        <div className="flex justify-end gap-2">
                            <Button variant="danger_outline" size="sm" onClick={() => { setDeleting(null); setDeleteReason(''); }}>{t('Cancel')}</Button>
                            <Button variant="danger" size="sm" onClick={destroy} disabled={deleteReason.trim().length < 5}>{t('Delete')}</Button>
                        </div>
                    </div>
                )}
            </Modal>
        </div>
    );
}
