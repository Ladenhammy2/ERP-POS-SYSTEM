import React, { useEffect, useMemo, useState } from 'react';
import axios from 'axios';
import { User, Mail, Phone, Building2, Briefcase, Shield, Calendar, AlertCircle, Lock, ShieldCheck } from 'lucide-react';
import { ChangePasswordModal, useT } from '../../components/shared';

export default function AdminProfile({ user }) {
    const t = useT();
    const [profile, setProfile] = useState(null);
    const [loading, setLoading] = useState(true);
    const [showPasswordModal, setShowPasswordModal] = useState(false);
    const [showGrantList, setShowGrantList] = useState(false);

    useEffect(() => {
        axios.get('api/auth/profile')
            .then((res) => setProfile(res.data.data))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, []);

    // Group `ns.action` codes into module rows: "Users — view · create · …"
    // (hook lives above the early returns — React error #310 otherwise)
    const permGroups = useMemo(() => {
        const groups = {};
        (profile?.permissions || []).forEach((code) => {
            const [ns, ...rest] = String(code).split('.');
            (groups[ns] ||= []).push(rest.join('.') || 'manage');
        });
        return Object.entries(groups).sort(([a], [b]) => a.localeCompare(b));
    }, [profile]);

    const moduleLabel = (ns) => ns.split(/[_-]/).map((w) => w.charAt(0).toUpperCase() + w.slice(1)).join(' ');
    const actionLabel = (a) => a.replace(/[._]/g, ' ');

    const InfoRow = ({ icon: Icon, label, value }) => (
        <div className="flex items-start gap-3 py-3 border-b border-gray-100 dark:border-slate-800 last:border-0">
            <Icon className="w-5 h-5 text-gray-400 flex-shrink-0 mt-0.5" />
            <div className="flex-1 min-w-0">
                <p className="text-xs text-gray-500 dark:text-slate-400">{label}</p>
                <p className="text-sm font-medium text-gray-800 dark:text-slate-200">{value || '-'}</p>
            </div>
        </div>
    );

    if (loading) {
        return <div className="text-center py-12 text-gray-400">{t('Loading profile...')}</div>;
    }

    if (!profile) {
        return (
            <div className="flex flex-col items-center justify-center py-12 text-gray-400">
                <AlertCircle className="w-12 h-12 mb-3" />
                <p>{t('Failed to load profile.')}</p>
            </div>
        );
    }

    const unrestricted = Boolean(profile.is_admin || profile.is_superadmin);

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">{t('My Profile')}</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">{t('Your account information and settings.')}</p>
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
                            {profile.name?.[0]?.toUpperCase() || 'U'}
                        </span>
                    </div>
                    <div>
                        <h3 className="text-lg font-bold text-gray-800 dark:text-white">{profile.name}</h3>
                        <p className="text-sm text-gray-500 dark:text-slate-400">{profile.role_name || profile.role} • {profile.department?.name || t('No Department')}</p>
                        <span className={`inline-flex mt-1 px-2 py-0.5 text-xs font-medium rounded-full ${profile.status === 'active' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'}`}>
                            {t(profile.status || 'active')}
                        </span>
                    </div>
                </div>
            </div>

            {/* Details Grid */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Account Info */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Account Information')}</h3>
                    <InfoRow icon={Mail} label={t('Email')} value={profile.email} />
                    <InfoRow icon={Phone} label={t('Phone')} value={profile.phone} />
                    <InfoRow icon={Shield} label={t('Role')} value={profile.role_name || profile.role} />
                    <InfoRow icon={Building2} label={t('Department')} value={profile.department?.name} />
                    <InfoRow icon={Calendar} label={t('Member Since')} value={profile.created_at ? new Date(profile.created_at).toLocaleDateString() : '-'} />
                </div>

                {/* Companies & Branches */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Access')}</h3>
                    <div className="py-3 border-b border-gray-100 dark:border-slate-800">
                        <p className="text-xs text-gray-500 dark:text-slate-400 mb-2">{t('Companies')}</p>
                        {profile.companies && profile.companies.length > 0 ? (
                            <div className="flex flex-wrap gap-2">
                                {profile.companies.map((c) => (
                                    <span key={c.id} className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium rounded-lg bg-indigo-50 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300">
                                        <Building2 className="w-3 h-3" /> {c.name}
                                    </span>
                                ))}
                            </div>
                        ) : (
                            <p className="text-sm text-gray-400">{t('No companies assigned')}</p>
                        )}
                    </div>
                    <div className="py-3">
                        <p className="text-xs text-gray-500 dark:text-slate-400 mb-2">{t('Branches')}</p>
                        {profile.branches && profile.branches.length > 0 ? (
                            <div className="flex flex-wrap gap-2">
                                {profile.branches.map((b) => (
                                    <span key={b.id} className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium rounded-lg bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                        <Briefcase className="w-3 h-3" /> {b.name}
                                    </span>
                                ))}
                            </div>
                        ) : (
                            <p className="text-sm text-gray-400">{t('No branch restrictions (company-level access)')}</p>
                        )}
                    </div>
                </div>

                {/* Permissions */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6 lg:col-span-2">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">{t('Permissions')}</h3>
                    {unrestricted && (
                        <div className="flex items-start gap-3 mb-4 px-4 py-3 rounded-lg bg-indigo-50 dark:bg-indigo-900/20 border border-indigo-200 dark:border-indigo-800">
                            <ShieldCheck className="w-5 h-5 text-indigo-600 dark:text-indigo-400 mt-0.5 shrink-0" />
                            <div className="flex-1 min-w-0">
                                <p className="text-sm font-semibold text-indigo-800 dark:text-indigo-200">
                                    {profile.is_superadmin ? t('Platform owner') : t('Administrator')}
                                </p>
                                <p className="text-xs text-indigo-700 dark:text-indigo-300 mt-0.5">
                                    {t('Unrestricted access — this account bypasses permission checks on every module.')}
                                    {profile.permissions?.length > 0 && ` ${t('The role carries {n} granted codes for completeness.', { n: profile.permissions.length })}`}
                                </p>
                                {profile.permissions?.length > 0 && (
                                    <button
                                        type="button"
                                        onClick={() => setShowGrantList((v) => !v)}
                                        className="mt-1.5 text-xs font-medium text-indigo-600 dark:text-indigo-400 underline underline-offset-2 hover:text-indigo-800 dark:hover:text-indigo-200"
                                    >
                                        {showGrantList ? t('Hide grant list') : t('Show all {n} granted codes', { n: profile.permissions.length })}
                                    </button>
                                )}
                            </div>
                        </div>
                    )}
                    {profile.permissions && profile.permissions.length > 0 && (!unrestricted || showGrantList) ? (
                        <div className="grid grid-cols-1 md:grid-cols-2 gap-x-8 gap-y-2.5">
                            {permGroups.map(([ns, actions]) => (
                                <div key={ns} className="flex items-baseline gap-2">
                                    <span className="w-36 shrink-0 text-xs font-semibold text-gray-600 dark:text-slate-300 truncate" title={moduleLabel(ns)}>
                                        {moduleLabel(ns)}
                                    </span>
                                    <span className="text-xs text-gray-500 dark:text-slate-400">
                                        {actions.map(actionLabel).join(' · ')}
                                    </span>
                                </div>
                            ))}
                        </div>
                    ) : null}
                    {(!profile.permissions || profile.permissions.length === 0) && (
                        <p className="text-sm text-gray-400">{t('No specific permissions assigned')}</p>
                    )}
                </div>
            </div>

            {/* Change Password Modal */}
            <ChangePasswordModal isOpen={showPasswordModal} onClose={() => setShowPasswordModal(false)} />
        </div>
    );
}
