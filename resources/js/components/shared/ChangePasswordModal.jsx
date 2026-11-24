import React, { useState } from 'react';
import axios from 'axios';
import { useToast } from './ToastProvider';
import { Lock, Eye, EyeOff } from 'lucide-react';
import { useT } from './LocaleProvider';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

export default function ChangePasswordModal({ isOpen, onClose }) {
    const t = useT();
    const toast = useToast();
    const [form, setForm] = useState({ current_password: '', new_password: '', new_password_confirmation: '' });
    const [showPasswords, setShowPasswords] = useState({ current: false, new: false, confirm: false });
    const [loading, setLoading] = useState(false);
    const [errors, setErrors] = useState({});

    const handleChange = (field, value) => {
        setForm((prev) => ({ ...prev, [field]: value }));
        setErrors((prev) => ({ ...prev, [field]: null }));
    };

    const toggleShow = (field) => {
        setShowPasswords((prev) => ({ ...prev, [field]: !prev[field] }));
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        setLoading(true);
        setErrors({});
        try {
            await axios.post('api/auth/change-password', form);
            toast.success(t('Password changed successfully'));
            setForm({ current_password: '', new_password: '', new_password_confirmation: '' });
            onClose?.();
        } catch (err) {
            if (err.response?.status === 422 && err.response?.data?.errors) {
                setErrors(err.response.data.errors);
            } else {
                toast.error(err.response?.data?.message || t('Failed to change password'));
            }
        } finally {
            setLoading(false);
        }
    };

    if (!isOpen) return null;

    const fieldError = (field) => errors[field]?.[0];

    return (
        <div
            className="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/60"
            onClick={(e) => { if (e.target === e.currentTarget) onClose?.(); }}
        >
            <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md border border-slate-200 dark:border-slate-800 overflow-hidden">
                {/* Header */}
                <div className="flex items-center gap-3 px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="w-10 h-10 rounded-xl bg-slate-100 dark:bg-slate-800 flex items-center justify-center">
                        <Lock className="w-5 h-5 text-slate-500 dark:text-slate-400" />
                    </div>
                    <div>
                        <h3 className="text-lg font-semibold text-slate-800 dark:text-white">
                            {t('Change Password')}
                        </h3>
                        <p className="text-xs text-slate-500 dark:text-slate-400">
                            {t('Enter your current password and a new one.')}
                        </p>
                    </div>
                </div>

                {/* Form */}
                <form onSubmit={handleSubmit} className="px-6 py-5 space-y-4">
                    {/* Current Password */}
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Current Password')}</label>
                        <div className="relative">
                            <input
                                type={showPasswords.current ? 'text' : 'password'}
                                value={form.current_password}
                                onChange={(e) => handleChange('current_password', e.target.value)}
                                className={`${inputClass} pe-10`}
                                placeholder={t('Enter current password')}
                                autoFocus
                            />
                            <button
                                type="button"
                                onClick={() => toggleShow('current')}
                                className="absolute end-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-slate-300"
                            >
                                {showPasswords.current ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                            </button>
                        </div>
                        {fieldError('current_password') && <p className="text-xs text-red-500 mt-1">{fieldError('current_password')}</p>}
                    </div>

                    {/* New Password */}
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('New Password')}</label>
                        <div className="relative">
                            <input
                                type={showPasswords.new ? 'text' : 'password'}
                                value={form.new_password}
                                onChange={(e) => handleChange('new_password', e.target.value)}
                                className={`${inputClass} pe-10`}
                                placeholder={t('New password (min 6 chars, upper/lowercase, number, symbol)')}
                            />
                            <button
                                type="button"
                                onClick={() => toggleShow('new')}
                                className="absolute end-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-slate-300"
                            >
                                {showPasswords.new ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                            </button>
                        </div>
                        {fieldError('new_password') && <p className="text-xs text-red-500 mt-1">{fieldError('new_password')}</p>}
                    </div>

                    {/* Confirm New Password */}
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Confirm New Password')}</label>
                        <div className="relative">
                            <input
                                type={showPasswords.confirm ? 'text' : 'password'}
                                value={form.new_password_confirmation}
                                onChange={(e) => handleChange('new_password_confirmation', e.target.value)}
                                className={`${inputClass} pe-10`}
                                placeholder={t('Re-enter new password')}
                            />
                            <button
                                type="button"
                                onClick={() => toggleShow('confirm')}
                                className="absolute end-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-slate-300"
                            >
                                {showPasswords.confirm ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                            </button>
                        </div>
                        {fieldError('new_password_confirmation') && <p className="text-xs text-red-500 mt-1">{fieldError('new_password_confirmation')}</p>}
                    </div>

                    {/* General error */}
                    {errors.message && (
                        <div className="rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800/40 p-3 text-sm text-red-700 dark:text-red-300">
                            {errors.message}
                        </div>
                    )}

                    {/* Actions */}
                    <div className="flex justify-end gap-3 pt-2">
                        <button
                            type="button"
                            onClick={onClose}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            {t('Cancel')}
                        </button>
                        <button
                            type="submit"
                            disabled={loading}
                            className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                        >
                            {loading ? t('Changing...') : t('Change Password')}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
