import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { ArrowLeft } from 'lucide-react';
import ActivityForm from '../components/ActivityForm';
import { useT } from '../../../../components/shared';

export default function ActivityFormPage({ activity, onBack }) {
    const [loading, setLoading] = useState(false);
    const toast = useToast();
    const t = useT();

    const handleSubmit = async (data) => {
        setLoading(true);
        try {
            if (activity) {
                await axios.put(`api/activities/${activity.id}`, data);
                toast.success(t('Activity updated successfully'));
            } else {
                await axios.post('api/activities', data);
                toast.success(t('Activity created successfully'));
            }
            onBack?.();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to save activity'));
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <button onClick={onBack} className="p-2 rounded-lg hover:bg-slate-100 dark:hover:bg-slate-800 transition">
                    <ArrowLeft className="w-5 h-5 text-slate-600 dark:text-slate-400" />
                </button>
                <h2 className="text-xl font-bold text-gray-800 dark:text-white">
                    {activity ? t('Edit Activity') : t('Create Activity')}
                </h2>
            </div>
            <ActivityForm activity={activity} onSubmit={handleSubmit} onCancel={onBack} loading={loading} />
        </div>
    );
}
