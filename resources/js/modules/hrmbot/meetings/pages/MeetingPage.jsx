import React, { useState } from 'react';
import { useServerTable } from '../../../../components/shared';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import { Video } from 'lucide-react';
import MeetingTable from '../components/MeetingTable';
import { useT } from '../../../../components/shared';

export default function MeetingPage({ permissions = [], onAdd, onEdit, onView }) {
    const [activeTab, setActiveTab] = useState('all');
    const table = useServerTable('api/meetings', {
        baseParams: activeTab === 'all' ? {} : { view: activeTab },
        defaultSort: 'meeting_date',
        defaultDir: 'desc',
    });
    const counts = table.extra.counts || {};
    const toast = useToast();
    const t = useT();

    const handleDelete = async (item) => {
        try {
            await axios.delete(`api/meetings/${item.id}`);
            toast.success(t('Meeting deleted successfully'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to delete meeting'));
        }
    };

    const handleTransition = async (item, action) => {
        try {
            const res = await axios.post(`api/meetings/${item.id}/${action}`);
            toast.success(res.data?.message || t('Meeting updated'));
            table.refresh();
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to update meeting'));
        }
    };

    const tabs = [
        { key: 'all', label: t('All Meetings'), count: counts.all },
        { key: 'upcoming', label: t('Upcoming'), count: counts.upcoming },
        { key: 'completed', label: t('Completed'), count: counts.completed },
        { key: 'cancelled', label: t('Cancelled'), count: counts.cancelled },
    ];

    return (
        <div className="space-y-6">
            <div className="flex items-center gap-3">
                <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                    <Video className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                </div>
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('Meeting Management')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Schedule, track, and manage company meetings.')}</p>
                </div>
            </div>

            <div className="flex gap-1 border-b border-gray-200 dark:border-slate-800">
                {tabs.map((tab) => (
                    <button
                        key={tab.key}
                        onClick={() => setActiveTab(tab.key)}
                        className={`px-4 py-2 text-sm font-medium transition border-b-2 -mb-px flex items-center gap-2 ${
                            activeTab === tab.key
                                ? 'border-indigo-600 text-indigo-600 dark:text-indigo-400'
                                : 'border-transparent text-gray-500 dark:text-slate-400 hover:text-gray-700 dark:hover:text-slate-200'
                        }`}
                    >
                        {tab.label}
                        {tab.count > 0 && (
                            <span className={`inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 text-xs font-semibold rounded-full ${
                                activeTab === tab.key
                                    ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300'
                                    : 'bg-gray-100 text-gray-600 dark:bg-slate-700 dark:text-slate-300'
                            }`}>
                                {tab.count}
                            </span>
                        )}
                    </button>
                ))}
            </div>

            <MeetingTable
                table={table}
                onEdit={onEdit}
                onDelete={handleDelete}
                onAdd={onAdd}
                onView={onView}
                onTransition={handleTransition}
                permissions={permissions}
            />
        </div>
    );
}
