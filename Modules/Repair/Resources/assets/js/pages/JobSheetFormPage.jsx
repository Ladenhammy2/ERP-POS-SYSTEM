import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { ArrowLeft, Plus, Trash2 } from 'lucide-react';
import {
    Button, FormLabel, FormSection, AsyncSelect, Modal, useToast, fetchAllPages, useCurrencyFormatter, useIdempotentSubmit, useT,
} from '@shared';

const inputCls = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-sm text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function JobSheetFormPage({ permissions = [], job = null, onBack, onSaved }) {
    const toast = useToast();
    const t = useT();
    const { formatCurrency } = useCurrencyFormatter();
    const { requestId, rotateRequestId, guard } = useIdempotentSubmit();
    const editing = !!job?.id;

    const [saving, setSaving] = useState(false);
    const [brands, setBrands] = useState([]);
    const [models, setModels] = useState([]);
    const [statuses, setStatuses] = useState([]);
    const [checklists, setChecklists] = useState([]);
    const [technicians, setTechnicians] = useState([]);
    const [customerModal, setCustomerModal] = useState(false);
    const [newCustomer, setNewCustomer] = useState({ name: '', phone: '', email: '' });

    const [form, setForm] = useState({
        customer_id: job?.customer_id || '',
        brand_id: job?.brand_id || '',
        model_id: job?.model_id || '',
        serial_imei: job?.serial_imei || '',
        device_password: '',
        condition_notes: job?.condition_notes || '',
        checklist_id: job?.checklist_id || '',
        checklist_results: job?.checklist_results || [],
        issue_description: job?.issue_description || '',
        technician_notes: job?.technician_notes || '',
        technician_id: job?.technician_id || '',
        status_id: job?.status_id || '',
        expected_delivery_at: job?.expected_delivery_at?.slice(0, 10) || '',
        estimated_charge: job?.estimated_charge || '',
        warranty_days: job?.warranty_days ?? '',
    });
    const [parts, setParts] = useState(
        (job?.parts || [])
            .filter((p) => ['estimated', 'allocated'].includes(p.status))
            .map((p) => ({ product_id: p.product_id, quantity: p.quantity, unit_price: p.unit_price, product: p.product }))
    );

    useEffect(() => {
        axios.get('repair/api/statuses').then((r) => setStatuses(r.data.data || [])).catch(() => {});
        // Company default warranty — intake can still override per job.
        if (!editing) {
            axios.get('repair/api/settings').then((r) => {
                const days = r.data.data?.default_warranty_days;
                if (days) setForm((f) => (f.warranty_days === '' ? { ...f, warranty_days: days } : f));
            }).catch(() => {});
        }
        axios.get('repair/api/checklists').then((r) => setChecklists((r.data.data || []).filter((c) => c.is_active))).catch(() => {});
        axios.get('repair/api/lookup/technicians').then((r) => setTechnicians(r.data.data || [])).catch(() => {});
        fetchAllPages('repair/api/brands').then((rows) => {
            setBrands(rows.filter((b) => b.is_active));
        }).catch(() => {});
    }, []);

    useEffect(() => {
        if (!form.brand_id) { setModels([]); return; }
        axios.get(`repair/api/brands/${form.brand_id}/models`).then((r) => {
            setModels((r.data.data || []).filter((m) => m.is_active));
        }).catch(() => setModels([]));
    }, [form.brand_id]);

    // When a checklist is picked, seed the results rows from its items.
    useEffect(() => {
        const tpl = checklists.find((c) => String(c.id) === String(form.checklist_id));
        if (tpl && !editing) {
            setForm((f) => ({ ...f, checklist_results: tpl.items.map((i) => ({ label: i.label, checked: false, note: '' })) }));
        }
    }, [form.checklist_id, checklists, editing]);

    const addPart = (product) => {
        if (!product) return;
        setParts((p) => [...p, { product_id: product.id, quantity: 1, unit_price: product.selling_price || 0, product }]);
    };

    const save = () => guard(async () => {
        setSaving(true);
        try {
            // client_request_id deduplicates double-submits server-side —
            // a retried POST replays the original ticket instead of
            // minting a second job sheet.
            const payload = { ...form, parts, client_request_id: requestId() };
            const res = editing
                ? await axios.put(`repair/api/job-sheets/${job.id}`, payload)
                : await axios.post('repair/api/job-sheets', payload);
            toast.success(res.data.message || t('Job sheet saved'));
            if (res.data.imei_warning) {
                toast.warning(t('Heads-up: {warning}', { warning: res.data.imei_warning }));
            }
            rotateRequestId();
            onSaved?.();
        } catch (e) {
            toast.error(e.response?.data?.message || t('Save failed'));
        } finally {
            setSaving(false);
        }
    });

    const createCustomer = async () => {
        try {
            const res = await axios.post('repair/api/lookup/customers', newCustomer);
            toast.success(t('Customer created'));
            setForm((f) => ({ ...f, customer_id: res.data.data.id }));
            setCustomerModal(false);
            setNewCustomer({ name: '', phone: '', email: '' });
        } catch (e) {
            toast.error(e.response?.data?.message || t('Could not create customer'));
        }
    };

    const setChecklistItem = (i, patch) => {
        setForm((f) => {
            const results = [...(f.checklist_results || [])];
            results[i] = { ...results[i], ...patch };
            return { ...f, checklist_results: results };
        });
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <Button variant="secondary" size="sm" icon={ArrowLeft} onClick={onBack}>{t('Back')}</Button>
                <h3 className="text-lg font-semibold text-gray-800 dark:text-white">
                    {editing ? t('Edit {no}', { no: job.job_sheet_no }) : t('New Job Sheet')}
                </h3>
            </div>

            <FormSection title={t('Customer & Device')}>
                <div className="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <div>
                        <FormLabel required>{t('Customer')}</FormLabel>
                        <div className="flex gap-2 mt-1.5">
                            <AsyncSelect
                                className="flex-1"
                                value={form.customer_id}
                                onChange={(v) => setForm({ ...form, customer_id: v })}
                                endpoint="repair/api/lookup/customers"
                                itemLabel={(c) => c.name}
                                itemSublabel={(c) => c.phone || c.code}
                                placeholder={t('Search customer…')}
                            />
                            <Button variant="secondary" size="sm" onClick={() => setCustomerModal(true)}>{t('New')}</Button>
                        </div>
                    </div>
                    <div>
                        <FormLabel>{t('Brand')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={form.brand_id} onChange={(e) => setForm({ ...form, brand_id: e.target.value, model_id: '' })}>
                            <option value="">{t('Select brand…')}</option>
                            {brands.map((b) => <option key={b.id} value={b.id}>{b.name}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Model')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={form.model_id} onChange={(e) => setForm({ ...form, model_id: e.target.value })} disabled={!form.brand_id}>
                            <option value="">{t('Select model…')}</option>
                            {models.map((m) => <option key={m.id} value={m.id}>{m.name}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Serial / IMEI')}</FormLabel>
                        <input className={`${inputCls} mt-1.5`} value={form.serial_imei} onChange={(e) => setForm({ ...form, serial_imei: e.target.value })} />
                    </div>
                    <div>
                        <FormLabel>{t('Device Password / Pattern')}</FormLabel>
                        <input
                            type="password"
                            className={`${inputCls} mt-1.5`}
                            value={form.device_password}
                            onChange={(e) => setForm({ ...form, device_password: e.target.value })}
                            placeholder={editing && job?.has_password ? t('•••••• (stored — leave blank to keep)') : t('Optional')}
                            autoComplete="off"
                        />
                    </div>
                    <div>
                        <FormLabel>{t('Expected Delivery')}</FormLabel>
                        <input type="date" className={`${inputCls} mt-1.5`} value={form.expected_delivery_at} onChange={(e) => setForm({ ...form, expected_delivery_at: e.target.value })} />
                    </div>
                    <div className="md:col-span-3">
                        <FormLabel>{t('Physical Condition')}</FormLabel>
                        <textarea className={`${inputCls} mt-1.5`} rows={2} value={form.condition_notes} onChange={(e) => setForm({ ...form, condition_notes: e.target.value })} placeholder={t('Scratches, dents, accessories received…')} />
                    </div>
                </div>
            </FormSection>

            <FormSection title={t('Intake Checklist')}>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Checklist Template')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={form.checklist_id} onChange={(e) => setForm({ ...form, checklist_id: e.target.value })}>
                            <option value="">{t('None')}</option>
                            {checklists.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
                        </select>
                    </div>
                </div>
                {!!form.checklist_results?.length && (
                    <div className="mt-4 space-y-2">
                        {form.checklist_results.map((item, i) => (
                            <div key={i} className="flex items-center gap-3">
                                <label className="flex items-center gap-2 min-w-[220px]">
                                    <input type="checkbox" checked={!!item.checked} onChange={(e) => setChecklistItem(i, { checked: e.target.checked })} className="rounded border-gray-300 text-indigo-600" />
                                    <span className="text-sm text-gray-700 dark:text-slate-300">{item.label}</span>
                                </label>
                                <input className={`${inputCls} flex-1`} placeholder={t('Note…')} value={item.note || ''} onChange={(e) => setChecklistItem(i, { note: e.target.value })} />
                            </div>
                        ))}
                    </div>
                )}
            </FormSection>

            <FormSection title={t('Issue & Assignment')}>
                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                    <div>
                        <FormLabel>{t('Customer Issue Description')}</FormLabel>
                        <textarea className={`${inputCls} mt-1.5`} rows={3} value={form.issue_description} onChange={(e) => setForm({ ...form, issue_description: e.target.value })} />
                    </div>
                    <div>
                        <FormLabel>{t('Internal Technician Notes')}</FormLabel>
                        <textarea className={`${inputCls} mt-1.5`} rows={3} value={form.technician_notes} onChange={(e) => setForm({ ...form, technician_notes: e.target.value })} />
                    </div>
                    <div>
                        <FormLabel>{t('Technician')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={form.technician_id} onChange={(e) => setForm({ ...form, technician_id: e.target.value })}>
                            <option value="">{t('Unassigned')}</option>
                            {technicians.map((tech) => <option key={tech.id} value={tech.id}>{tech.name}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Status')}</FormLabel>
                        <select className={`${inputCls} mt-1.5`} value={form.status_id} onChange={(e) => setForm({ ...form, status_id: e.target.value })}>
                            <option value="">{t('Default (Pending)')}</option>
                            {statuses.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
                        </select>
                    </div>
                    <div>
                        <FormLabel>{t('Estimated Charge')}</FormLabel>
                        <input type="number" min="0" step="0.01" className={`${inputCls} mt-1.5`} value={form.estimated_charge} onChange={(e) => setForm({ ...form, estimated_charge: e.target.value })} />
                    </div>
                    <div>
                        <FormLabel>{t('Warranty (days)')}</FormLabel>
                        <input type="number" min="0" max="3650" className={`${inputCls} mt-1.5`} value={form.warranty_days} onChange={(e) => setForm({ ...form, warranty_days: e.target.value })} placeholder={t('0 = none')} />
                    </div>
                </div>
            </FormSection>

            <FormSection title={t('Parts Allocation (no stock deducted until invoiced)')}>
                <div className="max-w-md">
                    <AsyncSelect
                        value=""
                        onChange={(v, item) => addPart(item)}
                        endpoint="repair/api/lookup/products"
                        itemLabel={(p) => `${p.name} (${p.sku})`}
                        itemSublabel={(p) => p.track_stock ? `${t('In stock:')} ${p.available_qty}` : t('Service')}
                        placeholder={t('Search parts to allocate…')}
                    />
                </div>
                {!!parts.length && (
                    <table className="w-full mt-4 text-sm">
                        <thead>
                            <tr className="text-left text-gray-500 dark:text-slate-400">
                                <th className="py-1">{t('Part')}</th><th className="py-1 w-28 text-right">{t('Qty')}</th><th className="py-1 w-32 text-right">{t('Unit Price')}</th><th className="w-10"></th>
                            </tr>
                        </thead>
                        <tbody>
                            {parts.map((p, i) => (
                                <tr key={i} className="border-t border-gray-100 dark:border-slate-700">
                                    <td className="py-1.5">{p.product?.name || `#${p.product_id}`}</td>
                                    <td className="py-1.5"><input type="number" min="0.01" step="0.01" className={`${inputCls} text-right`} value={p.quantity} onChange={(e) => { const n = [...parts]; n[i] = { ...n[i], quantity: e.target.value }; setParts(n); }} /></td>
                                    <td className="py-1.5"><input type="number" min="0" step="0.01" className={`${inputCls} text-right`} value={p.unit_price} onChange={(e) => { const n = [...parts]; n[i] = { ...n[i], unit_price: e.target.value }; setParts(n); }} /></td>
                                    <td className="py-1.5 text-right"><button type="button" onClick={() => setParts(parts.filter((_, x) => x !== i))} className="text-red-500 hover:text-red-700"><Trash2 className="w-4 h-4" /></button></td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                )}
            </FormSection>

            <div className="flex justify-end gap-2">
                <Button variant="secondary" onClick={onBack}>{t('Cancel')}</Button>
                <Button onClick={save} disabled={saving || !form.customer_id}>{saving ? t('Saving…') : editing ? t('Save Changes') : t('Create Job Sheet')}</Button>
            </div>

            <Modal isOpen={customerModal} onClose={() => setCustomerModal(false)} title={t('New Customer')} size="sm">
                <div className="space-y-4">
                    <div><FormLabel required>{t('Name')}</FormLabel><input className={`${inputCls} mt-1.5`} value={newCustomer.name} onChange={(e) => setNewCustomer({ ...newCustomer, name: e.target.value })} /></div>
                    <div><FormLabel>{t('Phone')}</FormLabel><input className={`${inputCls} mt-1.5`} value={newCustomer.phone} onChange={(e) => setNewCustomer({ ...newCustomer, phone: e.target.value })} /></div>
                    <div><FormLabel>{t('Email')}</FormLabel><input className={`${inputCls} mt-1.5`} value={newCustomer.email} onChange={(e) => setNewCustomer({ ...newCustomer, email: e.target.value })} /></div>
                </div>
                <div className="flex justify-end gap-2 mt-6">
                    <Button variant="secondary" onClick={() => setCustomerModal(false)}>{t('Cancel')}</Button>
                    <Button onClick={createCustomer} disabled={!newCustomer.name}>{t('Create')}</Button>
                </div>
            </Modal>
        </div>
    );
}
