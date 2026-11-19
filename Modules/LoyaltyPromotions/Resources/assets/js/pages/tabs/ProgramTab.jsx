import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { Save, Settings } from 'lucide-react';
import { useToast, Button, FormLabel, useCurrencyFormatter } from '@shared';
import { toastLoadError } from '@app/lib/loadError';

const inputCls = 'w-full px-3 py-2 rounded-lg border border-slate-300 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-slate-800 dark:text-slate-200 focus:outline-none focus:ring-2 focus:ring-fuchsia-500';

export default function ProgramTab({ canManage }) {
    const toast = useToast();
    const { formatCurrency } = useCurrencyFormatter();
    const [program, setProgram] = useState(null);
    const [saving, setSaving] = useState(false);
    const [loading, setLoading] = useState(true);

    useEffect(() => {
        axios.get('loyalty/api/program')
            .then((res) => setProgram(res.data?.program || null))
            .catch((err) => toastLoadError(toast, err, 'Failed to load program'))
            .finally(() => setLoading(false));
    }, []);

    const set = (k, v) => setProgram((prev) => ({ ...prev, [k]: v }));

    const handleSave = async () => {
        setSaving(true);
        try {
            const res = await axios.put('loyalty/api/program', {
                is_active: !!program.is_active,
                program_name: program.program_name,
                earn_rate: Number(program.earn_rate),
                point_value: Number(program.point_value),
                min_points_to_redeem: Number(program.min_points_to_redeem),
                max_points_per_order: program.max_points_per_order ? Number(program.max_points_per_order) : null,
                max_discount_percentage: Number(program.max_discount_percentage),
                offline_max_points: program.offline_max_points ? Number(program.offline_max_points) : null,
                expiry_months: program.expiry_months ? Number(program.expiry_months) : null,
                rounding_rule: program.rounding_rule,
            });
            setProgram(res.data?.data || program);
            toast.success('Program settings saved');
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save program');
        } finally {
            setSaving(false);
        }
    };

    if (loading) return <div className="py-12 text-center text-slate-400">Loading program…</div>;
    if (!program) return <div className="py-12 text-center text-slate-400">Could not load program.</div>;

    return (
        <div className="max-w-3xl">
            <div className="bg-white dark:bg-slate-900 rounded-2xl border border-slate-200 dark:border-slate-800 p-6 space-y-5">
                <div className="flex items-center justify-between">
                    <h3 className="font-semibold text-slate-800 dark:text-white flex items-center gap-2">
                        <Settings className="w-4 h-4 text-fuchsia-500" /> Loyalty Program Settings
                    </h3>
                    <label className="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300">
                        <input type="checkbox" checked={!!program.is_active} onChange={(e) => set('is_active', e.target.checked)} className="rounded" disabled={!canManage} />
                        Program active
                    </label>
                </div>

                <div>
                    <FormLabel required>Program name</FormLabel>
                    <input className={inputCls} value={program.program_name || ''} onChange={(e) => set('program_name', e.target.value)} disabled={!canManage} />
                </div>

                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>Earn rate (pts per {formatCurrency(1)})</FormLabel>
                        <input type="number" step="0.0001" min="0.0001" className={inputCls} value={program.earn_rate ?? ''} onChange={(e) => set('earn_rate', e.target.value)} disabled={!canManage} />
                        <p className="text-xs text-slate-400 mt-1">e.g. 1 = one point per currency unit spent</p>
                    </div>
                    <div>
                        <FormLabel required>Point value</FormLabel>
                        <input type="number" step="0.0001" min="0.0001" className={inputCls} value={program.point_value ?? ''} onChange={(e) => set('point_value', e.target.value)} disabled={!canManage} />
                        <p className="text-xs text-slate-400 mt-1">Cash value of 1 point at redemption</p>
                    </div>
                    <div>
                        <FormLabel required>Min points to redeem</FormLabel>
                        <input type="number" min="0" className={inputCls} value={program.min_points_to_redeem ?? ''} onChange={(e) => set('min_points_to_redeem', e.target.value)} disabled={!canManage} />
                    </div>
                    <div>
                        <FormLabel>Max points per order</FormLabel>
                        <input type="number" min="1" className={inputCls} value={program.max_points_per_order ?? ''} onChange={(e) => set('max_points_per_order', e.target.value)} placeholder="Unlimited" disabled={!canManage} />
                    </div>
                    <div>
                        <FormLabel required>Max discount % of order</FormLabel>
                        <input type="number" min="1" max="100" className={inputCls} value={program.max_discount_percentage ?? ''} onChange={(e) => set('max_discount_percentage', e.target.value)} disabled={!canManage} />
                    </div>
                    <div>
                        <FormLabel>Offline max points per sale</FormLabel>
                        <input type="number" min="1" className={inputCls} value={program.offline_max_points ?? ''} onChange={(e) => set('offline_max_points', e.target.value)} placeholder="Same as online" disabled={!canManage} />
                        <p className="text-xs text-slate-400 mt-1">Extra cap applied to sales recorded while offline</p>
                    </div>
                    <div>
                        <FormLabel>Point expiry (months)</FormLabel>
                        <input type="number" min="1" className={inputCls} value={program.expiry_months ?? ''} onChange={(e) => set('expiry_months', e.target.value)} placeholder="Never expire" disabled={!canManage} />
                    </div>
                    <div>
                        <FormLabel required>Points rounding</FormLabel>
                        <select className={inputCls} value={program.rounding_rule || 'ROUND'} onChange={(e) => set('rounding_rule', e.target.value)} disabled={!canManage}>
                            <option value="FLOOR">Round down</option>
                            <option value="ROUND">Round to nearest</option>
                            <option value="CEIL">Round up</option>
                        </select>
                    </div>
                </div>

                {canManage && (
                    <div className="flex justify-end pt-2">
                        <Button variant="primary" size="sm" onClick={handleSave} loading={saving} icon={Save}>
                            Save Settings
                        </Button>
                    </div>
                )}
            </div>
        </div>
    );
}
