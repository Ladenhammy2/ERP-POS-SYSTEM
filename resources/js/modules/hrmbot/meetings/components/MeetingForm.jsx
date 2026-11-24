import React, { useState, useEffect } from 'react';
import { FormSection, FormLabel, AsyncSelect, DateChooser, useT } from '../../../../components/shared';
import { useDateFormatter } from '../../../../components/shared/useDateFormatter';
import { X } from 'lucide-react';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function MeetingForm({ meeting, onSubmit, onCancel, loading }) {
    const t = useT();
    const { toDateInputValue } = useDateFormatter();
    const [form, setForm] = useState({
        title: '',
        description: '',
        agenda: '',
        meeting_date: toDateInputValue(new Date()),
        start_time: '09:00',
        end_time: '10:00',
        type: 'physical',
        location: '',
        meeting_link: '',
        organizer_user_id: '',
        notes: '',
        attendee_ids: [],
    });
    const [attendeeMap, setAttendeeMap] = useState({});
    const [attendeePickerKey, setAttendeePickerKey] = useState(0);

    useEffect(() => {
        if (meeting) {
            setForm({
                title: meeting.title || '',
                description: meeting.description || '',
                agenda: meeting.agenda || '',
                meeting_date: meeting.meeting_date ? toDateInputValue(meeting.meeting_date) : '',
                start_time: meeting.start_time || '09:00',
                end_time: meeting.end_time || '10:00',
                type: meeting.type || 'physical',
                location: meeting.location || '',
                meeting_link: meeting.meeting_link || '',
                organizer_user_id: meeting.organizer_user_id || '',
                notes: meeting.notes || '',
                attendee_ids: (meeting.attendees || []).map((a) => a.id),
            });
            setAttendeeMap(Object.fromEntries((meeting.attendees || []).map((a) => [String(a.id), a])));
        }
    }, [meeting, toDateInputValue]);

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
    };

    const handleOrganizerChange = (value) => {
        setForm((prev) => ({
            ...prev,
            organizer_user_id: value,
            attendee_ids: prev.attendee_ids.filter((id) => String(id) !== String(value)),
        }));
    };

    const handleAddAttendee = (value, user) => {
        if (!value || !user || String(value) === String(form.organizer_user_id)) return;
        setAttendeeMap((prev) => ({ ...prev, [String(user.id)]: user }));
        setForm((prev) => ({
            ...prev,
            attendee_ids: prev.attendee_ids.some((id) => String(id) === String(user.id))
                ? prev.attendee_ids
                : [...prev.attendee_ids, user.id],
        }));
        setAttendeePickerKey((key) => key + 1);
    };

    const handleRemoveAttendee = (id) => {
        setForm((prev) => ({
            ...prev,
            attendee_ids: prev.attendee_ids.filter((attendeeId) => String(attendeeId) !== String(id)),
        }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        const now = new Date();
        const selectedDateTime = new Date(`${form.meeting_date}T${form.start_time}:00`);
        if (selectedDateTime < now) {
            alert(t('The meeting date and time cannot be in the past. Please select a future date and time.'));
            return;
        }
        const payload = { ...form };
        if (payload.type === 'physical') {
            payload.meeting_link = '';
        } else if (payload.type === 'virtual') {
            payload.location = '';
        }
        onSubmit(payload);
    };

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <FormSection title={t('Meeting Details')} columns={2}>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Title *</FormLabel>
                    <input
                        type="text"
                        value={form.title}
                        onChange={(e) => handleChange('title', e.target.value)}
                        required
                        className={inputClass}
                        placeholder={t('e.g. Weekly Team Sync')}
                    />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Description')}</FormLabel>
                    <textarea
                        value={form.description}
                        onChange={(e) => handleChange('description', e.target.value)}
                        rows={2}
                        className={inputClass}
                        placeholder={t('Brief description of the meeting purpose')}
                    />
                </div>
                <div className="sm:col-span-2">
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Agenda')}</FormLabel>
                    <textarea
                        value={form.agenda}
                        onChange={(e) => handleChange('agenda', e.target.value)}
                        rows={3}
                        className={inputClass}
                        placeholder={t('Meeting agenda items, one per line')}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Schedule')} columns={3}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Meeting Date *</FormLabel>
                    <DateChooser
                        name="meeting_date"
                        value={form.meeting_date}
                        onChange={(value) => handleChange('meeting_date', value)}
                        required
                        minDate={toDateInputValue(new Date())}
                        buttonClassName={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Start Time *</FormLabel>
                    <input
                        type="time"
                        value={form.start_time}
                        onChange={(e) => handleChange('start_time', e.target.value)}
                        required
                        className={inputClass}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">End Time *</FormLabel>
                    <input
                        type="time"
                        value={form.end_time}
                        onChange={(e) => handleChange('end_time', e.target.value)}
                        required
                        className={inputClass}
                    />
                </div>
            </FormSection>

            <FormSection title={t('Type & Location')} columns={2}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Meeting Type *</FormLabel>
                    <select
                        value={form.type}
                        onChange={(e) => handleChange('type', e.target.value)}
                        className={inputClass}
                    >
                        <option value="physical">{t('Physical')}</option>
                        <option value="virtual">{t('Virtual')}</option>
                        <option value="hybrid">{t('Hybrid')}</option>
                    </select>
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Status')}</FormLabel>
                    <div className="px-3 py-2 border border-gray-200 dark:border-slate-700 rounded-lg bg-gray-50 dark:bg-slate-800/60 text-sm text-gray-500 dark:text-slate-400">
                        {t(meeting ? (meeting.status || 'scheduled') : 'scheduled')} — {t('managed by lifecycle actions')}
                    </div>
                </div>
                {(form.type === 'physical' || form.type === 'hybrid') && (
                    <div className={form.type === 'hybrid' ? 'sm:col-span-2' : ''}>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">
                            {t('Location')} {form.type === 'physical' ? '*' : t('(for in-person attendees)')}
                        </FormLabel>
                        <input
                            type="text"
                            value={form.location}
                            onChange={(e) => handleChange('location', e.target.value)}
                            required={form.type === 'physical'}
                            className={inputClass}
                            placeholder={t('e.g. Conference Room A')}
                        />
                    </div>
                )}
                {(form.type === 'virtual' || form.type === 'hybrid') && (
                    <div className={form.type === 'hybrid' ? 'sm:col-span-2' : ''}>
                        <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">
                            {t('Meeting Link')} {form.type === 'virtual' ? '*' : t('(for remote attendees)')}
                        </FormLabel>
                        <input
                            type="url"
                            value={form.meeting_link}
                            onChange={(e) => handleChange('meeting_link', e.target.value)}
                            required={form.type === 'virtual'}
                            className={inputClass}
                            placeholder={t('https://meet.google.com/xxx-xxxx-xxx')}
                        />
                    </div>
                )}
            </FormSection>

            <FormSection title={t('Organizer & Attendees')} columns={1}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">Organizer *</FormLabel>
                    <AsyncSelect
                        value={form.organizer_user_id}
                        onChange={handleOrganizerChange}
                        endpoint="api/users/search"
                        resolveEndpoint={(id) => `api/users/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(u) => u.name || `#${u.id}`}
                        itemSublabel={(u) => u.email || null}
                        placeholder={t('Select organizer')}
                    />
                </div>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-2">{t('Attendees')}</FormLabel>
                    <p className="text-xs text-gray-400 dark:text-slate-500 mb-2">{t('Selected attendees will receive an in-app and email notification about this meeting.')}</p>
                    <AsyncSelect
                        key={attendeePickerKey}
                        value=""
                        onChange={handleAddAttendee}
                        endpoint="api/users/search"
                        resolveEndpoint={(id) => `api/users/${id}/lookup`}
                        valueKey="id"
                        itemLabel={(u) => u.name || `#${u.id}`}
                        itemSublabel={(u) => u.email || null}
                        placeholder={t('Search attendee')}
                    />
                    {form.attendee_ids.length > 0 && (
                        <div className="mt-3 flex flex-wrap gap-2">
                            {form.attendee_ids.map((id) => {
                                const attendee = attendeeMap[String(id)];
                                return (
                                    <span
                                        key={id}
                                        className="inline-flex items-center gap-2 px-2.5 py-1 rounded-full bg-indigo-50 dark:bg-indigo-900/20 text-indigo-700 dark:text-indigo-300 text-xs"
                                    >
                                        <span>{attendee?.name || `#${id}`}</span>
                                        <button
                                            type="button"
                                            onClick={() => handleRemoveAttendee(id)}
                                            className="text-indigo-400 hover:text-indigo-700 dark:hover:text-indigo-100"
                                        >
                                            <X className="w-3.5 h-3.5" />
                                        </button>
                                    </span>
                                );
                            })}
                        </div>
                    )}
                    {form.attendee_ids.length > 0 && (
                        <p className="text-xs text-indigo-600 dark:text-indigo-400 mt-2">{t('{n} attendee(s) selected', { n: form.attendee_ids.length })}</p>
                    )}
                </div>
            </FormSection>

            <FormSection title={t('Notes')} columns={1}>
                <div>
                    <FormLabel className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Notes')}</FormLabel>
                    <textarea
                        value={form.notes}
                        onChange={(e) => handleChange('notes', e.target.value)}
                        rows={3}
                        className={inputClass}
                        placeholder={t('Any additional notes or reminders')}
                    />
                </div>
            </FormSection>

            <div className="flex justify-end gap-3 pt-2">
                <button
                    type="button"
                    onClick={onCancel}
                    className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                >
                    {t('Cancel')}
                </button>
                <button
                    type="submit"
                    disabled={loading}
                    className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                >
                    {loading ? t('Saving...') : meeting ? t('Update Meeting') : t('Create Meeting')}
                </button>
            </div>
        </form>
    );
}
