import React, { useMemo, useState } from 'react';
import axios from 'axios';
import { Plus, Pencil, Trash2, Sparkles } from 'lucide-react';
import {
    useToast, DataTable, Button, Modal, FormLabel, DeleteConfirmation,
    useServerTable, useDateFormatter, useT,
} from '@shared';
import { toastLoadError } from '@app/lib/loadError';

const STATUS_BADGE = {
    ACTIVE: 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300',
    DRAFT: 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
    PAUSED: 'bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300',
    EXPIRED: 'bg-rose-100 text-rose-700 dark:bg-rose-900/40 dark:text-rose-300',
};

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-800 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-fuchsia-500';
const num = (v) => (v === '' || v === null || v === undefined ? null : Number(v));
const list = (v) => (v || '').split(',').map((s) => s.trim()).filter(Boolean).map(Number).filter((n) => !isNaN(n));

const EMPTY = {
    name: '', type: 'PERCENTAGE_DISCOUNT', status: 'ACTIVE',
    starts_at: '', ends_at: '', priority: 0, stack_group: '',
    exclusive: false, requires_code: false, min_tier_id: '',
    max_redemptions: '', max_per_customer: '',
    // conditions
    c_min_spend: '', c_product_ids: '', c_category_ids: '', c_min_quantity: '',
    c_buy_quantity: '', c_bundle_product_ids: '',
    // effects
    e_percent: '', e_amount: '', e_per_unit: false, e_get_quantity: '',
    e_discount_percent: 100, e_bundle_price: '', e_free_count: '',
    // schedule
    s_days: [], s_start: '', s_end: '',
    // scope
    sc_branch_ids: '', sc_channels: [],
};

function fromPromo(p) {
    const c = p.conditions_json || {};
    const e = p.effects_json || {};
    const s = p.schedule_json || {};
    const sc = p.scope_json || {};
    return {
        name: p.name || '', type: p.type || 'PERCENTAGE_DISCOUNT', status: p.status || 'ACTIVE',
        starts_at: p.starts_at ? String(p.starts_at).slice(0, 16) : '',
        ends_at: p.ends_at ? String(p.ends_at).slice(0, 16) : '',
        priority: p.priority ?? 0, stack_group: p.stack_group || '',
        exclusive: !!p.exclusive, requires_code: !!p.requires_code,
        min_tier_id: p.min_tier_id || '',
        max_redemptions: p.max_redemptions ?? '', max_per_customer: p.max_per_customer ?? '',
        c_min_spend: c.min_spend ?? '', c_product_ids: (c.product_ids || []).join(','),
        c_category_ids: (c.category_ids || []).join(','), c_min_quantity: c.min_quantity ?? '',
        c_buy_quantity: c.buy_quantity ?? '', c_bundle_product_ids: (c.bundle_product_ids || []).join(','),
        e_percent: e.percent ?? '', e_amount: e.amount ?? '', e_per_unit: !!e.per_unit,
        e_get_quantity: e.get_quantity ?? '', e_discount_percent: e.discount_percent ?? 100,
        e_bundle_price: e.bundle_price ?? '', e_free_count: e.free_count ?? '',
        s_days: s.days || [], s_start: s.hours?.[0]?.start || '', s_end: s.hours?.[0]?.end || '',
        sc_branch_ids: (sc.branch_ids || []).join(','), sc_channels: sc.channels || [],
    };
}

function toPayload(f) {
    const conditions = {};
    const effects = {};
    if (f.c_min_spend !== '') conditions.min_spend = num(f.c_min_spend);
    if (f.c_product_ids) conditions.product_ids = list(f.c_product_ids);
    if (f.c_category_ids) conditions.category_ids = list(f.c_category_ids);
    if (f.c_min_quantity !== '') conditions.min_quantity = num(f.c_min_quantity);
    if (f.c_buy_quantity !== '') conditions.buy_quantity = num(f.c_buy_quantity);
    if (f.c_bundle_product_ids) conditions.bundle_product_ids = list(f.c_bundle_product_ids);

    if (f.e_percent !== '') effects.percent = num(f.e_percent);
    if (f.e_amount !== '') effects.amount = num(f.e_amount);
    if (f.e_per_unit) effects.per_unit = true;
    if (f.e_get_quantity !== '') effects.get_quantity = num(f.e_get_quantity);
    if (f.e_discount_percent !== '' && f.type === 'BOGO') effects.discount_percent = num(f.e_discount_percent);
    if (f.e_bundle_price !== '') effects.bundle_price = num(f.e_bundle_price);
    if (f.e_free_count !== '') effects.free_count = num(f.e_free_count);

    const schedule = {};
    if (f.s_days.length) schedule.days = f.s_days;
    if (f.s_start || f.s_end) schedule.hours = [{ start: f.s_start || '00:00', end: f.s_end || '23:59' }];

    const scope = {};
    if (f.sc_branch_ids) scope.branch_ids = list(f.sc_branch_ids);
    if (f.sc_channels.length) scope.channels = f.sc_channels;

    return {
        name: f.name.trim(), type: f.type, status: f.status,
        starts_at: f.starts_at || null, ends_at: f.ends_at || null,
        priority: num(f.priority) ?? 0, stack_group: f.stack_group || null,
        exclusive: f.exclusive, requires_code: f.requires_code,
        min_tier_id: num(f.min_tier_id), max_redemptions: num(f.max_redemptions),
        max_per_customer: num(f.max_per_customer),
        conditions_json: Object.keys(conditions).length ? conditions : null,
        effects_json: Object.keys(effects).length ? effects : null,
        schedule_json: Object.keys(schedule).length ? schedule : null,
        scope_json: Object.keys(scope).length ? scope : null,
    };
}

export default function PromotionsTab({ canManage }) {
    const toast = useToast();
    const t = useT();
    const TYPES = [
        { value: 'PERCENTAGE_DISCOUNT', label: t('Percentage Discount') },
        { value: 'FIXED_DISCOUNT', label: t('Fixed Amount Discount') },
        { value: 'BOGO', label: t('Buy X Get Y (BOGO)') },
        { value: 'BUNDLE', label: t('Bundle Price') },
        { value: 'CHEAPEST_FREE', label: t('Cheapest Item Free') },
        { value: 'TIER_DISCOUNT', label: t('Tier-based Discount') },
    ];
    const DAY_NAMES = [t('Mon'), t('Tue'), t('Wed'), t('Thu'), t('Fri'), t('Sat'), t('Sun')];
    const STATUS_LABELS = { ACTIVE: t('Active'), DRAFT: t('Draft'), PAUSED: t('Paused'), EXPIRED: t('Expired') };
    const SIM_LABELS = {
        sampled_sales_count: t('Sampled sales'), qualifying_sales_count: t('Qualifying sales'),
        qualifying_percentage: t('Qualifying %'), total_potential_discount: t('Total potential discount'),
        total_original_revenue: t('Total original revenue'), projected_revenue_impact_percent: t('Projected revenue impact %'),
    };
    const { formatDateTime } = useDateFormatter();
    const [showModal, setShowModal] = useState(false);
    const [editing, setEditing] = useState(null);
    const [form, setForm] = useState(EMPTY);
    const [saving, setSaving] = useState(false);
    const [itemToDelete, setItemToDelete] = useState(null);
    const [simResult, setSimResult] = useState(null);
    const [simulating, setSimulating] = useState(false);

    const table = useServerTable('loyalty/api/promotions', {
        defaultSort: 'priority',
        defaultDir: 'desc',
    });

    const set = (k, v) => setForm((prev) => ({ ...prev, [k]: v }));

    const openCreate = () => { setEditing(null); setForm(EMPTY); setSimResult(null); setShowModal(true); };
    const openEdit = (p) => { setEditing(p); setForm(fromPromo(p)); setSimResult(null); setShowModal(true); };

    const handleSave = async () => {
        if (!form.name.trim()) { toast.error(t('Promotion name is required')); return; }
        setSaving(true);
        try {
            const payload = toPayload(form);
            if (editing) {
                await axios.put(`loyalty/api/promotions/${editing.id}`, payload);
                toast.success(t('Promotion updated'));
            } else {
                await axios.post('loyalty/api/promotions', payload);
                toast.success(t('Promotion created'));
            }
            setShowModal(false);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save promotion'));
        } finally {
            setSaving(false);
        }
    };

    const handleDelete = async () => {
        if (!itemToDelete) return;
        try {
            await axios.delete(`loyalty/api/promotions/${itemToDelete.id}`);
            toast.success(t('Promotion deleted'));
            setItemToDelete(null);
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete promotion'));
            setItemToDelete(null);
        }
    };

    const handleSimulate = async () => {
        setSimulating(true);
        setSimResult(null);
        try {
            const payload = toPayload(form);
            const res = await axios.post('loyalty/api/promotions/simulate', {
                name: payload.name, type: payload.type,
                conditions_json: payload.conditions_json, effects_json: payload.effects_json,
                days: 30,
            });
            setSimResult(res.data?.data || null);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Simulation failed'));
        } finally {
            setSimulating(false);
        }
    };

    const describe = (p) => {
        const c = p.conditions_json || {};
        const e = p.effects_json || {};
        switch (p.type) {
            case 'PERCENTAGE_DISCOUNT': return t('{pct}% off{spend}', { pct: e.percent ?? 0, spend: c.min_spend ? ` ${t('over')} ${c.min_spend}` : '' });
            case 'FIXED_DISCOUNT': return t('{amount} off{unit}', { amount: e.amount ?? 0, unit: e.per_unit ? ` ${t('/unit')}` : '' });
            case 'BOGO': return t('Buy {buy} get {get} @ {pct}% off', { buy: c.buy_quantity ?? 1, get: e.get_quantity ?? 1, pct: e.discount_percent ?? 100 });
            case 'BUNDLE': return t('Bundle @ {price} ({n} items)', { price: e.bundle_price ?? 0, n: (c.bundle_product_ids || []).length });
            case 'CHEAPEST_FREE': return t('Cheapest {n} free (min {min})', { n: e.free_count ?? 1, min: c.min_quantity ?? 2 });
            case 'TIER_DISCOUNT': return t('{pct}% × tier multiplier', { pct: e.percent ?? 0 });
            default: return p.type;
        }
    };

    const columns = [
        { key: 'name', label: t('Promotion'), sortable: true, render: (p) => (
            <div>
                <div className="font-medium text-slate-700 dark:text-slate-200">{p.name}</div>
                <div className="text-xs text-slate-400">{describe(p)}</div>
            </div>
        ) },
        { key: 'type', label: t('Type'), sortable: true, render: (p) => (
            <span className="text-xs font-medium text-slate-500">{t(TYPES.find((ty) => ty.value === p.type)?.label || p.type)}</span>
        ) },
        { key: 'status', label: t('Status'), sortable: true, render: (p) => (
            <span className={`px-2 py-0.5 rounded-full text-xs font-medium ${STATUS_BADGE[p.status] || STATUS_BADGE.DRAFT}`}>{STATUS_LABELS[p.status] || p.status}</span>
        ) },
        { key: 'priority', label: t('Priority'), sortable: true, render: (p) => (
            <span className="text-slate-500">{p.priority}{p.exclusive ? ` · ${t('exclusive')}` : ''}</span>
        ) },
        { key: 'starts_at', label: t('Window'), sortable: true, render: (p) => (
            <div className="text-xs text-slate-500">
                <div>{p.starts_at ? formatDateTime(p.starts_at) : t('Any time')}</div>
                {p.ends_at && <div>→ {formatDateTime(p.ends_at)}</div>}
            </div>
        ) },
        { key: 'codes_count', label: t('Codes'), render: (p) => <span className="text-slate-500">{p.codes_count ?? 0}</span> },
    ];

    const rowActions = [
        { label: t('Edit'), icon: Pencil, show: () => canManage, onClick: openEdit },
        { label: t('Delete'), icon: Trash2, show: () => canManage, onClick: (p) => setItemToDelete(p) },
    ];

    const show = (k) => {
        const ty = form.type;
        return {
            percent: ['PERCENTAGE_DISCOUNT', 'TIER_DISCOUNT'].includes(ty),
            amount: ty === 'FIXED_DISCOUNT',
            bogo: ty === 'BOGO',
            bundle: ty === 'BUNDLE',
            cheapest: ty === 'CHEAPEST_FREE',
            minSpend: ['PERCENTAGE_DISCOUNT', 'FIXED_DISCOUNT'].includes(ty),
            itemScope: ['PERCENTAGE_DISCOUNT', 'FIXED_DISCOUNT', 'BOGO', 'CHEAPEST_FREE'].includes(ty),
        }[k];
    };

    return (
        <div className="space-y-4">
            <div className="flex justify-end">
                {canManage && (
                    <Button variant="primary" size="sm" onClick={openCreate} icon={Plus}>
                        {t('New Promotion')}
                    </Button>
                )}
            </div>

            <DataTable
                {...table.tableProps}
                columns={columns}
                rowActions={rowActions}
                searchPlaceholder={t('Search promotions...')}
                exportFilename="promotions"
                filters={[
                    { key: 'status', label: t('Status'), options: ['ACTIVE', 'DRAFT', 'PAUSED', 'EXPIRED'].map((s) => ({ value: s, label: STATUS_LABELS[s] })) },
                    { key: 'type', label: t('Type'), options: TYPES.map((ty) => ({ value: ty.value, label: ty.label })) },
                ]}
            />

            <Modal isOpen={showModal} onClose={() => setShowModal(false)} title={editing ? t('Edit Promotion') : t('New Promotion')} size="xl"
                footer={
                    <div className="flex items-center justify-between w-full">
                        <Button variant="secondary" size="sm" onClick={handleSimulate} loading={simulating} icon={Sparkles}>
                            {t('Simulate 30 days')}
                        </Button>
                        <div className="flex gap-2">
                            <Button variant="secondary" size="sm" onClick={() => setShowModal(false)}>{t('Cancel')}</Button>
                            <Button variant="primary" size="sm" onClick={handleSave} loading={saving}>{editing ? t('Update') : t('Create')}</Button>
                        </div>
                    </div>
                }>
                <div className="p-6 space-y-4 max-h-[70vh] overflow-y-auto">
                    <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div className="sm:col-span-2">
                            <FormLabel required>{t('Name')}</FormLabel>
                            <input className={inputCls} value={form.name} onChange={(e) => set('name', e.target.value)} placeholder={t('e.g. Weekend Flash Sale')} />
                        </div>
                        <div>
                            <FormLabel required>{t('Type')}</FormLabel>
                            <select className={inputCls} value={form.type} onChange={(e) => set('type', e.target.value)}>
                                {TYPES.map((ty) => <option key={ty.value} value={ty.value}>{t(ty.label)}</option>)}
                            </select>
                        </div>
                        <div>
                            <FormLabel>{t('Status')}</FormLabel>
                            <select className={inputCls} value={form.status} onChange={(e) => set('status', e.target.value)}>
                                {['ACTIVE', 'DRAFT', 'PAUSED', 'EXPIRED'].map((s) => <option key={s} value={s}>{t(s)}</option>)}
                            </select>
                        </div>
                        <div>
                            <FormLabel>{t('Starts at')}</FormLabel>
                            <input type="datetime-local" className={inputCls} value={form.starts_at} onChange={(e) => set('starts_at', e.target.value)} />
                        </div>
                        <div>
                            <FormLabel>{t('Ends at')}</FormLabel>
                            <input type="datetime-local" className={inputCls} value={form.ends_at} onChange={(e) => set('ends_at', e.target.value)} />
                        </div>
                    </div>

                    <div className="border-t border-slate-200 dark:border-slate-700 pt-4">
                        <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-3">{t('Effect')}</h4>
                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-4">
                            {show('percent') && (
                                <div>
                                    <FormLabel required>{t('Percent %')}</FormLabel>
                                    <input type="number" step="0.01" min="0" max="100" className={inputCls} value={form.e_percent} onChange={(e) => set('e_percent', e.target.value)} />
                                </div>
                            )}
                            {show('amount') && (
                                <>
                                    <div>
                                        <FormLabel required>{t('Amount off')}</FormLabel>
                                        <input type="number" step="0.01" min="0" className={inputCls} value={form.e_amount} onChange={(e) => set('e_amount', e.target.value)} />
                                    </div>
                                    <label className="flex items-center gap-2 mt-6 text-sm text-slate-600 dark:text-slate-300">
                                        <input type="checkbox" checked={form.e_per_unit} onChange={(e) => set('e_per_unit', e.target.checked)} className="rounded" />
                                        {t('Per unit')}
                                    </label>
                                </>
                            )}
                            {show('bogo') && (
                                <>
                                    <div>
                                        <FormLabel required>{t('Buy quantity')}</FormLabel>
                                        <input type="number" min="1" className={inputCls} value={form.c_buy_quantity} onChange={(e) => set('c_buy_quantity', e.target.value)} />
                                    </div>
                                    <div>
                                        <FormLabel required>{t('Get quantity')}</FormLabel>
                                        <input type="number" min="1" className={inputCls} value={form.e_get_quantity} onChange={(e) => set('e_get_quantity', e.target.value)} />
                                    </div>
                                    <div>
                                        <FormLabel>{t('Get discount % (100 = free)')}</FormLabel>
                                        <input type="number" min="0" max="100" className={inputCls} value={form.e_discount_percent} onChange={(e) => set('e_discount_percent', e.target.value)} />
                                    </div>
                                </>
                            )}
                            {show('bundle') && (
                                <>
                                    <div className="sm:col-span-2">
                                        <FormLabel required>{t('Bundle product IDs (comma-separated)')}</FormLabel>
                                        <input className={inputCls} value={form.c_bundle_product_ids} onChange={(e) => set('c_bundle_product_ids', e.target.value)} placeholder={t('e.g. 12,34,56')} />
                                    </div>
                                    <div>
                                        <FormLabel required>{t('Bundle price')}</FormLabel>
                                        <input type="number" step="0.01" min="0" className={inputCls} value={form.e_bundle_price} onChange={(e) => set('e_bundle_price', e.target.value)} />
                                    </div>
                                </>
                            )}
                            {show('cheapest') && (
                                <>
                                    <div>
                                        <FormLabel>{t('Min items in scope')}</FormLabel>
                                        <input type="number" min="2" className={inputCls} value={form.c_min_quantity} onChange={(e) => set('c_min_quantity', e.target.value)} placeholder="2" />
                                    </div>
                                    <div>
                                        <FormLabel>{t('Free cheapest items')}</FormLabel>
                                        <input type="number" min="1" className={inputCls} value={form.e_free_count} onChange={(e) => set('e_free_count', e.target.value)} placeholder="1" />
                                    </div>
                                </>
                            )}
                        </div>
                    </div>

                    <div className="border-t border-slate-200 dark:border-slate-700 pt-4">
                        <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-3">{t('Conditions & Scope')}</h4>
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                            {show('minSpend') && (
                                <div>
                                    <FormLabel>{t('Min spend (order level)')}</FormLabel>
                                    <input type="number" step="0.01" min="0" className={inputCls} value={form.c_min_spend} onChange={(e) => set('c_min_spend', e.target.value)} placeholder={t('Leave empty for line-level')} />
                                </div>
                            )}
                            {show('itemScope') && form.type !== 'CHEAPEST_FREE' && (
                                <div>
                                    <FormLabel>{t('Min line quantity')}</FormLabel>
                                    <input type="number" min="1" className={inputCls} value={form.c_min_quantity} onChange={(e) => set('c_min_quantity', e.target.value)} />
                                </div>
                            )}
                            {show('itemScope') && (
                                <>
                                    <div>
                                        <FormLabel>{t('Product IDs (comma-separated)')}</FormLabel>
                                        <input className={inputCls} value={form.c_product_ids} onChange={(e) => set('c_product_ids', e.target.value)} placeholder={t('All products')} />
                                    </div>
                                    <div>
                                        <FormLabel>{t('Category IDs (comma-separated)')}</FormLabel>
                                        <input className={inputCls} value={form.c_category_ids} onChange={(e) => set('c_category_ids', e.target.value)} placeholder={t('All categories')} />
                                    </div>
                                </>
                            )}
                            <div>
                                <FormLabel>{t('Min tier ID')}</FormLabel>
                                <input type="number" min="0" className={inputCls} value={form.min_tier_id} onChange={(e) => set('min_tier_id', e.target.value)} placeholder={t('Any tier')} />
                            </div>
                            <div>
                                <FormLabel>{t('Branch IDs (comma-separated)')}</FormLabel>
                                <input className={inputCls} value={form.sc_branch_ids} onChange={(e) => set('sc_branch_ids', e.target.value)} placeholder={t('All branches')} />
                            </div>
                        </div>
                        <div className="flex flex-wrap gap-4 mt-3 text-sm text-slate-600 dark:text-slate-300">
                            <label className="flex items-center gap-2">
                                <input type="checkbox" checked={form.exclusive} onChange={(e) => set('exclusive', e.target.checked)} className="rounded" />
                                {t('Exclusive (blocks other promos)')}
                            </label>
                            <label className="flex items-center gap-2">
                                <input type="checkbox" checked={form.requires_code} onChange={(e) => set('requires_code', e.target.checked)} className="rounded" />
                                {t('Requires promo code')}
                            </label>
                            <label className="flex items-center gap-2">
                                <input type="checkbox" checked={form.sc_channels.includes('pos')} onChange={(e) => set('sc_channels', e.target.checked ? [...form.sc_channels, 'pos'] : form.sc_channels.filter((c) => c !== 'pos'))} className="rounded" />
                                {t('POS channel only')}
                            </label>
                        </div>
                    </div>

                    <div className="border-t border-slate-200 dark:border-slate-700 pt-4">
                        <h4 className="text-sm font-semibold text-slate-700 dark:text-slate-300 mb-3">{t('Schedule & Limits')}</h4>
                        <div className="flex flex-wrap gap-2 mb-3">
                            {DAY_NAMES.map((d, i) => (
                                <button key={d} type="button"
                                    onClick={() => set('s_days', form.s_days.includes(i + 1) ? form.s_days.filter((x) => x !== i + 1) : [...form.s_days, i + 1])}
                                    className={`px-3 py-1 rounded-full text-xs font-medium border ${form.s_days.includes(i + 1) ? 'bg-fuchsia-100 border-fuchsia-400 text-fuchsia-700 dark:bg-fuchsia-900/40 dark:text-fuchsia-300' : 'border-slate-300 text-slate-500 dark:border-slate-600'}`}>
                                    {d}
                                </button>
                            ))}
                        </div>
                        <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
                            <div>
                                <FormLabel>{t('Hour start')}</FormLabel>
                                <input type="time" className={inputCls} value={form.s_start} onChange={(e) => set('s_start', e.target.value)} />
                            </div>
                            <div>
                                <FormLabel>{t('Hour end')}</FormLabel>
                                <input type="time" className={inputCls} value={form.s_end} onChange={(e) => set('s_end', e.target.value)} />
                            </div>
                            <div>
                                <FormLabel>{t('Max redemptions')}</FormLabel>
                                <input type="number" min="1" className={inputCls} value={form.max_redemptions} onChange={(e) => set('max_redemptions', e.target.value)} placeholder={t('Unlimited')} />
                            </div>
                            <div>
                                <FormLabel>{t('Max per customer')}</FormLabel>
                                <input type="number" min="1" className={inputCls} value={form.max_per_customer} onChange={(e) => set('max_per_customer', e.target.value)} placeholder={t('Unlimited')} />
                            </div>
                            <div>
                                <FormLabel>{t('Priority')}</FormLabel>
                                <input type="number" className={inputCls} value={form.priority} onChange={(e) => set('priority', e.target.value)} />
                            </div>
                            <div>
                                <FormLabel>{t('Stack group')}</FormLabel>
                                <input className={inputCls} value={form.stack_group} onChange={(e) => set('stack_group', e.target.value)} placeholder={t('Optional')} />
                            </div>
                        </div>
                    </div>

                    {simResult && (
                        <div className="rounded-xl border border-indigo-200 dark:border-indigo-800 bg-indigo-50 dark:bg-indigo-900/20 p-4 text-sm">
                            <div className="font-semibold text-indigo-700 dark:text-indigo-300 mb-1">{t('30-day simulation')}</div>
                            <div className="text-slate-600 dark:text-slate-300 space-y-0.5">
                                {Object.entries(simResult).map(([k, v]) => (
                                    <div key={k} className="flex justify-between">
                                        <span className="capitalize">{SIM_LABELS[k] || k.replace(/_/g, ' ')}</span>
                                        <span className="font-medium">{typeof v === 'number' ? v.toLocaleString() : String(v)}</span>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}
                </div>
            </Modal>

            <DeleteConfirmation
                isOpen={!!itemToDelete}
                onClose={() => setItemToDelete(null)}
                onConfirm={handleDelete}
                title={t('Delete promotion?')}
                message={t('Delete "{name}"? Linked promo codes will remain but stop working.', { name: itemToDelete?.name })}
            />
        </div>
    );
}
