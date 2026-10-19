import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { FormContainer } from '../../../../components/shared';
import WeeklyPlanForm from '../components/WeeklyPlanForm';

export default function WeeklyPlanFormPage({ planId, onCancel }) {
    const [plan, setPlan] = useState(null);
    const [loading, setLoading] = useState(true);
    const [saving, setSaving] = useState(false);
    const toast = useToast();

    const fetchPlan = async () => {
        if (!planId) return;
        try {
            const res = await axios.get(`api/weekly-plans/${planId}`);
            setPlan(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to load weekly plan');
        }
    };

    const loadData = async () => {
        setLoading(true);
        await fetchPlan();
        setLoading(false);
    };

    useEffect(() => {
        loadData();
    }, [planId]);

    const handleSubmit = async (formData) => {
        setSaving(true);
        try {
            if (planId) {
                await axios.put(`api/weekly-plans/${planId}`, formData);
                toast.success('Weekly plan updated successfully');
            } else {
                await axios.post('api/weekly-plans', formData);
                toast.success('Weekly plan created as draft — submit it for approval from the list');
            }
            onCancel?.();
        } catch (err) {
            toast.error(err.response?.data?.message || 'Failed to save');
        } finally {
            setSaving(false);
        }
    };

    return (
        <FormContainer
            title={planId ? 'Edit Weekly Plan' : 'New Weekly Plan'}
            description={planId ? 'Update the weekly plan details.' : 'Create a new weekly visit plan for an employee.'}
            onBack={onCancel}
            backLabel="Back to Weekly Plans"
            loading={planId ? (loading || !plan) : loading}
        >
            <WeeklyPlanForm
                plan={plan}
                onSubmit={handleSubmit}
                onCancel={onCancel}
                loading={saving}
            />
        </FormContainer>
    );
}
