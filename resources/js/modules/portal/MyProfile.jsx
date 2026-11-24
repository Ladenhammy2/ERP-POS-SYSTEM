import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { User, Mail, Phone, Building2, Briefcase, Calendar, DollarSign, CreditCard, IdCard, Home, AlertCircle, Lock } from 'lucide-react';
import { useCurrencyFormatter, ChangePasswordModal, useT } from '../../components/shared';

export default function MyProfile() {
    const t = useT();
    const [profile, setProfile] = useState(null);
    const [loading, setLoading] = useState(true);
    const [showPasswordModal, setShowPasswordModal] = useState(false);
    const { formatAmount } = useCurrencyFormatter();

    useEffect(() => {
        axios.get('api/self/profile')
            .then((res) => setProfile(res.data.data))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, []);

    if (loading) {
        return <div className="text-center py-12 text-gray-400">{t('Loading profile...')}</div>;
    }

    if (!profile) {
        return (
            <div className="flex flex-col items-center justify-center py-12 text-gray-400">
                <AlertCircle className="w-12 h-12 mb-3" />
                <p>{t('No employee record linked to your account.')}</p>
            </div>
        );
    }

    const InfoRow = ({ icon: Icon, label, value }) => (
        <div className="flex items-start gap-3 py-3 border-b border-gray-100 dark:border-slate-800 last:border-0">
            <Icon className="w-5 h-5 text-gray-400 flex-shrink-0 mt-0.5" />
            <div className="flex-1 min-w-0">
                <p className="text-xs text-gray-500 dark:text-slate-400">{t(label)}</p>
                <p className="text-sm font-medium text-gray-800 dark:text-slate-200">{value || '-'}</p>
            </div>
        </div>
    );

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Profile')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Your personal and job information.')}</p>
                </div>
                <button
                    onClick={() => setShowPasswordModal(true)}
                    className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"
                >
                    <Lock className="w-4 h-4" /> {t('Change Password')}
                </button>
            </div>

            {/* Profile Header */}
            <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                <div className="flex items-center gap-4">
                    <div className="w-16 h-16 rounded-full bg-indigo-100 dark:bg-indigo-900/30 flex items-center justify-center">
                        <span className="text-2xl font-bold text-indigo-600 dark:text-indigo-400">
                            {profile.first_name?.[0]}{profile.last_name?.[0]}
                        </span>
                    </div>
                    <div>
                        <h3 className="text-lg font-bold text-gray-800 dark:text-white">{profile.first_name} {profile.last_name}</h3>
                        <p className="text-sm text-gray-500 dark:text-slate-400">{profile.job_title || t('Employee')} • {profile.department?.name || t('No Department')}</p>
                        <span className={`inline-flex mt-1 px-2 py-0.5 text-xs font-medium rounded-full ${profile.status === 'active' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'}`}>
                            {t(profile.status)}
                        </span>
                    </div>
                </div>
            </div>

            {/* Details Grid */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Personal Info */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Personal Information')}</h3>
                    <InfoRow icon={IdCard} label="Employee Number" value={profile.employee_number} />
                    <InfoRow icon={Mail} label="Email" value={profile.email} />
                    <InfoRow icon={Phone} label="Phone" value={profile.phone} />
                    <InfoRow icon={Calendar} label="Date of Birth" value={profile.date_of_birth} />
                    <InfoRow icon={IdCard} label="National ID" value={profile.national_id} />
                    <InfoRow icon={Home} label="Address" value={profile.address} />
                </div>

                {/* Job Info */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Job Information')}</h3>
                    <InfoRow icon={Building2} label="Department" value={profile.department?.name} />
                    <InfoRow icon={Briefcase} label="Job Title" value={profile.job_title} />
                    <InfoRow icon={Calendar} label="Date of Hire" value={profile.date_of_hire} />
                    <InfoRow icon={User} label="Employment Type" value={t(profile.employment_type)} />
                    <InfoRow icon={DollarSign} label={t('Salary 1 ({cur})', { cur: profile.currency_1 || '—' })} value={formatAmount(profile.salary_1)} />
                    {profile.salary_2 && (
                        <InfoRow icon={DollarSign} label={t('Salary 2 ({cur})', { cur: profile.currency_2 || '—' })} value={formatAmount(profile.salary_2)} />
                    )}
                    <InfoRow icon={CreditCard} label="Bank Name" value={profile.bank_name} />
                    <InfoRow icon={CreditCard} label="Bank Account" value={profile.bank_account} />
                </div>

                {/* Emergency Contact */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6 lg:col-span-2">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Emergency Contact')}</h3>
                    <InfoRow icon={User} label="Contact Name" value={profile.emergency_contact_name} />
                    <InfoRow icon={Phone} label="Contact Phone" value={profile.emergency_contact_phone} />
                </div>
            </div>

            {/* Change Password Modal */}
            <ChangePasswordModal isOpen={showPasswordModal} onClose={() => setShowPasswordModal(false)} />
        </div>
    );
}
