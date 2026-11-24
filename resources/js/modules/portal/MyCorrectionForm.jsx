import React, { useState } from 'react';
import { DateChooser, useT } from '../../components/shared';
import { useDateFormatter } from '../../components/shared/useDateFormatter';

export default function MyCorrectionForm({ onSubmit, onCancel, loading = false }) {
    const t = useT();
    const { toDateInputValue } = useDateFormatter();
    const [form, setForm] = useState({
        correction_type: 'MISSING_PUNCH',
        target_date: toDateInputValue(new Date()),
        requested_event_type: 'CLOCK_IN',
        requested_time: '',
        requested_status: 'PRESENT',
        reason: '',
    });

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    };

    const isStatusOverride = form.correction_type === 'STATUS_OVERRIDE';

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit({
            ...form,
            requested_time: form.requested_time || null,
            requested_status: isStatusOverride ? form.requested_status : null,
        });
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <div>
                <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Correction Type')}</label>
                <select
                    value={form.correction_type}
                    onChange={(e) => handleChange('correction_type', e.target.value)}
                    className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                >
                    <option value="MISSING_PUNCH">{t('Missing Punch')}</option>
                    <option value="TIME_ADJUSTMENT">{t('Time Adjustment')}</option>
                    <option value="STATUS_OVERRIDE">{t('Status Override')}</option>
                    <option value="MANUAL_ENTRY">{t('Manual Entry')}</option>
                </select>
            </div>

            <div>
                <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Target Date')}</label>
                <DateChooser
                    name="target_date"
                    value={form.target_date}
                    onChange={(val) => handleChange('target_date', val)}
                    required
                    buttonClassName="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                />
            </div>

            {isStatusOverride ? (
                <div>
                    <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Requested Status')}</label>
                    <select
                        value={form.requested_status}
                        onChange={(e) => handleChange('requested_status', e.target.value)}
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                    >
                        <option value="PRESENT">{t('Present')}</option>
                        <option value="ABSENT">{t('Absent')}</option>
                        <option value="LATE">{t('Late')}</option>
                        <option value="ON_LEAVE">{t('On Leave')}</option>
                        <option value="HOLIDAY">{t('Holiday')}</option>
                        <option value="INCOMPLETE">{t('Incomplete')}</option>
                    </select>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mt-1">{t('The daily summary status for the target date once approved.')}</p>
                </div>
            ) : (
                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Event Type')}</label>
                        <select
                            value={form.requested_event_type}
                            onChange={(e) => handleChange('requested_event_type', e.target.value)}
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        >
                            <option value="CLOCK_IN">{t('Clock In')}</option>
                            <option value="CLOCK_OUT">{t('Clock Out')}</option>
                            <option value="BREAK_START">{t('Break Start')}</option>
                            <option value="BREAK_END">{t('Break End')}</option>
                        </select>
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Requested Time')}</label>
                        <input
                            type="datetime-local"
                            value={form.requested_time}
                            onChange={(e) => handleChange('requested_time', e.target.value)}
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        />
                    </div>
                </div>
            )}

            <div>
                <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Reason')}</label>
                <textarea
                    value={form.reason}
                    onChange={(e) => handleChange('reason', e.target.value)}
                    required
                    rows={3}
                    className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                    placeholder={t('Explain why this correction is needed...')}
                />
            </div>

            <div className="flex justify-end gap-3 pt-2">
                <button type="button" onClick={onCancel} className="px-4 py-2 border border-red-300 dark:border-red-700 text-red-600 dark:text-red-400 rounded-lg text-sm font-medium hover:bg-red-50 dark:hover:bg-red-900/20 transition">
                    {t('Cancel')}
                </button>
                <button type="submit" disabled={loading} className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition disabled:opacity-50">
                    {loading ? t('Submitting...') : t('Create Correction Request')}
                </button>
            </div>
        </form>
    );
}
