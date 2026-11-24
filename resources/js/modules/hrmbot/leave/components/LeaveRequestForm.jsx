import React, { useState, useEffect, useMemo } from 'react';
import axios from 'axios';
import { FormLabel, FormSection, AsyncSelect, DateChooser, useT } from '../../../../components/shared';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function LeaveRequestForm({ request, employees, onSubmit, onCancel, loading }) {
    const t = useT();
    const [form, setForm] = useState({
        employee_id: '',
        leave_type_id: '',
        start_date: '',
        end_date: '',
        day_part: 'full',
        reason: '',
        notes: '',
    });

    const [totalDays, setTotalDays] = useState(0);
    const [calendarDays, setCalendarDays] = useState(0);
    const [balances, setBalances] = useState([]);
    const [balancesLoading, setBalancesLoading] = useState(false);

    useEffect(() => {
        if (request) {
            setForm({
                employee_id: String(request.employee_id || ''),
                leave_type_id: String(request.leave_type_id || ''),
                start_date: request.start_date || '',
                end_date: request.end_date || '',
                day_part: request.day_part || 'full',
                reason: request.reason || '',
                notes: request.notes || '',
            });
        }
    }, [request]);

    // Determine the year from the start date (or current year as fallback)
    const selectedYear = form.start_date ? new Date(form.start_date).getFullYear() : new Date().getFullYear();

    // Fetch leave balances for the selected employee
    useEffect(() => {
        if (!form.employee_id) {
            setBalances([]);
            return;
        }
        setBalancesLoading(true);
        axios.get(`api/leave-balances/employee/${form.employee_id}`, {
            params: { year: selectedYear },
        })
            .then((res) => setBalances(res.data.data || []))
            .catch(() => setBalances([]))
            .finally(() => setBalancesLoading(false));
    }, [form.employee_id, selectedYear]);

    useEffect(() => {
        if (!(form.employee_id && form.start_date && form.end_date)) {
            setTotalDays(0);
            setCalendarDays(0);
            return;
        }
        const start = new Date(form.start_date);
        const end = new Date(form.end_date);
        const diff = Math.floor((end - start) / (1000 * 60 * 60 * 24)) + 1;
        setCalendarDays(diff > 0 ? diff : 0);
        setTotalDays(diff > 0 ? diff : 0);
        // Server-truth working-day count — same engine the submit uses.
        axios.get('api/leave-requests/working-days', {
            params: {
                employee_id: form.employee_id,
                start_date: form.start_date,
                end_date: form.end_date,
                day_part: form.day_part,
            },
        })
            .then((res) => setTotalDays(parseFloat(res.data?.data?.working_days ?? diff)))
            .catch(() => {});
    }, [form.employee_id, form.start_date, form.end_date, form.day_part]);

    // Half days are single-date — collapse back to full when the span widens.
    useEffect(() => {
        if (form.day_part !== 'full' && form.start_date !== form.end_date) {
            setForm((p) => ({ ...p, day_part: 'full' }));
        }
    }, [form.start_date, form.end_date]);

    const spansTwoYears = form.start_date && form.end_date
        && new Date(form.start_date).getFullYear() !== new Date(form.end_date).getFullYear();

    // Find the matching balance for the selected leave type + year
    const selectedBalance = useMemo(() => {
        if (!form.leave_type_id) return null;
        return balances.find((b) =>
            String(b.leave_type_id) === String(form.leave_type_id)
            && Number(b.year) === Number(selectedYear)
        ) || null;
    }, [balances, form.leave_type_id, selectedYear]);

    // For edit mode: exclude the current request's pending days from the available calculation
    const availableDays = useMemo(() => {
        if (!selectedBalance) return null;
        let available = parseFloat(selectedBalance.available_days ?? 0);
        if (request && request.status === 'pending') {
            // Add back the current request's days since they're being edited, not newly requested
            available += parseFloat(request.total_days || 0);
        }
        return available;
    }, [selectedBalance, request]);

    const exceedsAvailable = availableDays !== null && totalDays > availableDays;

    const handleChange = (e) => {
        const { name, value } = e.target;
        setForm((prev) => ({ ...prev, [name]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit?.({ ...form, total_days: totalDays });
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormSection title={t('Request Details')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Employee')}</FormLabel>
                    <AsyncSelect
                        value={form.employee_id}
                        onChange={(val) => setForm((p) => ({ ...p, employee_id: val }))}
                        endpoint="api/employees/search"
                        resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(emp) => `${emp.first_name || ''} ${emp.last_name || ''}`.trim() || `#${emp.id}`}
                        itemSublabel={(emp) => emp.employee_code || emp.employee_number || emp.email || null}
                        placeholder={t('Select employee')}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Leave Type')}</FormLabel>
                    <AsyncSelect
                        value={form.leave_type_id}
                        onChange={(val) => setForm((prev) => ({ ...prev, leave_type_id: val }))}
                        endpoint="api/leave-types/search"
                        resolveEndpoint={(id) => `api/leave-types/${id}`}
                        valueKey="id"
                        itemLabel={(lt) => lt.name || `#${lt.id}`}
                        itemSublabel={(lt) => lt.code || null}
                        placeholder={t('Select leave type')}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Start Date')}</FormLabel>
                    <DateChooser
                        name="start_date"
                        value={form.start_date}
                        onChange={(val) => setForm((prev) => ({ ...prev, start_date: val }))}
                        required
                        buttonClassName={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('End Date')}</FormLabel>
                    <DateChooser
                        name="end_date"
                        value={form.end_date}
                        onChange={(val) => setForm((prev) => ({ ...prev, end_date: val }))}
                        required
                        minDate={form.start_date || ''}
                        buttonClassName={inputClass}
                    />
                </div>
                {form.start_date && form.start_date === form.end_date && (
                    <div>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Day Part')}</FormLabel>
                        <select name="day_part" value={form.day_part} onChange={handleChange} className={inputClass}>
                            <option value="full">{t('Full day')}</option>
                            <option value="first_half">{t('First half (morning)')}</option>
                            <option value="second_half">{t('Second half (afternoon)')}</option>
                        </select>
                    </div>
                )}
            </FormSection>

            {spansTwoYears && (
                <div className="rounded-lg border border-amber-200 dark:border-amber-800 bg-amber-50 dark:bg-amber-900/20 p-3 text-sm text-amber-700 dark:text-amber-300">
                    {t('This request spans two leave years — it will be split into separate year-segment requests, each drawing from its own year\'s balance.')}
                </div>
            )}

            {/* Balance info for the selected employee + leave type */}
            {form.employee_id && form.leave_type_id && (
                <div className="rounded-lg border border-gray-200 dark:border-slate-700 bg-gray-50 dark:bg-slate-800/50 p-4">
                    {balancesLoading ? (
                        <p className="text-sm text-gray-500 dark:text-slate-400">{t('Loading balance...')}</p>
                    ) : !selectedBalance ? (
                        <p className="text-sm text-red-600 dark:text-red-400">
                            {t('No leave balance allocated for this leave type in {year}. A balance must be allocated before submitting a request.', { year: selectedYear })}
                        </p>
                    ) : (
                        <div className="grid grid-cols-2 sm:grid-cols-5 gap-3">
                            <div>
                                <div className="text-xs text-gray-500 dark:text-slate-400">{t('Allocated')}</div>
                                <div className="text-sm font-semibold text-gray-800 dark:text-slate-200">
                                    {parseFloat(selectedBalance.allocated_days || 0).toFixed(1)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-500 dark:text-slate-400">{t('Carried Fwd')}</div>
                                <div className="text-sm font-semibold text-gray-800 dark:text-slate-200">
                                    {parseFloat(selectedBalance.carried_forward_days || 0).toFixed(1)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-500 dark:text-slate-400">{t('Used')}</div>
                                <div className="text-sm font-semibold text-gray-800 dark:text-slate-200">
                                    {parseFloat(selectedBalance.used_days || 0).toFixed(1)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-500 dark:text-slate-400">{t('Pending')}</div>
                                <div className="text-sm font-semibold text-amber-600 dark:text-amber-400">
                                    {parseFloat(selectedBalance.pending_days || 0).toFixed(1)}
                                </div>
                            </div>
                            <div>
                                <div className="text-xs text-gray-500 dark:text-slate-400">{t('Available')}</div>
                                <div className={`text-sm font-bold ${availableDays < 0 ? 'text-red-600 dark:text-red-400' : 'text-indigo-600 dark:text-indigo-400'}`}>
                                    {availableDays !== null ? availableDays.toFixed(1) : '—'}
                                </div>
                            </div>
                        </div>
                    )}
                </div>
            )}

            {calendarDays > 0 && (
                <div className={`rounded-lg p-3 text-center ${exceedsAvailable || totalDays <= 0 ? 'bg-red-50 dark:bg-red-900/20' : 'bg-indigo-50 dark:bg-indigo-900/20'}`}>
                    <span className="text-sm text-gray-600 dark:text-slate-400">{t('Total Leave Days:')} </span>
                    <span className={`text-lg font-bold ${exceedsAvailable ? 'text-red-600 dark:text-red-400' : 'text-indigo-600 dark:text-indigo-400'}`}>{totalDays}</span>
                    {calendarDays > totalDays && (
                        <span className="text-xs text-gray-500 dark:text-slate-400">{t('working days ({n} calendar days)', { n: calendarDays })}</span>
                    )}
                    {totalDays === 0 && calendarDays > 0 && (
                        <span className="block text-xs text-red-600 dark:text-red-400 mt-1">
                            {t('The selected range contains no working days for this employee.')}
                        </span>
                    )}
                    {exceedsAvailable && (
                        <span className="block text-xs text-red-600 dark:text-red-400 mt-1">
                            {t('Requested days exceed available balance ({n} days). The request will be rejected.', { n: availableDays?.toFixed(1) })}
                        </span>
                    )}
                </div>
            )}

            <FormSection title={t('Additional Information')} columns={1}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Reason')}</FormLabel>
                    <textarea name="reason" value={form.reason} onChange={handleChange} rows={2} className={inputClass} placeholder={t('Reason for leave...')} />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Notes')}</FormLabel>
                    <textarea name="notes" value={form.notes} onChange={handleChange} rows={2} className={inputClass} />
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onCancel} className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                    {t('Cancel')}
                </button>
                <button type="submit" disabled={loading || exceedsAvailable || (calendarDays > 0 && totalDays <= 0) || (form.employee_id && form.leave_type_id && !selectedBalance)} className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                    {loading ? t('Saving...') : request ? t('Update Leave Request') : t('Create Leave Request')}
                </button>
            </div>
        </form>
    );
}
