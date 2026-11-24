import React, { useEffect, useState, useCallback } from 'react';
import axios from 'axios';
import { useToast } from '../../components/shared/ToastProvider';
import { useDateFormatter } from '../../components/shared/useDateFormatter';
import Modal from '../../components/shared/Modal';
import MyCorrectionForm from './MyCorrectionForm';
import { useT } from '../../components/shared';

const statusColors = {
    PENDING: 'bg-amber-100 text-amber-700 dark:bg-amber-900/30 dark:text-amber-400',
    APPROVED: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-400',
    REJECTED: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-400',
};

const statusLabels = { PENDING: 'Pending', APPROVED: 'Approved', REJECTED: 'Rejected' };

export default function MyCorrections() {
    const t = useT();
    const { formatDate, formatDateTime } = useDateFormatter();
    const [corrections, setCorrections] = useState([]);
    const [loading, setLoading] = useState(true);
    const [showForm, setShowForm] = useState(false);
    const [formLoading, setFormLoading] = useState(false);
    const toast = useToast();

    const fetchCorrections = useCallback(async () => {
        setLoading(true);
        try {
            const res = await axios.get('api/self/attendance/corrections');
            setCorrections(res.data.data);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to load corrections'));
        } finally {
            setLoading(false);
        }
    }, [toast]);

    useEffect(() => {
        fetchCorrections();
    }, [fetchCorrections]);

    const handleSubmit = async (formData) => {
        setFormLoading(true);
        try {
            await axios.post('api/self/attendance/corrections', formData);
            toast.success(t('Correction request submitted'));
            fetchCorrections();
            setShowForm(false);
        } catch (err) {
            toast.error(err.response?.data?.message || t('Failed to submit'));
        } finally {
            setFormLoading(false);
        }
    };

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Corrections')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Request corrections for missing or incorrect punches.')}</p>
                </div>
                <button
                    onClick={() => setShowForm(true)}
                    className="px-4 py-2 bg-teal-600 text-white rounded-lg text-sm font-medium hover:bg-teal-700 transition"
                >
                    {t('Request Correction')}
                </button>
            </div>

            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                {loading ? (
                    <p className="text-gray-400 dark:text-slate-500 text-sm">{t('Loading...')}</p>
                ) : corrections.length === 0 ? (
                    <p className="text-gray-400 dark:text-slate-500 text-sm">{t('No correction requests yet.')}</p>
                ) : (
                    <div className="overflow-x-auto">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="text-left text-gray-400 dark:text-slate-500 border-b border-gray-100 dark:border-slate-800">
                                    <th className="pb-2 font-medium">{t('Date')}</th>
                                    <th className="pb-2 font-medium">{t('Type')}</th>
                                    <th className="pb-2 font-medium">{t('Event')}</th>
                                    <th className="pb-2 font-medium">{t('Requested Time')}</th>
                                    <th className="pb-2 font-medium">{t('Reason')}</th>
                                    <th className="pb-2 font-medium">{t('Status')}</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-50 dark:divide-slate-800">
                                {corrections.map((c) => (
                                    <tr key={c.id}>
                                        <td className="py-2.5 text-gray-700 dark:text-slate-300">{formatDate(c.target_date) || c.target_date}</td>
                                        <td className="py-2.5 text-gray-700 dark:text-slate-300">{t(c.correction_type?.replace(/_/g, ' '))}</td>
                                        <td className="py-2.5 text-gray-500 dark:text-slate-400">{c.requested_event_type ? t(c.requested_event_type.replace(/_/g, ' ')) : '—'}</td>
                                        <td className="py-2.5 text-gray-500 dark:text-slate-400">{c.requested_time ? formatDateTime(c.requested_time) : '—'}</td>
                                        <td className="py-2.5 text-gray-500 dark:text-slate-400 max-w-xs truncate">{c.reason}</td>
                                        <td className="py-2.5">
                                            <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${statusColors[c.status] || ''}`}>
                                                {t(statusLabels[c.status] || c.status)}
                                            </span>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {showForm && (
                <Modal isOpen={showForm} onClose={() => setShowForm(false)} title={t('Request Correction')} size="md">
                    <MyCorrectionForm
                        onSubmit={handleSubmit}
                        onCancel={() => setShowForm(false)}
                        loading={formLoading}
                    />
                </Modal>
            )}
        </div>
    );
}
