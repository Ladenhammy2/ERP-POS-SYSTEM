import React, { useState, useEffect } from 'react';
import axios from 'axios';
import { getAppVersion } from '../native/appVersion';
import { useLocale } from './shared/LocaleProvider';
import { Globe, Check } from 'lucide-react';

export default function Login({ onLogin, registerComponent: RegisterComponent = null, initialMode = 'login' }) {
    const params = new URLSearchParams(window.location.search);
    const [mode, setMode] = useState(params.get('reset_token') ? 'reset' : initialMode); // 'login' | 'register' | 'forgot' | 'reset'
    const [email, setEmail] = useState('');
    const [password, setPassword] = useState('');
    const [passwordConfirm, setPasswordConfirm] = useState('');
    const [resetToken] = useState(params.get('reset_token') || '');
    const [resetEmail] = useState(params.get('email') || '');
    const [info, setInfo] = useState('');
    const [resetDone, setResetDone] = useState(false);
    const [error, setError] = useState('');
    const [loading, setLoading] = useState(false);
    const [retryAfter, setRetryAfter] = useState(0);
    const [appVersion, setAppVersion] = useState('');
    const [unverifiedEmail, setUnverifiedEmail] = useState(null);
    const [resendBusy, setResendBusy] = useState(false);
    const { t, locale, locales, enabled: langEnabled, setLocale } = useLocale();
    const [showLangMenu, setShowLangMenu] = useState(false);
    // Two-hop activation: the emailed GET link lands here carrying a
    // signed POST URL — only a human clicking the button fires it, so
    // mail-scanner prefetches can't activate the account.
    const [activateUrl, setActivateUrl] = useState(null);
    const [activateBusy, setActivateBusy] = useState(false);

    useEffect(() => {
        getAppVersion().then(setAppVersion);
    }, []);

    // Landing params from the verification email — ?verified=1 after a
    // successful click, ?verify_error=1 for a tampered/expired link.
    useEffect(() => {
        const p = new URLSearchParams(window.location.search);
        const verified = p.get('verified');
        const verifyError = p.get('verify_error');
        const activateUrl = p.get('activate_url');
        if (verified) setInfo(t('Email verified — you can now sign in.'));
        if (verifyError) setError(t('That verification link is invalid or has expired.'));
        if (activateUrl) setActivateUrl(activateUrl);
        if (verified || verifyError || activateUrl) {
            window.history.replaceState(null, '', window.location.pathname);
        }
    }, []);
    const [isDark, setIsDark] = useState(() => {
        const savedTheme = localStorage.getItem('theme');
        return savedTheme === 'dark';
    });

    useEffect(() => {
        localStorage.setItem('theme', isDark ? 'dark' : 'light');
    }, [isDark]);

    // Live countdown for the rate-limit lockout window.
    useEffect(() => {
        if (retryAfter <= 0) return;
        const timer = setInterval(() => {
            setRetryAfter((prev) => {
                if (prev <= 1) {
                    setError('');
                    return 0;
                }
                return prev - 1;
            });
        }, 1000);
        return () => clearInterval(timer);
    }, [retryAfter]);

    const isLocked = retryAfter > 0;

    const handleForgot = async (e) => {
        e.preventDefault();
        if (isLocked) return;
        setError(''); setInfo(''); setLoading(true);
        try {
            const res = await axios.post('api/forgot-password', { email });
            setInfo(res.data.message || t('If that email belongs to an account, a reset link is on its way.'));
        } catch (err) {
            if (err.response?.status === 429) {
                const seconds = err.response.data?.retry_after ?? 60;
                setRetryAfter(Number(seconds) || 60);
            } else {
                setError(err.response?.data?.message || t('Could not send the reset link.'));
            }
        } finally {
            setLoading(false);
        }
    };

    const handleReset = async (e) => {
        e.preventDefault();
        if (isLocked) return;
        setError('');
        if (newPasswordMismatch()) {
            setError(t('Passwords do not match.'));
            return;
        }
        setLoading(true);
        try {
            const res = await axios.post('api/reset-password', {
                email: resetEmail,
                token: resetToken,
                password,
                password_confirmation: passwordConfirm,
            });
            setInfo(res.data.message || t('Password reset. You can sign in with the new password.'));
            setResetDone(true);
            // Strip the token from the URL — it's consumed and sensitive.
            const base = window.location.pathname.slice(0, window.location.pathname.lastIndexOf('/') + 1);
            window.history.replaceState(null, '', base);
        } catch (err) {
            if (err.response?.status === 429) {
                const seconds = err.response.data?.retry_after ?? 60;
                setRetryAfter(Number(seconds) || 60);
            } else {
                setError(err.response?.data?.message || t('Reset failed. Request a new link.'));
            }
        } finally {
            setLoading(false);
        }
    };

    const newPasswordMismatch = () => password !== passwordConfirm;

    const activateAccount = async () => {
        setActivateBusy(true);
        setError(''); setInfo('');
        try {
            const res = await axios.post(activateUrl);
            setInfo(res.data?.message || t('Account activated — you can now sign in.'));
            setActivateUrl(null);
        } catch (err) {
            setError(err.response?.status === 403
                ? t('That activation link is invalid or has expired — request a new one from the sign-in page.')
                : (err.response?.data?.message || t('That activation link is invalid or has expired.')));
            setActivateUrl(null);
        } finally {
            setActivateBusy(false);
        }
    };

    const resendVerification = async () => {
        setResendBusy(true);
        try {
            const res = await axios.post('superadmin/api/email/resend', { email: unverifiedEmail });
            setInfo(res.data.message || t('If that account exists and needs verification, a new link is on its way.'));
            setError('');
            setUnverifiedEmail(null);
        } catch (err) {
            setInfo(err.response?.data?.message || t('If that account exists and needs verification, a new link is on its way.'));
            setError('');
            setUnverifiedEmail(null);
        } finally {
            setResendBusy(false);
        }
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (isLocked) return;
        setError('');
        setInfo('');
        setUnverifiedEmail(null);
        setLoading(true);

        try {
            const res = await axios.post('api/login', { email, password });
            if (res.data.csrf_token) {
                window.refreshCsrfToken(res.data.csrf_token);
            }
            onLogin(res.data.user);
        } catch (err) {
            // Denied logins rotate the session; keep the meta tag current.
            window.refreshCsrfToken(err.response?.data?.csrf_token);
            if (err.response?.status === 429) {
                const seconds = err.response.data?.retry_after
                    ?? err.response.headers['retry-after']
                    ?? 60;
                setRetryAfter(Number(seconds) || 60);
                setError(t('Too many login attempts. Please try again in {n} seconds.', { n: seconds }));
            } else {
                setError(err.response?.data?.message || t('Login failed. Please try again.'));
                if (err.response?.data?.code === 'email_unverified') {
                    setUnverifiedEmail(email);
                }
            }
        } finally {
            setLoading(false);
        }
    };

    return (
        <div className={`relative min-h-screen flex items-center justify-center p-4 sm:p-8 transition-colors duration-300 ${isDark ? 'bg-slate-900' : 'bg-[#e9f2f5]'}`}>
            <div className={`relative w-full ${mode === 'register' ? 'max-w-7xl' : 'max-w-4xl'} flex flex-col md:flex-row rounded-[30px] shadow-2xl overflow-hidden transition-colors duration-300 ${isDark ? 'bg-slate-800' : 'bg-white'}`}>
                {/* Left Panel - Welcome */}
                <div
                    className={`${mode === 'register' ? 'md:w-1/3' : 'md:w-1/2'} flex flex-col items-center justify-center text-center text-white px-8 py-14 md:py-20`}
                    style={{
                        background: 'linear-gradient(160deg, #14b8cf 0%, #07a2ba 55%, #0795ad 100%)',
                        borderBottomRightRadius: '50%',
                        borderBottomLeftRadius: '10px',
                    }}
                >
                    <h2 className="text-3xl sm:text-4xl font-extrabold mb-3">
                        {mode === 'register' ? t('Welcome Back!') : t('Hello, Welcome')}
                    </h2>
                    <p className="text-sm sm:text-base text-cyan-50 mb-6">
                        {mode === 'register' ? t('Already have an Account?') : t("Don't have an Account?")}
                    </p>
                    {RegisterComponent && (
                        <button
                            type="button"
                            onClick={() => setMode(mode === 'register' ? 'login' : 'register')}
                            className="px-10 py-2.5 border-2 border-white/80 rounded-full font-semibold text-white hover:bg-white/10 transition text-sm sm:text-base"
                        >
                            {mode === 'register' ? t('Login') : t('Register')}
                        </button>
                    )}
                </div>

                {/* Right Panel - Form */}
                <div className={`${mode === 'register' ? 'md:w-2/3 md:max-h-[92vh] md:overflow-y-auto py-8 sm:py-10' : 'md:w-1/2 py-10 sm:py-14'} relative px-8 sm:px-12 flex flex-col justify-center transition-colors duration-300 ${isDark ? 'bg-slate-800' : 'bg-white'}`}>
                    {/* Language + Theme toggles */}
                    <div className="absolute top-5 end-5 flex items-center gap-2">
                    {langEnabled && locales.length > 1 && (
                        <div className="relative">
                            <button
                                type="button"
                                onClick={() => setShowLangMenu((v) => !v)}
                                className={`p-2 rounded-full transition-colors duration-300 flex items-center gap-1 ${isDark ? 'bg-slate-600 hover:bg-slate-500 text-cyan-300' : 'bg-gray-100 hover:bg-gray-200 text-gray-500'}`}
                                title={t('Language')}
                            >
                                <Globe className="w-4 h-4" />
                                <span className="text-[11px] font-semibold">{locales.find((l) => l.code === locale)?.native || locale}</span>
                            </button>
                            {showLangMenu && (
                                <div className={`absolute end-0 mt-2 w-36 rounded-xl shadow-lg border overflow-hidden z-50 ${isDark ? 'bg-slate-700 border-slate-600' : 'bg-white border-gray-200'}`}>
                                    {locales.map((l) => (
                                        <button
                                            key={l.code}
                                            type="button"
                                            onClick={() => { setShowLangMenu(false); setLocale(l.code); }}
                                            className={`w-full flex items-center gap-2 px-3 py-2 text-sm text-start ${isDark ? 'text-slate-200 hover:bg-slate-600' : 'text-gray-700 hover:bg-gray-50'}`}
                                        >
                                            <span className="flex-1">{l.native}</span>
                                            {l.code === locale && <Check className="w-3.5 h-3.5 text-cyan-500" />}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                    <button
                        type="button"
                        onClick={() => setIsDark(!isDark)}
                        className={`p-2 rounded-full transition-colors duration-300 ${isDark ? 'bg-slate-600 hover:bg-slate-500 text-yellow-400' : 'bg-gray-100 hover:bg-gray-200 text-gray-500'}`}
                    >
                        {isDark ? (
                            <svg className="w-4 h-4" fill="currentColor" viewBox="0 0 20 20">
                                <path fillRule="evenodd" d="M10 2a1 1 0 011 1v1a1 1 0 11-2 0V3a1 1 0 011-1zm4 8a4 4 0 11-8 0 4 4 0 018 0zm-.464 4.95l.707.707a1 1 0 001.414-1.414l-.707-.707a1 1 0 00-1.414 1.414zm2.12-10.607a1 1 0 010 1.414l-.706.707a1 1 0 11-1.414-1.414l.707-.707a1 1 0 011.414 0zM17 11a1 1 0 100-2h-1a1 1 0 100 2h1zm-7 4a1 1 0 011 1v1a1 1 0 11-2 0v-1a1 1 0 011-1zM5.05 6.464A1 1 0 106.465 5.05l-.708-.707a1 1 0 00-1.414 1.414l.707.707zm1.414 8.486l-.707.707a1 1 0 01-1.414-1.414l.707-.707a1 1 0 011.414 1.414zM4 11a1 1 0 100-2H3a1 1 0 000 2h1z" clipRule="evenodd" />
                            </svg>
                        ) : (
                            <svg className="w-4 h-4" fill="currentColor" viewBox="0 0 20 20">
                                <path d="M17.293 13.293A8 8 0 016.707 2.707a8.001 8.001 0 1010.586 10.586z" />
                            </svg>
                        )}
                    </button>
                    </div>

                    {mode === 'register' && RegisterComponent ? (
                        <RegisterComponent
                            onSuccess={onLogin}
                            onBack={() => setMode('login')}
                        />
                    ) : mode === 'forgot' ? (
                        <>
                            <h1 className={`text-3xl sm:text-4xl font-extrabold mb-3 ${isDark ? 'text-white' : 'text-gray-800'}`}>{t('Reset Password')}</h1>
                            <p className={`text-sm mb-7 ${isDark ? 'text-slate-300' : 'text-gray-500'}`}>
                                {t("Enter your account email — if it exists, we'll send a reset link.")}
                            </p>

                            {error && (
                                <div className={`border px-4 py-3 rounded-lg mb-5 text-sm ${isDark ? 'bg-red-900/30 border-red-800 text-red-300' : 'bg-red-50 border-red-200 text-red-600'}`}>{error}</div>
                            )}
                            {info && (
                                <div className={`border px-4 py-3 rounded-lg mb-5 text-sm ${isDark ? 'bg-emerald-900/30 border-emerald-800 text-emerald-300' : 'bg-emerald-50 border-emerald-200 text-emerald-700'}`}>{info}</div>
                            )}

                            <form onSubmit={handleForgot} className="space-y-4">
                                <input
                                    type="email"
                                    value={email}
                                    onChange={(e) => setEmail(e.target.value)}
                                    required
                                    autoFocus
                                    disabled={isLocked}
                                    className={`w-full ps-4 pe-11 py-3.5 rounded-lg outline-none transition text-base disabled:opacity-50 ${isDark ? 'bg-slate-600 text-white placeholder-slate-400 focus:ring-2 focus:ring-cyan-400' : 'bg-[#eef2f4] text-gray-700 placeholder-gray-400 focus:ring-2 focus:ring-cyan-300'}`}
                                    placeholder={t('Email')}
                                />
                                <div className="pt-2 flex items-center gap-4">
                                    <button
                                        type="submit"
                                        disabled={loading || isLocked}
                                        className="sm:min-w-[220px] text-white font-semibold py-3 px-10 rounded-full transition duration-200 disabled:opacity-50 shadow-lg hover:opacity-90"
                                        style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                                    >
                                        {isLocked ? t('Locked ({n}s)', { n: retryAfter }) : (loading ? t('Sending…') : t('Send Reset Link'))}
                                    </button>
                                    <button type="button" onClick={() => { setMode('login'); setError(''); setInfo(''); }} className={`text-sm font-medium ${isDark ? 'text-slate-300 hover:text-white' : 'text-gray-500 hover:text-gray-700'}`}>
                                        {t('Back to Login')}
                                    </button>
                                </div>
                            </form>
                        </>
                    ) : mode === 'reset' ? (
                        <>
                            <h1 className={`text-3xl sm:text-4xl font-extrabold mb-3 ${isDark ? 'text-white' : 'text-gray-800'}`}>{t('Choose New Password')}</h1>
                            <p className={`text-sm mb-7 ${isDark ? 'text-slate-300' : 'text-gray-500'}`}>
                                {t('Set a new password for')} <strong>{resetEmail || t('your account')}</strong>.
                            </p>

                            {error && (
                                <div className={`border px-4 py-3 rounded-lg mb-5 text-sm ${isDark ? 'bg-red-900/30 border-red-800 text-red-300' : 'bg-red-50 border-red-200 text-red-600'}`}>{error}</div>
                            )}
                            {info && (
                                <div className={`border px-4 py-3 rounded-lg mb-5 text-sm ${isDark ? 'bg-emerald-900/30 border-emerald-800 text-emerald-300' : 'bg-emerald-50 border-emerald-200 text-emerald-700'}`}>{info}</div>
                            )}

                            {resetDone ? (
                                <button type="button" onClick={() => { setMode('login'); setInfo(''); }} className="sm:min-w-[220px] text-white font-semibold py-3 px-10 rounded-full transition duration-200 shadow-lg hover:opacity-90" style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}>
                                    {t('Back to Login')}
                                </button>
                            ) : (
                                <form onSubmit={handleReset} className="space-y-4">
                                    <input
                                        type="password"
                                        value={password}
                                        onChange={(e) => setPassword(e.target.value)}
                                        required
                                        minLength={6}
                                        autoFocus
                                        disabled={isLocked}
                                        className={`w-full ps-4 pe-11 py-3.5 rounded-lg outline-none transition text-base disabled:opacity-50 ${isDark ? 'bg-slate-600 text-white placeholder-slate-400 focus:ring-2 focus:ring-cyan-400' : 'bg-[#eef2f4] text-gray-700 placeholder-gray-400 focus:ring-2 focus:ring-cyan-300'}`}
                                        placeholder={t('New password (min 6 chars, upper/lowercase, number, symbol)')}
                                    />
                                    <input
                                        type="password"
                                        value={passwordConfirm}
                                        onChange={(e) => setPasswordConfirm(e.target.value)}
                                        required
                                        minLength={6}
                                        disabled={isLocked}
                                        className={`w-full ps-4 pe-11 py-3.5 rounded-lg outline-none transition text-base disabled:opacity-50 ${isDark ? 'bg-slate-600 text-white placeholder-slate-400 focus:ring-2 focus:ring-cyan-400' : 'bg-[#eef2f4] text-gray-700 placeholder-gray-400 focus:ring-2 focus:ring-cyan-300'}`}
                                        placeholder={t('Confirm new password')}
                                    />
                                    <div className="pt-2">
                                        <button
                                            type="submit"
                                            disabled={loading || isLocked}
                                            className="sm:min-w-[220px] text-white font-semibold py-3 px-10 rounded-full transition duration-200 disabled:opacity-50 shadow-lg hover:opacity-90"
                                            style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                                        >
                                            {isLocked ? t('Locked ({n}s)', { n: retryAfter }) : (loading ? t('Resetting…') : t('Reset Password'))}
                                        </button>
                                    </div>
                                </form>
                            )}
                        </>
                    ) : activateUrl ? (
                        <>
                            <h1 className={`text-3xl sm:text-4xl font-extrabold mb-3 ${isDark ? 'text-white' : 'text-gray-800'}`}>{t('Activate your account')}</h1>
                            <p className={`text-sm mb-7 ${isDark ? 'text-slate-300' : 'text-gray-500'}`}>
                                {t('One last step — confirm the activation to enable sign-in for your business.')}
                            </p>

                            {error && (
                                <div className={`border px-4 py-3 rounded-lg mb-5 text-sm ${isDark ? 'bg-red-900/30 border-red-800 text-red-300' : 'bg-red-50 border-red-200 text-red-600'}`}>{error}</div>
                            )}

                            <div className="pt-2 flex items-center gap-4">
                                <button
                                    type="button"
                                    onClick={activateAccount}
                                    disabled={activateBusy}
                                    className="sm:min-w-[220px] text-white font-semibold py-3 px-10 rounded-full transition duration-200 disabled:opacity-50 shadow-lg hover:opacity-90"
                                    style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                                >
                                    {activateBusy ? t('Activating…') : t('Activate Account')}
                                </button>
                                <button type="button" onClick={() => setActivateUrl(null)} className={`text-sm font-medium ${isDark ? 'text-slate-300 hover:text-white' : 'text-gray-500 hover:text-gray-700'}`}>
                                    {t('Back to Login')}
                                </button>
                            </div>
                        </>
                    ) : (
                        <>
                            <h1 className={`text-3xl sm:text-4xl font-extrabold mb-8 transition-colors duration-300 ${isDark ? 'text-white' : 'text-gray-800'}`}>{t('Login')}</h1>

                            {error && (
                                <div className={`border px-4 py-3 rounded-lg mb-5 text-sm transition-colors duration-300 ${isLocked ? (isDark ? 'bg-orange-900/30 border-orange-800 text-orange-300' : 'bg-orange-50 border-orange-200 text-orange-600') : (isDark ? 'bg-red-900/30 border-red-800 text-red-300' : 'bg-red-50 border-red-200 text-red-600')}`}>
                                    {isLocked
                                        ? t('Too many login attempts. Please try again in {n} seconds.', { n: retryAfter })
                                        : error}
                                    {unverifiedEmail && (
                                        <button
                                            type="button"
                                            onClick={resendVerification}
                                            disabled={resendBusy}
                                            className={`mt-2 block font-semibold underline disabled:opacity-50 ${isDark ? 'text-red-200' : 'text-red-700'}`}
                                        >
                                            {resendBusy ? t('Sending…') : t('Resend verification email')}
                                        </button>
                                    )}
                                </div>
                            )}
                            {info && (
                                <div className={`border px-4 py-3 rounded-lg mb-5 text-sm ${isDark ? 'bg-emerald-900/30 border-emerald-800 text-emerald-300' : 'bg-emerald-50 border-emerald-200 text-emerald-700'}`}>{info}</div>
                            )}

                            <form onSubmit={handleSubmit} className="space-y-4">
                                <div className="relative">
                                    <input
                                        type="email"
                                        value={email}
                                        onChange={(e) => setEmail(e.target.value)}
                                        required
                                        autoFocus
                                        disabled={isLocked}
                                        className={`w-full ps-4 pe-11 py-3.5 rounded-lg outline-none transition text-base disabled:opacity-50 disabled:cursor-not-allowed ${isDark ? 'bg-slate-600 text-white placeholder-slate-400 focus:ring-2 focus:ring-cyan-400' : 'bg-[#eef2f4] text-gray-700 placeholder-gray-400 focus:ring-2 focus:ring-cyan-300'}`}
                                        placeholder={t('Username')}
                                    />
                                    <span className={`absolute end-4 top-1/2 -translate-y-1/2 ${isDark ? 'text-slate-400' : 'text-gray-400'}`}>
                                        <svg className="w-5 h-5" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M12 12c2.7 0 4.8-2.1 4.8-4.8S14.7 2.4 12 2.4 7.2 4.5 7.2 7.2 9.3 12 12 12zm0 2.4c-3.2 0-9.6 1.6-9.6 4.8v2.4h19.2v-2.4c0-3.2-6.4-4.8-9.6-4.8z"/>
                                        </svg>
                                    </span>
                                </div>

                                <div className="relative">
                                    <input
                                        type="password"
                                        value={password}
                                        onChange={(e) => setPassword(e.target.value)}
                                        required
                                        disabled={isLocked}
                                        className={`w-full ps-4 pe-11 py-3.5 rounded-lg outline-none transition text-base disabled:opacity-50 disabled:cursor-not-allowed ${isDark ? 'bg-slate-600 text-white placeholder-slate-400 focus:ring-2 focus:ring-cyan-400' : 'bg-[#eef2f4] text-gray-700 placeholder-gray-400 focus:ring-2 focus:ring-cyan-300'}`}
                                        placeholder={t('Password')}
                                    />
                                    <span className={`absolute end-4 top-1/2 -translate-y-1/2 ${isDark ? 'text-slate-400' : 'text-gray-400'}`}>
                                        <svg className="w-5 h-5" fill="currentColor" viewBox="0 0 24 24">
                                            <path d="M18 8h-1V6c0-2.76-2.24-5-5-5S7 3.24 7 6v2H6c-1.1 0-2 .9-2 2v10c0 1.1.9 2 2 2h12c1.1 0 2-.9 2-2V10c0-1.1-.9-2-2-2zM9 6c0-1.66 1.34-3 3-3s3 1.34 3 3v2H9V6zm9 14H6V10h12v10zm-6-3c1.1 0 2-.9 2-2s-.9-2-2-2-2 .9-2 2 .9 2 2 2z"/>
                                        </svg>
                                    </span>
                                </div>

                                <div>
                                    <a href="#" onClick={(e) => { e.preventDefault(); setMode('forgot'); setError(''); }} className={`text-xs sm:text-sm font-medium transition-colors duration-300 ${isDark ? 'text-slate-300 hover:text-white' : 'text-gray-500 hover:text-gray-700'}`}>{t('Forgot Password')}</a>
                                </div>

                                <div className="pt-2">
                                    <button
                                        type="submit"
                                        disabled={loading || isLocked}
                                        className="w-full sm:w-auto sm:min-w-[220px] mx-auto flex justify-center text-white font-semibold py-3 px-10 rounded-full transition duration-200 disabled:opacity-50 disabled:cursor-not-allowed shadow-lg hover:opacity-90"
                                        style={{ background: 'linear-gradient(90deg, #0795ad 0%, #14b8cf 100%)' }}
                                    >
                                        {isLocked ? t('Locked ({n}s)', { n: retryAfter }) : (loading ? t('Signing in...') : t('Login'))}
                                    </button>
                                </div>
                            </form>

                        </>
                    )}
                </div>
            </div>
            {appVersion && (
                <span className={`absolute bottom-4 right-5 text-[11px] font-medium transition-colors duration-300 ${isDark ? 'text-slate-500' : 'text-slate-400'}`}>
                    v{appVersion}
                </span>
            )}
        </div>
    );
}
