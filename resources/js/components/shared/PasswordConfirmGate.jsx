import React, { useEffect, useState } from 'react';
import axios from 'axios';
import { ShieldCheck, Eye, EyeOff } from 'lucide-react';
import { resolvePasswordConfirm } from '../../lib/passwordConfirm';
import { useT } from './LocaleProvider';

const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none';

/**
 * SA-05 — global re-authentication modal. Any request that 423s (a
 * `password.confirm` route whose session marker is missing or stale)
 * triggers `app:password-confirm-required`; this gate collects the
 * operator's password, posts it to api/auth/verify-password, and calls
 * resolvePasswordConfirm so the interceptor can replay the request.
 * Cancelling rejects the pending requests with their original 423.
 */
export default function PasswordConfirmGate() {
    const t = useT();
    const [open, setOpen] = useState(false);
    const [password, setPassword] = useState('');
    const [show, setShow] = useState(false);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState(null);

    useEffect(() => {
        const onRequired = () => {
            setPassword('');
            setShow(false);
            setError(null);
            setOpen(true);
        };
        window.addEventListener('app:password-confirm-required', onRequired);
        return () => window.removeEventListener('app:password-confirm-required', onRequired);
    }, []);

    if (!open) return null;

    const cancel = () => {
        setOpen(false);
        resolvePasswordConfirm(false);
    };

    const submit = async (e) => {
        e.preventDefault();
        setLoading(true);
        setError(null);
        try {
            await axios.post('api/auth/verify-password', { password });
            setOpen(false);
            resolvePasswordConfirm(true);
        } catch (err) {
            setError(err.response?.data?.message || t('Verification failed.'));
        } finally {
            setLoading(false);
        }
    };

    return (
        <div
            className="fixed inset-0 z-[60] flex items-center justify-center p-4 bg-slate-950/60"
            onClick={(e) => { if (e.target === e.currentTarget) cancel(); }}
        >
            <div className="bg-white dark:bg-slate-900 rounded-2xl shadow-2xl w-full max-w-md border border-slate-200 dark:border-slate-800 overflow-hidden">
                <div className="flex items-center gap-3 px-6 py-4 border-b border-slate-100 dark:border-slate-800">
                    <div className="w-10 h-10 rounded-xl bg-amber-100 dark:bg-amber-900/30 flex items-center justify-center">
                        <ShieldCheck className="w-5 h-5 text-amber-600 dark:text-amber-400" />
                    </div>
                    <div>
                        <h3 className="text-lg font-semibold text-slate-800 dark:text-white">
                            {t('Confirm your password')}
                        </h3>
                        <p className="text-xs text-slate-500 dark:text-slate-400">
                            {t('This action is sensitive — re-enter your password to continue.')}
                        </p>
                    </div>
                </div>

                <form onSubmit={submit} className="px-6 py-5 space-y-4">
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Password')}</label>
                        <div className="relative">
                            <input
                                type={show ? 'text' : 'password'}
                                value={password}
                                onChange={(e) => { setPassword(e.target.value); setError(null); }}
                                className={`${inputClass} pe-10`}
                                placeholder={t('Enter your password')}
                                autoFocus
                                required
                            />
                            <button
                                type="button"
                                onClick={() => setShow((s) => !s)}
                                className="absolute end-3 top-1/2 -translate-y-1/2 text-gray-400 hover:text-gray-600 dark:hover:text-slate-300"
                            >
                                {show ? <EyeOff className="w-4 h-4" /> : <Eye className="w-4 h-4" />}
                            </button>
                        </div>
                    </div>

                    {error && (
                        <div className="rounded-lg bg-red-50 dark:bg-red-900/20 border border-red-200 dark:border-red-800/40 p-3 text-sm text-red-700 dark:text-red-300">
                            {error}
                        </div>
                    )}

                    <div className="flex justify-end gap-3 pt-2">
                        <button
                            type="button"
                            onClick={cancel}
                            className="px-4 py-2 text-sm font-medium text-red-600 dark:text-red-400 bg-transparent border border-red-300 dark:border-red-700 rounded-lg hover:bg-red-50 dark:hover:bg-red-900/20 transition"
                        >
                            {t('Cancel')}
                        </button>
                        <button
                            type="submit"
                            disabled={loading || !password}
                            className="px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition"
                        >
                            {loading ? t('Verifying...') : t('Confirm')}
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
