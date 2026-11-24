import React, { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { Plus, Eye, Pencil, Trash2, Send, FileText, LayoutTemplate, CheckCircle2, XCircle, ClipboardList, Mail, Paperclip, X, Loader2 } from 'lucide-react';
import {
    DataTable, Modal, Button, DeleteConfirmation, FilterDropdown,
    useToast, fetchAllPages, useServerTable, useDateFormatter, sanitizeHtml, FormLabel, FormSection, AsyncSelect, RichTextEditor,
    BRANCH_FILTER, useIdempotentSubmit, useT,
} from '@shared';
import { canImplied } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const STATUS_BADGE = {
    draft: 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
    sent: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    accepted: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    declined: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
    revised: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
};

// UltimatePOS-compatible shortcode matrix (kept in sync with ProposalMergeService::TAGS).
const MERGE_TAGS = [
    '{contact_name}', '{contact_company}', '{contact_email}', '{contact_mobile}',
    '{first_name}', '{last_name}', '{company_name}', '{email}', '{mobile}', '{address}',
    '{business_name}', '{current_date}', '{date}', '{assigned_user}',
    '{proposal_subject}', '{proposal_date}', '{quote_details}',
];

const basename = (p) => (p || '').split('/').pop();

/** Merge-tag pills — clicking inserts the tag into the editor at the cursor. */
function MergeTagPills({ editor }) {
    const t = useT();
    const STATUS_LABELS = {
        draft: t('Draft'), sent: t('Sent'), accepted: t('Accepted'),
        declined: t('Declined'), revised: t('Revised'),
    };
    return (
        <div className="flex flex-wrap gap-1 mt-2">
            {MERGE_TAGS.map((tag) => (
                <button
                    key={tag}
                    type="button"
                    onClick={() => editor?.chain().focus().insertContent(tag).run()}
                    className="px-1.5 py-0.5 rounded bg-indigo-50 dark:bg-indigo-900/30 text-indigo-700 dark:text-indigo-300 text-[11px] font-mono hover:bg-indigo-100 dark:hover:bg-indigo-900/50 transition"
                    title={t('Insert at cursor')}
                >
                    {tag}
                </button>
            ))}
        </div>
    );
}

/** Attachment list + upload control backed by the shared upload endpoint. */
function AttachmentPicker({ attachments = [], onChange }) {
    const toast = useToast();
    const t = useT();
    const [uploading, setUploading] = useState(false);
    const inputRef = useRef(null);

    const upload = async (file) => {
        setUploading(true);
        try {
            const data = new FormData();
            data.append('file', file);
            const res = await axios.post('crm/api/proposal-templates/upload', data);
            onChange([...attachments, res.data.path]);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Upload failed'));
        } finally {
            setUploading(false);
            if (inputRef.current) inputRef.current.value = '';
        }
    };

    return (
        <div className="space-y-2">
            {attachments.length > 0 && (
                <ul className="space-y-1">
                    {attachments.map((path, i) => (
                        <li key={`${path}-${i}`} className="flex items-center gap-2 text-xs text-slate-600 dark:text-slate-300 bg-slate-50 dark:bg-slate-800 rounded px-2 py-1">
                            <Paperclip className="w-3 h-3 shrink-0" />
                            <span className="truncate flex-1">{basename(path)}</span>
                            <button type="button" onClick={() => onChange(attachments.filter((_, j) => j !== i))}
                                className="text-slate-400 hover:text-red-500 transition">
                                <X className="w-3.5 h-3.5" />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <input ref={inputRef} type="file" className="hidden"
                accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.txt,.csv,.png,.jpg,.jpeg,.gif,.webp,.zip"
                onChange={(e) => e.target.files?.[0] && upload(e.target.files[0])} />
            <Button type="button" variant="outline" size="sm" icon={uploading ? Loader2 : Paperclip}
                onClick={() => inputRef.current?.click()} disabled={uploading}>
                {uploading ? t('Uploading…') : t('Attach file')}
            </Button>
        </div>
    );
}

export default function ProposalsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const { formatDate } = useDateFormatter();
    const canManage = canImplied(permissions, 'crm.proposals.manage');
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    const [templates, setTemplates] = useState([]);
    const [contacts, setContacts] = useState([]);
    const [lifeStages, setLifeStages] = useState([]);
    const proposalsTable = useServerTable('crm/api/proposals');
    const [view, setView] = useState('proposals'); // proposals | templates
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState({ contact_id: '', template_id: '', subject: '', body: '' });
    const [templateForm, setTemplateForm] = useState(null);
    const [detail, setDetail] = useState(null);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(null);
    const [sending, setSending] = useState(null);
    const [previewing, setPreviewing] = useState(false);
    const proposalEditor = useRef(null);
    const templateEditor = useRef(null);

    const fetchTemplates = useCallback(async () => {
        try {
            const res = await axios.get('crm/api/proposal-templates');
            setTemplates(res.data.data || []);
        } catch (e) { /* non-fatal */ }
    }, []);

    useEffect(() => { fetchTemplates(); }, [fetchTemplates]);

    useEffect(() => {
        fetchAllPages('crm/api/contacts')
            .then((rows) => setContacts(rows))
            .catch(() => {});
        axios.get('crm/api/life-stages')
            .then((r) => setLifeStages(r.data.data || []))
            .catch(() => {});
    }, []);

    const contactName = (c) => c ? (`${c.first_name || ''} ${c.last_name || ''}`.trim() || c.company_name || `#${c.id}`) : '—';

    const openForm = (proposal = null) => {
        setEditing(proposal);
        setForm(proposal ? {
            contact_id: proposal.contact_id,
            template_id: proposal.template_id || '',
            subject: proposal.subject,
            body: proposal.body,
        } : { contact_id: '', template_id: '', subject: '', body: '' });
        setFormOpen(true);
    };

    /**
     * Template pick → call the render preview endpoint so the compose fields
     * show the interpolated result when a contact is already selected.
     */
    const applyTemplate = async (templateId) => {
        const contactId = form.contact_id;
        setForm((f) => ({ ...f, template_id: templateId }));
        if (!templateId) return;

        if (contactId) {
            setPreviewing(true);
            try {
                const res = await axios.post('crm/api/proposal-templates/render', {
                    template_id: templateId,
                    contact_id: contactId,
                });
                setForm((f) => ({ ...f, subject: res.data.data.subject, body: res.data.data.body }));
            } catch (e) {
                // Fall back to raw template body when the preview fails.
                const tpl = templates.find((x) => x.id === Number(templateId));
                if (tpl) setForm((f) => ({ ...f, subject: tpl.subject, body: tpl.body }));
                toast.error(t('Preview unavailable — loaded raw template'));
            } finally {
                setPreviewing(false);
            }
        } else {
            const tpl = templates.find((x) => x.id === Number(templateId));
            setForm((f) => ({ ...f, subject: tpl ? tpl.subject : f.subject, body: tpl ? tpl.body : f.body }));
        }
    };

    const save = () => guard(async () => {
        setSaving(true);
        try {
            if (editing) {
                await axios.put(`crm/api/proposals/${editing.id}`, form);
                toast.success(t('Proposal updated'));
            } else {
                await axios.post('crm/api/proposals', { ...form, client_request_id: requestId() });
                toast.success(t('Proposal created'));
                rotateRequestId();
            }
            setFormOpen(false);
            proposalsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to save proposal'));
        } finally {
            setSaving(false);
        }
    });

    const openDetail = async (id) => {
        try {
            const res = await axios.get(`crm/api/proposals/${id}`);
            setDetail(res.data.data);
        } catch (e) {
            toast.error(t('Failed to load proposal'));
        }
    };

    /** Open the send modal — either for an existing proposal or create+send from the compose form. */
    const openSend = (proposal = null) => {
        const storedEmail = proposal?.contact?.email || contacts.find((c) => c.id === Number(form.contact_id))?.email || '';
        const base = {
            email: storedEmail,
            storedEmail,
            recipient_confirmed: false,
            attachments: [],
            update_life_stage: false,
            target_life_stage_id: '',
        };
        setSending(proposal ? { ...base, mode: 'existing', id: proposal.id } : { ...base, mode: 'compose' });
    };

    /** True when the typed recipient diverges from the contact's stored email — server requires an explicit confirm. */
    const isRecipientOverride = (s) => !!(s?.storedEmail && s?.email
        && s.email.trim().toLowerCase() !== s.storedEmail.trim().toLowerCase());

    const sendProposal = () => guard(async () => {
        setSaving(true);
        try {
            const payload = {
                email: sending.email || undefined,
                recipient_confirmed: isRecipientOverride(sending) ? sending.recipient_confirmed : undefined,
                attachments: sending.attachments,
                update_life_stage: sending.update_life_stage,
                target_life_stage_id: sending.update_life_stage ? sending.target_life_stage_id || undefined : undefined,
            };
            const res = sending.mode === 'compose'
                ? await axios.post('crm/api/proposals/send', { ...form, ...payload, client_request_id: requestId() })
                : await axios.post(`crm/api/proposals/${sending.id}/send`, payload);
            toast.success(res.data.message || t('Proposal queued for delivery'));
            if (sending.mode === 'compose') rotateRequestId();
            setSending(null);
            setFormOpen(false);
            proposalsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Send failed'));
        } finally {
            setSaving(false);
        }
    });

    const setStatus = async (proposal, status) => {
        try {
            await axios.put(`crm/api/proposals/${proposal.id}/status`, { status });
            toast.success(t('Marked {status}', { status: t(status) }));
            proposalsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to update status'));
        }
    };

    const destroy = async () => {
        try {
            if (deleting.kind === 'template') {
                await axios.delete(`crm/api/proposal-templates/${deleting.id}`);
                fetchTemplates();
            } else {
                await axios.delete(`crm/api/proposals/${deleting.id}`);
                proposalsTable.refresh();
            }
            toast.success(t('Deleted'));
            setDeleting(null);
        } catch (e) {
            toast.error(e.response?.data?.message || t('Delete failed'));
        }
    };

    const saveTemplate = async () => {
        try {
            if (templateForm.id) {
                await axios.put(`crm/api/proposal-templates/${templateForm.id}`, templateForm);
            } else {
                await axios.post('crm/api/proposal-templates', templateForm);
            }
            toast.success(t('Template saved'));
            setTemplateForm(null);
            fetchTemplates();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to save template'));
        }
    };

    const columns = useMemo(() => [
        { key: 'subject', label: t('Subject'), render: (r) => (
            <button onClick={(e) => { e.stopPropagation(); openDetail(r.id); }} className="font-medium text-blue-600 hover:underline dark:text-blue-400">
                {r.subject}
            </button>
        ) },
        { key: 'contact', label: t('Contact'), render: (r) => <span className="text-xs whitespace-nowrap">{contactName(r.contact)}</span> },
        { key: 'template', label: t('Template'), render: (r) => <span className="text-xs whitespace-nowrap">{r.template?.subject || '—'}</span> },
        { key: 'status', label: t('Status'), sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${STATUS_BADGE[r.status] || ''}`}>{STATUS_LABELS[r.status] || r.status}</span>
        ) },
        { key: 'sent_at', label: t('Sent'), render: (r) => <span className="text-xs whitespace-nowrap">{r.sent_at ? formatDate(r.sent_at) : '—'}</span> },
        { key: 'created_at', label: t('Created'), sortable: true, render: (r) => <span className="text-xs whitespace-nowrap">{formatDate(r.created_at)}</span> },
    ], [formatDate, t]);

    const rowActions = useMemo(() => [
        { label: t('View'), icon: Eye, onClick: (r) => openDetail(r.id) },
        { label: t('PDF'), icon: FileText, onClick: (r) => window.open(`crm/api/proposals/${r.id}/pdf`, '_blank') },
        ...(canManage ? [
            { label: t('Send'), icon: Send, show: (r) => ['draft', 'revised'].includes(r.status), onClick: (r) => openSend(r) },
            { label: t('Mark Accepted'), icon: CheckCircle2, show: (r) => r.status === 'sent', onClick: (r) => setStatus(r, 'accepted') },
            { label: t('Mark Declined'), icon: XCircle, show: (r) => r.status === 'sent', onClick: (r) => setStatus(r, 'declined') },
            { label: t('Edit'), icon: Pencil, show: (r) => ['draft', 'revised'].includes(r.status), onClick: (r) => openForm(r) },
            { label: t('Delete'), icon: Trash2, danger: true, show: (r) => r.status !== 'sent', onClick: (r) => setDeleting(r) },
        ] : []),
    ], [canManage, contacts, form, t]);

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'status', label: t('Status'), options: Object.keys(STATUS_LABELS).map((s) => ({ value: s, label: STATUS_LABELS[s] })) },
    ], []);

    return (
        <div className="space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Proposals')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Merge-tag templates, PDF generation and email delivery')}</p>
                </div>
                {canManage && (view === 'proposals'
                    ? <Button icon={Plus} onClick={() => openForm()}>{t('New Proposal')}</Button>
                    : <Button icon={Plus} onClick={() => setTemplateForm({ subject: '', body: '', attachments: [] })}>{t('New Template')}</Button>)}
            </div>

            <div className="border-b border-slate-200 dark:border-slate-700">
                <nav className="flex flex-wrap gap-1">
                    {[
                        { key: 'proposals', label: t('Proposals'), icon: FileText },
                        { key: 'templates', label: t('Templates'), icon: LayoutTemplate },
                    ].map((v) => {
                        const Icon = v.icon;
                        const isActive = view === v.key;
                        return (
                            <button key={v.key} onClick={() => setView(v.key)}
                                className={`inline-flex items-center gap-2 px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap ${
                                    isActive
                                        ? 'border-emerald-600 text-emerald-600 dark:text-emerald-400'
                                        : 'border-transparent text-slate-500 hover:text-slate-700 dark:text-slate-400 dark:hover:text-slate-200'
                                }`}>
                                <Icon className="w-4 h-4" />
                                {v.label}
                            </button>
                        );
                    })}
                </nav>
            </div>

            {view === 'proposals' ? (
                <>
                    <FilterDropdown variant="section" storageKey="crm:proposal-filters" filters={filterConfig} values={proposalsTable.filterValues} onChange={proposalsTable.onFilterChange} onClear={() => proposalsTable.onFilterChange({})} />
                    <DataTable
                        title={t('Proposals')}
                        columns={columns}
                        {...proposalsTable.tableProps}
                        searchable
                        exportable
                        permissions={permissions}
                        exportFilename="crm-proposals"
                        emptyMessage={t('No proposals yet.')}
                        rowActions={rowActions}
                        onRowClick={(r) => openDetail(r.id)}
                        showAddedOn={false}
                    />
                </>
            ) : (
                <DataTable
                    title={t('Proposal Templates')}
                    columns={[
                        { key: 'subject', label: t('Subject'), render: (r) => <span className="font-medium">{r.subject}</span> },
                        { key: 'body', label: t('Preview'), render: (r) => <span className="text-xs text-slate-500 line-clamp-1 max-w-md inline-block">{r.body?.replace(/<[^>]+>/g, '').slice(0, 80)}</span> },
                        { key: 'attachments', label: t('Attachments'), render: (r) => (
                            <span className="text-xs text-slate-500 whitespace-nowrap">
                                {(r.attachments || []).length ? t('{n} file(s)', { n: r.attachments.length }) : '—'}
                            </span>
                        ) },
                    ]}
                    data={templates}
                    loading={false}
                    searchable
                    permissions={permissions}
                    emptyMessage={t('No templates yet.')}
                    rowActions={canManage ? [
                        { label: t('Edit'), icon: Pencil, onClick: (r) => setTemplateForm({ attachments: [], ...r }) },
                        { label: t('Delete'), icon: Trash2, danger: true, onClick: (r) => setDeleting({ ...r, kind: 'template' }) },
                    ] : []}
                    showAddedOn={false}
                />
            )}

            {/* Proposal form */}
            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? t('Edit Proposal') : t('New Proposal')} size="2xl">
                <div className="space-y-6">
                    <FormSection title={t('Proposal Details')} icon={FileText}>
                        <div>
                            <FormLabel>{t('Contact')} *</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={contacts}
                                    value={form.contact_id}
                                    onChange={(v) => setForm({ ...form, contact_id: v })}
                                    itemLabel={contactName}
                                    itemSublabel={(c) => c.company_name || null}
                                    placeholder={t('Search contact')}
                                    dropdownFixed
                                />
                            </div>
                        </div>
                        <div>
                            <FormLabel>{t('Template')}</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={templates}
                                    value={form.template_id}
                                    onChange={(v) => applyTemplate(v)}
                                    itemLabel={(tpl) => tpl.subject}
                                    placeholder={t('Select template')}
                                    dropdownFixed
                                />
                            </div>
                            {previewing && <p className="text-[11px] text-indigo-500 mt-1">{t('Rendering preview…')}</p>}
                        </div>
                        <div className="sm:col-span-2">
                            <FormLabel>{t('Subject')} *</FormLabel>
                            <input value={form.subject} onChange={(e) => setForm({ ...form, subject: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                    </FormSection>

                    <FormSection title={t('Content')} icon={ClipboardList} columns={1}>
                        <div>
                            <FormLabel>{t('Body * — click a tag to insert it at the cursor')}</FormLabel>
                            <div className="mt-1.5">
                                <RichTextEditor
                                    value={form.body}
                                    onChange={(html) => setForm((f) => ({ ...f, body: html }))}
                                    onEditorReady={(editor) => { proposalEditor.current = editor; }}
                                    placeholder={t('Write the proposal body…')}
                                    minHeight="220px"
                                />
                            </div>
                            <MergeTagPills editor={proposalEditor.current} />
                        </div>
                    </FormSection>

                    <div className="flex justify-end gap-2">
                        <Button variant="danger_outline" size="sm" onClick={() => setFormOpen(false)}>{t('Cancel')}</Button>
                        {!editing && canManage && (
                            <Button variant="outline" size="sm" icon={Send} onClick={() => openSend()} disabled={!form.contact_id || !form.subject || !form.body}>
                                {t('Create & Send')}
                            </Button>
                        )}
                        <Button variant="primary" size="sm" onClick={save} disabled={saving}>
                            {saving ? t('Saving…') : editing ? t('Update Proposal') : t('Create Proposal')}
                        </Button>
                    </div>
                </div>
            </Modal>

            {/* Template form */}
            <Modal isOpen={!!templateForm} onClose={() => setTemplateForm(null)} title={templateForm?.id ? t('Edit Template') : t('New Template')} size="2xl">
                {templateForm && (
                    <div className="space-y-6">
                        <FormSection title={t('Template')} icon={LayoutTemplate} columns={1}>
                            <div>
                                <FormLabel>{t('Subject * — merge tags supported')}</FormLabel>
                                <input value={templateForm.subject} onChange={(e) => setTemplateForm({ ...templateForm, subject: e.target.value })}
                                    className={`${inputCls} mt-1.5`} />
                            </div>
                        </FormSection>
                        <FormSection title={t('Body')} icon={ClipboardList} columns={1}>
                            <div>
                                <FormLabel>{t('Body * — click a tag to insert it at the cursor')}</FormLabel>
                                <div className="mt-1.5">
                                    <RichTextEditor
                                        value={templateForm.body}
                                        onChange={(html) => setTemplateForm((f) => ({ ...f, body: html }))}
                                        onEditorReady={(editor) => { templateEditor.current = editor; }}
                                        placeholder={t('Write the template body…')}
                                        minHeight="220px"
                                    />
                                </div>
                                <MergeTagPills editor={templateEditor.current} />
                            </div>
                        </FormSection>
                        <FormSection title={t('Attachments')} icon={Paperclip} columns={1}>
                            <AttachmentPicker
                                attachments={templateForm.attachments || []}
                                onChange={(attachments) => setTemplateForm({ ...templateForm, attachments })}
                            />
                            <p className="text-xs text-slate-400">{t('Attached to every proposal email sent from this template.')}</p>
                        </FormSection>
                        <div className="flex justify-end gap-2">
                            <Button variant="danger_outline" size="sm" onClick={() => setTemplateForm(null)}>{t('Cancel')}</Button>
                            <Button variant="primary" size="sm" onClick={saveTemplate}>
                                {templateForm.id ? t('Update Template') : t('Create Template')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            {/* Detail */}
            <Modal isOpen={!!detail} onClose={() => setDetail(null)} title={detail?.subject || ''} size="xl">
                {detail && (
                    <div className="space-y-6">
                        <FormSection title={t('Overview')} icon={FileText} columns={4}>
                            <div><div className="text-xs text-slate-400">{t('Contact')}</div><div className="text-sm font-medium">{contactName(detail.contact)}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Status')}</div><div className="text-sm font-medium capitalize">{t(detail.status)}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Sent')}</div><div className="text-sm font-medium">{detail.sent_at ? formatDate(detail.sent_at) : '—'}</div></div>
                            <div><div className="text-xs text-slate-400">{t('Created By')}</div><div className="text-sm font-medium">{detail.creator?.name || '—'}</div></div>
                            {detail.proforma && (
                                <div className="sm:col-span-2 lg:col-span-4">
                                    <div className="text-xs text-slate-400">{t('Linked Proforma')}</div>
                                    <div className="text-sm font-medium">{detail.proforma.proforma_number} — {detail.proforma.grand_total}</div>
                                </div>
                            )}
                            {(detail.attachments || []).length > 0 && (
                                <div className="sm:col-span-2 lg:col-span-4">
                                    <div className="text-xs text-slate-400 mb-1">{t('Attachments')}</div>
                                    <div className="flex flex-wrap gap-1">
                                        {detail.attachments.map((p, i) => (
                                            <a key={i} href={`crm/api/proposal-attachments/download?path=${encodeURIComponent(p)}`} target="_blank" rel="noreferrer"
                                                className="inline-flex items-center gap-1 px-2 py-0.5 rounded bg-slate-100 dark:bg-slate-800 text-xs text-indigo-600 dark:text-indigo-400 hover:underline">
                                                <Paperclip className="w-3 h-3" /> {basename(p)}
                                            </a>
                                        ))}
                                    </div>
                                </div>
                            )}
                        </FormSection>
                        <FormSection title={t('Content')} icon={ClipboardList} columns={1}>
                            <div className="prose prose-sm dark:prose-invert max-w-none max-h-96 overflow-y-auto"
                                dangerouslySetInnerHTML={{ __html: sanitizeHtml(detail.body || '') }} />
                        </FormSection>
                        <div className="flex justify-end">
                            <Button variant="outline" size="sm" icon={FileText} onClick={() => window.open(`crm/api/proposals/${detail.id}/pdf`, '_blank')}>
                                {t('View PDF')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            {/* Send */}
            <Modal isOpen={!!sending} onClose={() => setSending(null)} title={sending?.mode === 'compose' ? t('Create & Send Proposal') : t('Send Proposal')} size="lg">
                {sending && (
                    <div className="space-y-6">
                        <FormSection title={t('Recipient')} icon={Mail} columns={1}>
                            <div>
                                <FormLabel>{t('Recipient Email')}</FormLabel>
                                <input type="email" value={sending.email} onChange={(e) => setSending({ ...sending, email: e.target.value })}
                                    className={`${inputCls} mt-1.5`} />
                            </div>
                            <p className="text-xs text-slate-400">{t('The proposal PDF plus all attachments are emailed via the configured gateway. Delivery runs on the queue.')}</p>
                            {isRecipientOverride(sending) && (
                                <label className="flex items-start gap-2 rounded-lg border border-amber-300 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-700 p-3 text-sm text-amber-800 dark:text-amber-300">
                                    <input type="checkbox" checked={sending.recipient_confirmed}
                                        onChange={(e) => setSending({ ...sending, recipient_confirmed: e.target.checked })}
                                        className="mt-0.5 w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                                    <span>
                                        {t('This address differs from the contact\'s stored email')}
                                        {sending.storedEmail ? ` (${sending.storedEmail})` : ''}. {t('The send will be flagged as a recipient override in the audit log.')}
                                    </span>
                                </label>
                            )}
                        </FormSection>

                        <FormSection title={t('Extra Attachments')} icon={Paperclip} columns={1}>
                            <AttachmentPicker
                                attachments={sending.attachments}
                                onChange={(attachments) => setSending({ ...sending, attachments })}
                            />
                        </FormSection>

                        <FormSection title={t('Pipeline')} icon={ClipboardList}>
                            <div className="flex items-center gap-2 sm:col-span-2">
                                <input type="checkbox" id="update-life-stage" checked={sending.update_life_stage}
                                    onChange={(e) => setSending({ ...sending, update_life_stage: e.target.checked })}
                                    className="w-4 h-4 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" />
                                <label htmlFor="update-life-stage" className="text-sm text-slate-700 dark:text-slate-300">{t('Update contact life stage')}</label>
                            </div>
                            {sending.update_life_stage && (
                                <div className="sm:col-span-2">
                                    <FormLabel>{t('Target Life Stage')} *</FormLabel>
                                    <div className="mt-1.5">
                                        <AsyncSelect
                                            options={lifeStages}
                                            value={sending.target_life_stage_id}
                                            onChange={(v) => setSending({ ...sending, target_life_stage_id: v })}
                                            itemLabel={(s) => s.name}
                                            placeholder={t('Select life stage')}
                                            dropdownFixed
                                        />
                                    </div>
                                </div>
                            )}
                        </FormSection>

                        <div className="flex justify-end gap-2">
                            <Button variant="danger_outline" size="sm" onClick={() => setSending(null)}>{t('Cancel')}</Button>
                            <Button variant="primary" size="sm" icon={Send} onClick={sendProposal}
                                disabled={saving || (isRecipientOverride(sending) && !sending.recipient_confirmed)}>
                                {saving ? t('Sending…') : t('Send')}
                            </Button>
                        </div>
                    </div>
                )}
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={destroy}
                itemName={deleting?.subject || ''}
            />
        </div>
    );
}
