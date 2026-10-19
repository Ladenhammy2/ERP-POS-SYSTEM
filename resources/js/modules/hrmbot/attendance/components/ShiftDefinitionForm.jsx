import React, { useState } from 'react';
import { FormContainer, FormLabel, Button } from '../../../../components/shared';

export default function ShiftDefinitionForm({ shift = null, onSubmit, onCancel, loading = false }) {
    const [form, setForm] = useState({
        name: shift?.name || '',
        start_time: shift?.start_time || '09:00',
        end_time: shift?.end_time || '17:00',
        crosses_midnight: shift?.crosses_midnight || false,
        grace_minutes: shift?.grace_minutes ?? 10,
        break_duration_minutes: shift?.break_duration_minutes ?? 60,
        is_active: shift?.is_active ?? true,
    });

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        onSubmit(form);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormContainer>
                <div>
                    <FormLabel required>Shift Name</FormLabel>
                    <input
                        type="text"
                        value={form.name}
                        onChange={(e) => handleChange('name', e.target.value)}
                        required
                        className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500 focus:border-transparent"
                        placeholder="e.g. Morning Shift"
                    />
                </div>

                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel required>Start Time</FormLabel>
                        <input
                            type="time"
                            value={form.start_time}
                            onChange={(e) => handleChange('start_time', e.target.value)}
                            required
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        />
                    </div>
                    <div>
                        <FormLabel required>End Time</FormLabel>
                        <input
                            type="time"
                            value={form.end_time}
                            onChange={(e) => handleChange('end_time', e.target.value)}
                            required
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        />
                    </div>
                </div>

                <div className="grid grid-cols-2 gap-4">
                    <div>
                        <FormLabel>Grace Minutes</FormLabel>
                        <input
                            type="number"
                            value={form.grace_minutes}
                            onChange={(e) => handleChange('grace_minutes', parseInt(e.target.value) || 0)}
                            min="0"
                            max="120"
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        />
                    </div>
                    <div>
                        <FormLabel>Break Duration (min)</FormLabel>
                        <input
                            type="number"
                            value={form.break_duration_minutes}
                            onChange={(e) => handleChange('break_duration_minutes', parseInt(e.target.value) || 0)}
                            min="0"
                            max="480"
                            className="w-full px-3 py-2 rounded-lg border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-800 text-sm text-gray-700 dark:text-slate-300 focus:ring-2 focus:ring-teal-500"
                        />
                    </div>
                </div>

                <div className="flex items-center gap-6">
                    <label className="flex items-center gap-2 text-sm text-gray-600 dark:text-slate-400">
                        <input
                            type="checkbox"
                            checked={form.crosses_midnight}
                            onChange={(e) => handleChange('crosses_midnight', e.target.checked)}
                            className="w-4 h-4 rounded text-teal-600 focus:ring-teal-500"
                        />
                        Crosses midnight
                    </label>
                    <label className="flex items-center gap-2 text-sm text-gray-600 dark:text-slate-400">
                        <input
                            type="checkbox"
                            checked={form.is_active}
                            onChange={(e) => handleChange('is_active', e.target.checked)}
                            className="w-4 h-4 rounded text-teal-600 focus:ring-teal-500"
                        />
                        Active
                    </label>
                </div>
            </FormContainer>

            <div className="flex justify-end gap-3 pt-2">
                <Button variant="danger_outline" onClick={onCancel} type="button">Cancel</Button>
                <Button variant="primary" type="submit" disabled={loading}>{loading ? 'Saving...' : shift ? 'Update Shift Definition' : 'Create Shift Definition'}</Button>
            </div>
        </form>
    );
}
