import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { User, Mail, Phone, Building2, Briefcase, Shield, Calendar, AlertCircle, Lock, CheckCircle } from 'lucide-react';
import { ChangePasswordModal } from '../../components/shared';

export default function AdminProfile({ user }) {
    const [profile, setProfile] = useState(null);
    const [loading, setLoading] = useState(true);
    const [showPasswordModal, setShowPasswordModal] = useState(false);

    useEffect(() => {
        axios.get('api/auth/profile')
            .then((res) => setProfile(res.data.data))
            .catch(() => {})
            .finally(() => setLoading(false));
    }, []);

    if (loading) {
        return <div className="text-center py-12 text-gray-400">Loading profile...</div>;
    }

    if (!profile) {
        return (
            <div className="flex flex-col items-center justify-center py-12 text-gray-400">
                <AlertCircle className="w-12 h-12 mb-3" />
                <p>Failed to load profile.</p>
            </div>
        );
    }

    const InfoRow = ({ icon: Icon, label, value }) => (
        <div className="flex items-start gap-3 py-3 border-b border-gray-100 dark:border-slate-800 last:border-0">
            <Icon className="w-5 h-5 text-gray-400 flex-shrink-0 mt-0.5" />
            <div className="flex-1 min-w-0">
                <p className="text-xs text-gray-500 dark:text-slate-400">{label}</p>
                <p className="text-sm font-medium text-gray-800 dark:text-slate-200">{value || '-'}</p>
            </div>
        </div>
    );

    return (
        <div className="space-y-6">
            <div className="flex items-center justify-between">
                <div>
                    <h2 className="text-xl font-bold text-gray-800 dark:text-white">My Profile</h2>
                    <p className="text-gray-500 dark:text-slate-400 text-sm mt-1">Your account information and settings.</p>
                </div>
                <button
                    onClick={() => setShowPasswordModal(true)}
                    className="inline-flex items-center gap-2 px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 transition"
                >
                    <Lock className="w-4 h-4" /> Change Password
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
                        <p className="text-sm text-gray-500 dark:text-slate-400">{profile.role_name || profile.role} • {profile.department?.name || 'No Department'}</p>
                        <span className={`inline-flex mt-1 px-2 py-0.5 text-xs font-medium rounded-full ${profile.status === 'active' ? 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300' : 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300'}`}>
                            {profile.status || 'active'}
                        </span>
                    </div>
                </div>
            </div>

            {/* Details Grid */}
            <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">
                {/* Account Info */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">Account Information</h3>
                    <InfoRow icon={Mail} label="Email" value={profile.email} />
                    <InfoRow icon={Phone} label="Phone" value={profile.phone} />
                    <InfoRow icon={Shield} label="Role" value={profile.role_name || profile.role} />
                    <InfoRow icon={Building2} label="Department" value={profile.department?.name} />
                    <InfoRow icon={Calendar} label="Member Since" value={profile.created_at ? new Date(profile.created_at).toLocaleDateString() : '-'} />
                </div>

                {/* Companies & Branches */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">Access</h3>
                    <div className="py-3 border-b border-gray-100 dark:border-slate-800">
                        <p className="text-xs text-gray-500 dark:text-slate-400 mb-2">Companies</p>
                        {profile.companies && profile.companies.length > 0 ? (
                            <div className="flex flex-wrap gap-2">
                                {profile.companies.map((c) => (
                                    <span key={c.id} className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium rounded-lg bg-indigo-50 text-indigo-700 dark:bg-indigo-900/30 dark:text-indigo-300">
                                        <Building2 className="w-3 h-3" /> {c.name}
                                    </span>
                                ))}
                            </div>
                        ) : (
                            <p className="text-sm text-gray-400">No companies assigned</p>
                        )}
                    </div>
                    <div className="py-3">
                        <p className="text-xs text-gray-500 dark:text-slate-400 mb-2">Branches</p>
                        {profile.branches && profile.branches.length > 0 ? (
                            <div className="flex flex-wrap gap-2">
                                {profile.branches.map((b) => (
                                    <span key={b.id} className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium rounded-lg bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-300">
                                        <Briefcase className="w-3 h-3" /> {b.name}
                                    </span>
                                ))}
                            </div>
                        ) : (
                            <p className="text-sm text-gray-400">No branch restrictions (company-level access)</p>
                        )}
                    </div>
                </div>

                {/* Permissions */}
                <div className="bg-white dark:bg-slate-900 rounded-xl border border-gray-200 dark:border-slate-800 p-6 lg:col-span-2">
                    <h3 className="text-sm font-semibold text-gray-700 dark:text-slate-300 mb-4">Permissions</h3>
                    {profile.permissions && profile.permissions.length > 0 ? (
                        <div className="flex flex-wrap gap-2">
                            {profile.permissions.map((perm) => (
                                <span key={perm} className="inline-flex items-center gap-1 px-2.5 py-1 text-xs font-medium rounded-lg bg-emerald-50 text-emerald-700 dark:bg-emerald-900/20 dark:text-emerald-300">
                                    <CheckCircle className="w-3 h-3" /> {perm}
                                </span>
                            ))}
                        </div>
                    ) : (
                        <p className="text-sm text-gray-400">No specific permissions assigned</p>
                    )}
                </div>
            </div>

            {/* Change Password Modal */}
            <ChangePasswordModal isOpen={showPasswordModal} onClose={() => setShowPasswordModal(false)} />
        </div>
    );
}
