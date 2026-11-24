import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, CheckCircle2, XCircle, Pencil, Trash2, FileText, CalendarClock, StickyNote, Repeat } from 'lucide-react';
import {
    DataTable, Modal, Button, DeleteConfirmation, FilterDropdown,
    DateRangePicker, useToast, fetchAllPages, useServerTable, useDateFormatter, FormLabel, FormSection, AsyncSelect,
    BRANCH_FILTER, useIdempotentSubmit, useT,
} from '@shared';
import { canImplied } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const STATUS_BADGE = {
    scheduled: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    completed: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    cancelled: 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
    overdue: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const EMPTY_FORM = {
    contact_id: '', sale_id: '', category_id: '', title: '', description: '',
    start_datetime: '', end_datetime: '', type: 'lead_followup',
    is_recurring: false, recurrence_interval: '', recurrence_type: '', assigned_to: '',
};

export default function FollowupsPage({ permissions = [] }) {
    const toast = useToast();
    const t = useT();
    const TYPE_LABEL = {
        lead_followup: t('Lead'), customer_followup: t('Customer'), invoice_followup: t('Invoice'),
    };
    const STATUS_LABELS = {
        scheduled: t('Scheduled'), completed: t('Completed'),
        cancelled: t('Cancelled'), overdue: t('Overdue'),
    };
    const { formatDateTime } = useDateFormatter();
    const canManage = canImplied(permissions, 'crm.followups.manage');

    const [contacts, setContacts] = useState([]);
    const [meta, setMeta] = useState({ categories: [], users: [] });
    const followupsTable = useServerTable('crm/api/followups');
    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY_FORM);
    const [saving, setSaving] = useState(false);
    const [deleting, setDeleting] = useState(null);
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();

    useEffect(() => {
        (async () => {
            try {
                const [metaRes, contactsRes] = await Promise.all([
                    axios.get('crm/api/contacts/meta'),
                    fetchAllPages('crm/api/contacts'),
                ]);
                setMeta(metaRes.data.data || { categories: [], users: [] });
                setContacts(contactsRes);
            } catch (e) { /* non-fatal */ }
        })();
    }, []);

    const openForm = (followup = null) => {
        setEditing(followup);
        setForm(followup ? {
            contact_id: followup.contact_id,
            sale_id: followup.sale_id || '',
            category_id: followup.category_id || '',
            title: followup.title,
            description: followup.description || '',
            start_datetime: (followup.start_datetime || '').replace(' ', 'T').slice(0, 16),
            end_datetime: (followup.end_datetime || '').replace(' ', 'T').slice(0, 16),
            type: followup.type,
            is_recurring: false,
            recurrence_interval: '',
            recurrence_type: '',
            assigned_to: followup.assigned_to || '',
        } : EMPTY_FORM);
        setFormOpen(true);
    };

    const save = () => guard(async () => {
        setSaving(true);
        const payload = {
            ...form,
            start_datetime: form.start_datetime?.replace('T', ' '),
            end_datetime: form.end_datetime ? form.end_datetime.replace('T', ' ') : null,
        };
        try {
            if (editing) {
                await axios.put(`crm/api/followups/${editing.id}`, payload);
                toast.success(t('Follow-up updated'));
            } else {
                const res = await axios.post('crm/api/followups', { ...payload, client_request_id: requestId() });
                toast.success(res.data.message || t('Follow-up created'));
                rotateRequestId();
            }
            setFormOpen(false);
            followupsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to save follow-up'));
        } finally {
            setSaving(false);
        }
    });

    const setStatus = async (followup, status) => {
        try {
            await axios.put(`crm/api/followups/${followup.id}/status`, { status });
            toast.success(t('Marked {status}', { status }));
            followupsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Failed to update status'));
        }
    };

    const destroy = async () => {
        try {
            await axios.delete(`crm/api/followups/${deleting.id}`);
            toast.success(t('Follow-up deleted'));
            setDeleting(null);
            followupsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Delete failed'));
        }
    };

    const contactName = (c) => c ? (`${c.first_name || ''} ${c.last_name || ''}`.trim() || c.company_name || `#${c.id}`) : '—';

    const columns = useMemo(() => [
        { key: 'title', label: t('Title'), render: (r) => <span className="font-medium whitespace-nowrap">{r.title}</span> },
        { key: 'contact', label: t('Contact'), render: (r) => <span className="text-xs whitespace-nowrap">{contactName(r.contact)}</span> },
        { key: 'type', label: t('Type'), sortable: true, render: (r) => <span className="text-xs whitespace-nowrap">{TYPE_LABEL[r.type] || r.type}</span> },
        { key: 'category', label: t('Category'), render: (r) => r.category ? (
            <span className="inline-flex items-center gap-1.5 text-xs whitespace-nowrap">
                <span className="w-2.5 h-2.5 rounded-full" style={{ backgroundColor: r.category.color_code || '#94a3b8' }} />
                {r.category.name}
            </span>
        ) : <span className="text-xs text-slate-400">—</span> },
        { key: 'start_datetime', label: t('Start'), sortable: true, render: (r) => <span className="text-xs whitespace-nowrap">{formatDateTime(r.start_datetime)}</span> },
        { key: 'end_datetime', label: t('End'), render: (r) => <span className="text-xs whitespace-nowrap">{r.end_datetime ? formatDateTime(r.end_datetime) : '—'}</span> },
        { key: 'sale', label: t('Invoice'), render: (r) => <span className="text-xs font-mono whitespace-nowrap">{r.sale?.invoice_no || '—'}</span> },
        { key: 'assignee', label: t('Assigned'), render: (r) => <span className="text-xs whitespace-nowrap">{r.assignee?.name || '—'}</span> },
        { key: 'status', label: t('Status'), sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${STATUS_BADGE[r.status] || ''}`}>{STATUS_LABELS[r.status] || r.status}</span>
        ) },
    ], [formatDateTime, t]);

    const rowActions = useMemo(() => canManage ? [
        { label: t('Mark Completed'), icon: CheckCircle2, show: (r) => ['scheduled', 'overdue'].includes(r.status), onClick: (r) => setStatus(r, 'completed') },
        { label: t('Cancel'), icon: XCircle, show: (r) => ['scheduled', 'overdue'].includes(r.status), onClick: (r) => setStatus(r, 'cancelled') },
        { label: t('Edit'), icon: Pencil, onClick: (r) => openForm(r) },
        { label: t('Delete'), icon: Trash2, danger: true, onClick: (r) => setDeleting(r) },
    ] : [], [canManage, t]);

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'status', label: t('Status'), options: [
            { value: 'scheduled', label: t('Scheduled') }, { value: 'completed', label: t('Completed') },
            { value: 'cancelled', label: t('Cancelled') }, { value: 'overdue', label: t('Overdue') },
        ] },
        { key: 'type', label: t('Type'), options: [
            { value: 'lead_followup', label: t('Lead Follow-up') },
            { value: 'customer_followup', label: t('Customer Follow-up') },
            { value: 'invoice_followup', label: t('Invoice Follow-up') },
        ] },
        { key: 'category_id', label: t('Category'), options: (meta.categories || []).map((c) => ({ value: String(c.id), label: c.name })) },
        { key: 'assigned_to', label: t('Assigned To'), options: (meta.users || []).map((u) => ({ value: String(u.id), label: u.name })) },
    ], [meta]);

    return (
        <div className="space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">{t('Follow-ups')}</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">{t('Scheduled activities against leads, customers and overdue invoices')}</p>
                </div>
                {canManage && <Button icon={Plus} onClick={() => openForm()}>{t('New Follow-up')}</Button>}
            </div>

            <FilterDropdown variant="section" storageKey="crm:followup-filters" filters={filterConfig} values={followupsTable.filterValues} onChange={followupsTable.onFilterChange} onClear={() => followupsTable.onFilterChange({})} />

            <DataTable
                title={t('Follow-ups')}
                columns={columns}
                {...followupsTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="crm-followups"
                emptyMessage={t('No follow-ups scheduled.')}
                rowActions={rowActions}
                showAddedOn={false}
                actions={
                    <DateRangePicker
                        startDate={followupsTable.filterValues.start_date || ''}
                        endDate={followupsTable.filterValues.end_date || ''}
                        onChange={(s, e) => followupsTable.onFilterChange({ ...followupsTable.filterValues, start_date: s || '', end_date: e || '' })}
                    />
                }
            />

            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? t('Edit Follow-up') : t('New Follow-up')} size="lg">
                <div className="space-y-6">
                    <FormSection title={t('Follow-up Details')} icon={FileText}>
                        <div className="sm:col-span-2">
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
                        <div className="sm:col-span-2">
                            <FormLabel>{t('Title')} *</FormLabel>
                            <input value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        <div>
                            <FormLabel>{t('Type')} *</FormLabel>
                            <select value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })}
                                className={`${inputCls} mt-1.5`}>
                                {Object.entries(TYPE_LABEL).map(([v, l]) => <option key={v} value={v}>{t('{label} Follow-up', { label: l })}</option>)}
                            </select>
                        </div>
                        <div>
                            <FormLabel>{t('Category')}</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={meta.categories || []}
                                    value={form.category_id}
                                    onChange={(v) => setForm({ ...form, category_id: v })}
                                    placeholder={t('Select category')}
                                    dropdownFixed
                                />
                            </div>
                        </div>
                    </FormSection>

                    <FormSection title={t('Schedule')} icon={CalendarClock}>
                        <div>
                            <FormLabel>{t('Start')} *</FormLabel>
                            <input type="datetime-local" value={form.start_datetime} onChange={(e) => setForm({ ...form, start_datetime: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        <div>
                            <FormLabel>{t('End')}</FormLabel>
                            <input type="datetime-local" value={form.end_datetime} onChange={(e) => setForm({ ...form, end_datetime: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        <div>
                            <FormLabel>{t('Assigned To')}</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={meta.users || []}
                                    value={form.assigned_to}
                                    onChange={(v) => setForm({ ...form, assigned_to: v })}
                                    placeholder={t('Me')}
                                    dropdownFixed
                                />
                            </div>
                        </div>
                    </FormSection>

                    <FormSection title={t('Notes')} icon={StickyNote} columns={1}>
                        <div>
                            <FormLabel>{t('Description')}</FormLabel>
                            <textarea value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} rows={3}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                    </FormSection>

                    {!editing && (
                        <FormSection title={t('Recurrence')} icon={Repeat}>
                            <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 sm:col-span-2">
                                <input type="checkbox" checked={form.is_recurring} onChange={(e) => setForm({ ...form, is_recurring: e.target.checked })} />
                                {t('Recurring')}
                            </label>
                            {form.is_recurring && (
                                <>
                                    <div>
                                        <FormLabel>{t('Every')}</FormLabel>
                                        <input type="number" min="1" max="365" value={form.recurrence_interval} onChange={(e) => setForm({ ...form, recurrence_interval: e.target.value })}
                                            className={`${inputCls} mt-1.5`} />
                                    </div>
                                    <div>
                                        <FormLabel>{t('Unit')}</FormLabel>
                                        <select value={form.recurrence_type} onChange={(e) => setForm({ ...form, recurrence_type: e.target.value })}
                                            className={`${inputCls} mt-1.5`}>
                                            <option value="">—</option>
                                            <option value="days">{t('Days')}</option>
                                            <option value="weeks">{t('Weeks')}</option>
                                            <option value="months">{t('Months')}</option>
                                        </select>
                                    </div>
                                </>
                            )}
                        </FormSection>
                    )}

                    <div className="flex justify-end gap-2">
                        <Button variant="danger_outline" size="sm" onClick={() => setFormOpen(false)}>{t('Cancel')}</Button>
                        <Button variant="primary" size="sm" onClick={save} disabled={saving}>
                            {saving ? t('Saving…') : editing ? t('Update Follow-up') : t('Create Follow-up')}
                        </Button>
                    </div>
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={destroy}
                itemName={deleting?.title || ''}
            />
        </div>
    );
}
