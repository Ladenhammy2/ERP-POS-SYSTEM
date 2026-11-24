import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from '../../../../components/shared/ToastProvider';
import Modal from '../../../../components/shared/Modal';
import AsyncSelect from '../../../../components/shared/AsyncSelect';
import { useT } from '../../../../components/shared';
import { LogIn, LogOut, Coffee, Play } from 'lucide-react';

/**
 * Manager-facing punch console — records a punch on behalf of any employee
 * through the admin clock endpoints (attendance.manage).
 */
export default function AdminPunchModal({ isOpen, onClose, onPunched }) {
    const [employeeId, setEmployeeId] = useState(null);
    const [loading, setLoading] = useState(null);
    const toast = useToast();
    const t = useT();

    const punch = async (endpoint, label) => {
        if (!employeeId) {
            toast.error(t('Select an employee first'));
            return;
        }
        setLoading(endpoint);
        try {
            await axios.post(`api/attendance/${endpoint}`, {
                employee_id: employeeId,
                timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
                source: 'MANUAL',
                verification_method: 'MANUAL',
            });
            toast.success(t('{action} recorded', { action: t(label) }));
            if (onPunched) onPunched();
        } catch (err) {
            toast.error(err.response?.data?.message || t('{action} failed', { action: t(label) }));
        } finally {
            setLoading(null);
        }
    };

    const actions = [
        { endpoint: 'clock-in', label: t('Clock In'), icon: LogIn, accent: 'hover:border-green-400 hover:bg-green-50 dark:hover:bg-green-900/10' },
        { endpoint: 'clock-out', label: t('Clock Out'), icon: LogOut, accent: 'hover:border-red-400 hover:bg-red-50 dark:hover:bg-red-900/10' },
        { endpoint: 'break/start', label: t('Break Start'), icon: Coffee, accent: 'hover:border-amber-400 hover:bg-amber-50 dark:hover:bg-amber-900/10' },
        { endpoint: 'break/end', label: t('Break End'), icon: Play, accent: 'hover:border-blue-400 hover:bg-blue-50 dark:hover:bg-blue-900/10' },
    ];

    return (
        <Modal isOpen={isOpen} onClose={onClose} title={t('Record Punch for Employee')} size="md">
            <div className="space-y-5">
                <div>
                    <label className="block text-sm font-medium text-gray-600 dark:text-slate-400 mb-1">{t('Employee')}</label>
                    <AsyncSelect
                        value={employeeId}
                        onChange={setEmployeeId}
                        endpoint="api/employees/search"
                        resolveEndpoint={(id) => `api/employees/${id}/lookup`}
                        itemLabel={(item) => item.name}
                        itemSublabel={(item) => item.employee_number}
                        placeholder={t('Search employee...')}
                    />
                </div>

                <div className="grid grid-cols-2 gap-3">
                    {actions.map(({ endpoint, label, icon: Icon, accent }) => (
                        <button
                            key={endpoint}
                            onClick={() => punch(endpoint, label)}
                            disabled={!employeeId || loading !== null}
                            className={`flex flex-col items-center gap-2 py-4 rounded-xl border-2 border-gray-200 dark:border-slate-700 text-gray-600 dark:text-slate-300 transition disabled:opacity-50 disabled:cursor-not-allowed ${accent}`}
                        >
                            <Icon className="w-6 h-6" />
                            <span className="text-sm font-medium">{loading === endpoint ? t('Recording…') : t(label)}</span>
                        </button>
                    ))}
                </div>

                <p className="text-xs text-gray-400 dark:text-slate-500">
                    {t('Punches are recorded at the current server time under the selected employee and audited under your account.')}
                </p>
            </div>
        </Modal>
    );
}
