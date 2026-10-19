import React, { useCallback, useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, CheckCircle2, XCircle, Pencil, Trash2, FileText, CalendarClock, StickyNote, Repeat } from 'lucide-react';
import {
    DataTable, Modal, Button, DeleteConfirmation, FilterDropdown,
    DateRangePicker, useToast, fetchAllPages, useServerTable, useDateFormatter, FormLabel, FormSection, AsyncSelect,
    BRANCH_FILTER, useIdempotentSubmit,
} from '@shared';
import { canImplied } from '../permissions';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

const STATUS_BADGE = {
    scheduled: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-400',
    completed: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    cancelled: 'bg-slate-200 text-slate-600 dark:bg-slate-700 dark:text-slate-300',
    overdue: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const TYPE_LABEL = {
    lead_followup: 'Lead',
    customer_followup: 'Customer',
    invoice_followup: 'Invoice',
};

const EMPTY_FORM = {
    contact_id: '', sale_id: '', category_id: '', title: '', description: '',
    start_datetime: '', end_datetime: '', type: 'lead_followup',
    is_recurring: false, recurrence_interval: '', recurrence_type: '', assigned_to: '',
};

export default function FollowupsPage({ permissions = [] }) {
    const toast = useToast();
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
                toast.success('Follow-up updated');
            } else {
                const res = await axios.post('crm/api/followups', { ...payload, client_request_id: requestId() });
                toast.success(res.data.message || 'Follow-up created');
                rotateRequestId();
            }
            setFormOpen(false);
            followupsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Failed to save follow-up');
        } finally {
            setSaving(false);
        }
    });

    const setStatus = async (followup, status) => {
        try {
            await axios.put(`crm/api/followups/${followup.id}/status`, { status });
            toast.success(`Marked ${status}`);
            followupsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Failed to update status');
        }
    };

    const destroy = async () => {
        try {
            await axios.delete(`crm/api/followups/${deleting.id}`);
            toast.success('Follow-up deleted');
            setDeleting(null);
            followupsTable.refresh();
        } catch (e) {
            toast.error(e.response?.data?.message || 'Delete failed');
        }
    };

    const contactName = (c) => c ? (`${c.first_name || ''} ${c.last_name || ''}`.trim() || c.company_name || `#${c.id}`) : '—';

    const columns = useMemo(() => [
        { key: 'title', label: 'Title', render: (r) => <span className="font-medium whitespace-nowrap">{r.title}</span> },
        { key: 'contact', label: 'Contact', render: (r) => <span className="text-xs whitespace-nowrap">{contactName(r.contact)}</span> },
        { key: 'type', label: 'Type', sortable: true, render: (r) => <span className="text-xs whitespace-nowrap">{TYPE_LABEL[r.type] || r.type}</span> },
        { key: 'category', label: 'Category', render: (r) => r.category ? (
            <span className="inline-flex items-center gap-1.5 text-xs whitespace-nowrap">
                <span className="w-2.5 h-2.5 rounded-full" style={{ backgroundColor: r.category.color_code || '#94a3b8' }} />
                {r.category.name}
            </span>
        ) : <span className="text-xs text-slate-400">—</span> },
        { key: 'start_datetime', label: 'Start', sortable: true, render: (r) => <span className="text-xs whitespace-nowrap">{formatDateTime(r.start_datetime)}</span> },
        { key: 'end_datetime', label: 'End', render: (r) => <span className="text-xs whitespace-nowrap">{r.end_datetime ? formatDateTime(r.end_datetime) : '—'}</span> },
        { key: 'sale', label: 'Invoice', render: (r) => <span className="text-xs font-mono whitespace-nowrap">{r.sale?.invoice_no || '—'}</span> },
        { key: 'assignee', label: 'Assigned', render: (r) => <span className="text-xs whitespace-nowrap">{r.assignee?.name || '—'}</span> },
        { key: 'status', label: 'Status', sortable: true, className: 'text-center', render: (r) => (
            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium capitalize ${STATUS_BADGE[r.status] || ''}`}>{r.status}</span>
        ) },
    ], [formatDateTime]);

    const rowActions = useMemo(() => canManage ? [
        { label: 'Mark Completed', icon: CheckCircle2, show: (r) => ['scheduled', 'overdue'].includes(r.status), onClick: (r) => setStatus(r, 'completed') },
        { label: 'Cancel', icon: XCircle, show: (r) => ['scheduled', 'overdue'].includes(r.status), onClick: (r) => setStatus(r, 'cancelled') },
        { label: 'Edit', icon: Pencil, onClick: (r) => openForm(r) },
        { label: 'Delete', icon: Trash2, danger: true, onClick: (r) => setDeleting(r) },
    ] : [], [canManage]);

    const filterConfig = useMemo(() => [
        BRANCH_FILTER,
        { key: 'status', label: 'Status', options: [
            { value: 'scheduled', label: 'Scheduled' }, { value: 'completed', label: 'Completed' },
            { value: 'cancelled', label: 'Cancelled' }, { value: 'overdue', label: 'Overdue' },
        ] },
        { key: 'type', label: 'Type', options: [
            { value: 'lead_followup', label: 'Lead Follow-up' },
            { value: 'customer_followup', label: 'Customer Follow-up' },
            { value: 'invoice_followup', label: 'Invoice Follow-up' },
        ] },
        { key: 'category_id', label: 'Category', options: (meta.categories || []).map((c) => ({ value: String(c.id), label: c.name })) },
        { key: 'assigned_to', label: 'Assigned To', options: (meta.users || []).map((u) => ({ value: String(u.id), label: u.name })) },
    ], [meta]);

    return (
        <div className="space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4">
                <div>
                    <h1 className="text-2xl font-bold text-gray-800 dark:text-white mb-1">Follow-ups</h1>
                    <p className="text-sm text-slate-500 dark:text-slate-400">Scheduled activities against leads, customers and overdue invoices</p>
                </div>
                {canManage && <Button icon={Plus} onClick={() => openForm()}>New Follow-up</Button>}
            </div>

            <FilterDropdown variant="section" storageKey="crm:followup-filters" filters={filterConfig} values={followupsTable.filterValues} onChange={followupsTable.onFilterChange} onClear={() => followupsTable.onFilterChange({})} />

            <DataTable
                title="Follow-ups"
                columns={columns}
                {...followupsTable.tableProps}
                searchable
                exportable
                permissions={permissions}
                exportFilename="crm-followups"
                emptyMessage="No follow-ups scheduled."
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

            <Modal isOpen={formOpen} onClose={() => setFormOpen(false)} title={editing ? 'Edit Follow-up' : 'New Follow-up'} size="lg">
                <div className="space-y-6">
                    <FormSection title="Follow-up Details" icon={FileText}>
                        <div className="sm:col-span-2">
                            <FormLabel>Contact *</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={contacts}
                                    value={form.contact_id}
                                    onChange={(v) => setForm({ ...form, contact_id: v })}
                                    itemLabel={contactName}
                                    itemSublabel={(c) => c.company_name || null}
                                    placeholder="Search contact"
                                    dropdownFixed
                                />
                            </div>
                        </div>
                        <div className="sm:col-span-2">
                            <FormLabel>Title *</FormLabel>
                            <input value={form.title} onChange={(e) => setForm({ ...form, title: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        <div>
                            <FormLabel>Type *</FormLabel>
                            <select value={form.type} onChange={(e) => setForm({ ...form, type: e.target.value })}
                                className={`${inputCls} mt-1.5`}>
                                {Object.entries(TYPE_LABEL).map(([v, l]) => <option key={v} value={v}>{l} Follow-up</option>)}
                            </select>
                        </div>
                        <div>
                            <FormLabel>Category</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={meta.categories || []}
                                    value={form.category_id}
                                    onChange={(v) => setForm({ ...form, category_id: v })}
                                    placeholder="Select category"
                                    dropdownFixed
                                />
                            </div>
                        </div>
                    </FormSection>

                    <FormSection title="Schedule" icon={CalendarClock}>
                        <div>
                            <FormLabel>Start *</FormLabel>
                            <input type="datetime-local" value={form.start_datetime} onChange={(e) => setForm({ ...form, start_datetime: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        <div>
                            <FormLabel>End</FormLabel>
                            <input type="datetime-local" value={form.end_datetime} onChange={(e) => setForm({ ...form, end_datetime: e.target.value })}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                        <div>
                            <FormLabel>Assigned To</FormLabel>
                            <div className="mt-1.5">
                                <AsyncSelect
                                    options={meta.users || []}
                                    value={form.assigned_to}
                                    onChange={(v) => setForm({ ...form, assigned_to: v })}
                                    placeholder="Me"
                                    dropdownFixed
                                />
                            </div>
                        </div>
                    </FormSection>

                    <FormSection title="Notes" icon={StickyNote} columns={1}>
                        <div>
                            <FormLabel>Description</FormLabel>
                            <textarea value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} rows={3}
                                className={`${inputCls} mt-1.5`} />
                        </div>
                    </FormSection>

                    {!editing && (
                        <FormSection title="Recurrence" icon={Repeat}>
                            <label className="flex items-center gap-2 text-sm text-slate-700 dark:text-slate-300 sm:col-span-2">
                                <input type="checkbox" checked={form.is_recurring} onChange={(e) => setForm({ ...form, is_recurring: e.target.checked })} />
                                Recurring
                            </label>
                            {form.is_recurring && (
                                <>
                                    <div>
                                        <FormLabel>Every</FormLabel>
                                        <input type="number" min="1" max="365" value={form.recurrence_interval} onChange={(e) => setForm({ ...form, recurrence_interval: e.target.value })}
                                            className={`${inputCls} mt-1.5`} />
                                    </div>
                                    <div>
                                        <FormLabel>Unit</FormLabel>
                                        <select value={form.recurrence_type} onChange={(e) => setForm({ ...form, recurrence_type: e.target.value })}
                                            className={`${inputCls} mt-1.5`}>
                                            <option value="">—</option>
                                            <option value="days">Days</option>
                                            <option value="weeks">Weeks</option>
                                            <option value="months">Months</option>
                                        </select>
                                    </div>
                                </>
                            )}
                        </FormSection>
                    )}

                    <div className="flex justify-end gap-2">
                        <Button variant="danger_outline" size="sm" onClick={() => setFormOpen(false)}>Cancel</Button>
                        <Button variant="primary" size="sm" onClick={save} disabled={saving}>
                            {saving ? 'Saving…' : editing ? 'Update Follow-up' : 'Create Follow-up'}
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
