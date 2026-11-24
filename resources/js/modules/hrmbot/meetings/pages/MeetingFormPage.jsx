import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { FormContainer, useT } from '../../../../components/shared';
import MeetingForm from '../components/MeetingForm';

export default function MeetingFormPage({ meetingId, onCancel }) {
    const [meeting, setMeeting] = useState(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();
    const t = useT();

    const fetchMeeting = async () => {
        if (!meetingId) return;
        try {
            const res = await axios.get(`api/meetings/${meetingId}`);
            setMeeting(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load meeting'));
        }
    };

    const loadData = async () => {
        setLoading(true);
        if (meetingId) await fetchMeeting();
        setLoading(false);
    };

    useEffect(() => {
        loadData();
    }, [meetingId]);

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (meetingId) {
                await axios.put(`api/meetings/${meetingId}`, formData);
                toast.success(t('Meeting updated successfully'));
            } else {
                await axios.post('api/meetings', formData);
                toast.success(t('Meeting created successfully'));
            }
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save meeting'));
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={meetingId ? t('Edit Meeting') : t('New Meeting')}
            description={meetingId ? t('Update the meeting details.') : t('Schedule a new meeting for your team.')}
            onBack={onCancel}
            backLabel={t('Back to Meetings')}
            loading={meetingId ? (loading || !meeting) : loading}
        >
            <MeetingForm
                meeting={meeting}
                onSubmit={handleSubmit}
                onCancel={onCancel}
                loading={saving}
            />
        </FormContainer>
    );
}
