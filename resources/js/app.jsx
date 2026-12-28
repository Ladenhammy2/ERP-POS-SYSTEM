import React, { useState, useEffect, useMemo, Suspense, lazy } from 'react';
import axios from 'axios';
import { Capacitor } from '@capacitor/core';
import Login from './components/Login';
import SplashScreen from './components/SplashScreen';
import SubscriptionGate from './components/SubscriptionGate';
import PasswordConfirmGate from './components/shared/PasswordConfirmGate';
import WhatsNewModal from './components/shared/WhatsNewModal';
import AppUpdatePrompt from './components/shared/AppUpdatePrompt';
import { CompanySettingsProvider, LiveRefreshProvider } from './components/shared';
import { modulePages } from './moduleRegistry';
import { SYSTEM_UPDATES } from './modules/admin/systemUpdates';
import { registerPush, unregisterPush } from './native/pushNotifications';
import { checkAppUpdate } from './native/appUpdate';
import { prefetchCompanyCurrent, resetCompanyPrefetch } from './lib/bootPrefetch';
import { fetchEnabledModules } from './navigation/enabledModules';
import { t } from '@app/lib/translate';

const Dashboard = lazy(() => import('./components/Dashboard'));
const EmployeePortal = lazy(() => import('./modules/portal').then((m) => ({ default: m.EmployeePortal })));
// Marketing page — web guests only; the native shell goes straight to
// Login since installed users don't need the pitch.
const LandingPage = lazy(() => import('./landing/LandingPage'));

// Public self-registration comes from the Superadmin module — absent or
// disabled, the login page simply doesn't offer a sign-up link.
const SaRegisterPage = modulePages['sa.register']
    ? lazy(() => modulePages['sa.register']().then((m) => ({ default: m.RegisterPage })))
    : null;

function PageLoader() {
    return (
        <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-slate-900">
            <div className="w-8 h-8 rounded-full border-[3px] border-slate-200 dark:border-slate-700 border-t-[#0795ad] animate-spin" />
        </div>
    );
}

// Self-registered owners land here until the emailed link is clicked —
// EnsureEmailVerified 403s every other api/* route meanwhile.
function VerifyEmailScreen({ user, onVerified, onLogout }) {
    const [state, setState] = useState({ sending: false, message: null, error: null });

    const resend = async () => {
        setState({ sending: true, message: null, error: null });
        try {
            const res = await axios.post('superadmin/api/email/resend-verification');
            setState({ sending: false, message: res.data.message || 'Verification email sent.', error: null });
        } catch (err) {
            setState({ sending: false, message: null, error: err.response?.data?.message || 'Could not send the email.' });
        }
    };

    const recheck = async () => {
        try {
            const res = await axios.get('api/user');
            if (res.data.user && !res.data.user.email_unverified) onVerified(res.data.user);
            else setState((s) => ({ ...s, error: 'Not verified yet — click the link in your email first.' }));
        } catch {
            setState((s) => ({ ...s, error: 'Could not check verification status.' }));
        }
    };

    return (
        <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-slate-900 px-4">
            <div className="max-w-md w-full bg-white dark:bg-slate-800 rounded-xl shadow-lg p-8 text-center">
                <h2 className="text-lg font-semibold text-gray-800 dark:text-white">{t('Verify your email')}</h2>
                <p className="mt-2 text-sm text-gray-500 dark:text-slate-400">
                    We sent a verification link to <span className="font-medium">{user?.email}</span>.
                    Click it to activate your business account.
                </p>
                {state.message && <p className="mt-3 text-sm text-green-600">{state.message}</p>}
                {state.error && <p className="mt-3 text-sm text-red-600">{state.error}</p>}
                <div className="mt-6 flex flex-col gap-2">
                    <button
                        onClick={recheck}
                        className="w-full px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"
                    >
                        I've verified — continue
                    </button>
                    <button
                        onClick={resend}
                        disabled={state.sending}
                        className="w-full px-4 py-2 text-sm font-medium text-indigo-600 dark:text-indigo-400 border border-indigo-200 dark:border-indigo-800 rounded-lg hover:bg-indigo-50 dark:hover:bg-indigo-900/20 disabled:opacity-50"
                    >
                        {state.sending ? 'Sending…' : 'Resend verification email'}
                    </button>
                    <button
                        onClick={onLogout}
                        className="mt-2 text-xs text-slate-400 hover:text-slate-600 dark:hover:text-slate-300"
                    >
                        Sign out
                    </button>
                </div>
            </div>
        </div>
    );
}

// Accounts flagged force_password_change land here before anything else —
// the ForcePasswordChange middleware 403s every other api/* meanwhile.
function ForcePasswordChangeScreen({ user, onChanged, onLogout }) {
    const [form, setForm] = useState({ current_password: '', new_password: '', new_password_confirmation: '' });
    const [state, setState] = useState({ saving: false, errors: {}, error: null });

    const submit = async (e) => {
        e.preventDefault();
        setState({ saving: true, errors: {}, error: null });
        try {
            await axios.post('api/auth/change-password', form);
            const res = await axios.get('api/user');
            if (res.data.user && !res.data.user.force_password_change) onChanged(res.data.user);
            else window.location.reload();
        } catch (err) {
            if (err.response?.status === 422 && err.response?.data?.errors) {
                setState({ saving: false, errors: err.response.data.errors, error: null });
            } else {
                setState({ saving: false, errors: {}, error: err.response?.data?.message || 'Could not change password.' });
            }
        }
    };

    const fieldError = (field) => state.errors[field]?.[0];
    const inputClass = 'w-full px-3 py-2 border border-gray-300 dark:border-slate-700 rounded-lg bg-white dark:bg-slate-800 text-gray-900 dark:text-slate-100 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500 outline-none text-sm';

    return (
        <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-slate-900 px-4">
            <div className="max-w-md w-full bg-white dark:bg-slate-800 rounded-xl shadow-lg p-8">
                <h2 className="text-lg font-semibold text-gray-800 dark:text-white text-center">{t('Set a new password')}</h2>
                <p className="mt-2 text-sm text-gray-500 dark:text-slate-400 text-center">
                    Your account <span className="font-medium">{user?.email}</span> is using a temporary
                    or default password. Choose a new one to continue — this protects the platform.
                </p>
                <form onSubmit={submit} className="mt-6 space-y-4">
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Current Password')}</label>
                        <input type="password" required autoFocus value={form.current_password}
                            onChange={(e) => setForm((f) => ({ ...f, current_password: e.target.value }))}
                            className={inputClass} placeholder={t('Current or temporary password')} />
                        {fieldError('current_password') && <p className="text-xs text-red-500 mt-1">{fieldError('current_password')}</p>}
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('New Password')}</label>
                        <input type="password" required value={form.new_password}
                            onChange={(e) => setForm((f) => ({ ...f, new_password: e.target.value }))}
                            className={inputClass} placeholder={t('New password (min 6 chars, upper/lowercase, number, symbol)')} />
                        {fieldError('new_password') && <p className="text-xs text-red-500 mt-1">{fieldError('new_password')}</p>}
                    </div>
                    <div>
                        <label className="block text-sm font-medium text-gray-700 dark:text-slate-300 mb-1">{t('Confirm New Password')}</label>
                        <input type="password" required value={form.new_password_confirmation}
                            onChange={(e) => setForm((f) => ({ ...f, new_password_confirmation: e.target.value }))}
                            className={inputClass} placeholder={t('Re-enter new password')} />
                        {fieldError('new_password_confirmation') && <p className="text-xs text-red-500 mt-1">{fieldError('new_password_confirmation')}</p>}
                    </div>
                    {state.error && <p className="text-sm text-red-600">{state.error}</p>}
                    <button type="submit" disabled={state.saving}
                        className="w-full py-2.5 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700 disabled:opacity-50 transition">
                        {state.saving ? 'Updating…' : 'Update password and continue'}
                    </button>
                </form>
                <button onClick={onLogout}
                    className="mt-4 w-full text-center text-sm text-slate-400 hover:text-slate-600 dark:hover:text-slate-300">
                    Sign out
                </button>
            </div>
        </div>
    );
}

export default function App() {
    const [user, setUser] = useState(null);
    const [appUpdate, setAppUpdate] = useState(null);
    const [loading, setLoading] = useState(true);
    const [bootError, setBootError] = useState(null);
    const [bootNonce, setBootNonce] = useState(0);
    // The animated launcher is the native shell's boot ceremony — web
    // boots straight into the page with no intro overlay.
    const isNativeApp = Capacitor.isNativePlatform();
    const [introDone, setIntroDone] = useState(() => !isNativeApp);
    const [splashGone, setSplashGone] = useState(() => !isNativeApp);
    const reducedMotion = useMemo(
        () => window.matchMedia?.('(prefers-reduced-motion: reduce)')?.matches ?? false,
        []
    );

    // The launcher intro needs 3.3s before the iris reveal may start;
    // reduced-motion cuts that to a short hold.
    useEffect(() => {
        if (!isNativeApp) return undefined;
        const t = setTimeout(() => setIntroDone(true), reducedMotion ? 400 : 3300);
        return () => clearTimeout(t);
    }, [reducedMotion, isNativeApp]);

    const reveal = introDone && !loading && !bootError;
    useEffect(() => {
        if (!reveal || !isNativeApp) return undefined;
        const t = setTimeout(() => setSplashGone(true), reducedMotion ? 450 : 850);
        return () => clearTimeout(t);
    }, [reveal, reducedMotion, isNativeApp]);

    useEffect(() => {
        // Warm the lazy page chunks while the splash is showing so the
        // dashboard/login appear instantly — no second loader after boot.
        Promise.allSettled([
            import('./components/Dashboard'),
            import('./modules/portal'),
            import('./landing/LandingPage'),
            modulePages['sa.register'] ? modulePages['sa.register']() : Promise.resolve(),
        ]);

        // Warm the two requests the authed shell would otherwise serialize:
        // company/current (consumed by CompanySettingsProvider on mount) and
        // modules/enabled (singleton shared by every useEnabledModules call).
        // A guest 401 is harmless — the session-expired handler no-ops
        // logged-out, and enabledModules resets on app:login.
        prefetchCompanyCurrent();
        fetchEnabledModules();
    }, []);

    // Boot identity check — reruns when bootNonce bumps (launcher Retry).
    useEffect(() => {
        let cancelled = false;
        setLoading(true);

        axios.get('api/user', { timeout: 15000 })
            .then(async (res) => {
                if (cancelled) return;
                const user = res.data.user;
                // Mirror the session identity into IndexedDB — the offline
                // POS terminal boots from it when api/user is unreachable.
                import('./lib/offlineDb')
                    .then(({ offlineDb }) => offlineDb.meta.put({ key: 'boot:user', value: user }))
                    .catch(() => {});
                const companies = user?.companies || [];
                const storedId = Number(localStorage.getItem('current_company_id'));
                // session('current_company_id') arrives as a string (route
                // param / older sessions) while companies[].id is numeric —
                // normalize first or the active company never validates and
                // this block silently falls back to companies[0].
                const sessionId = Number(user?.current_company_id) || null;
                const isValid = (id) => id && companies.some((c) => c.id === id);

                // Admins and superadmins may switch companies — non-admins
                // always use the session-resolved company (the endpoint 403s).
                const canSwitch = user?.is_admin === true || user?.is_superadmin === true;
                const companyId =
                    (canSwitch && isValid(storedId)) ? storedId :
                    (isValid(sessionId) ? sessionId :
                    companies[0]?.id || null);

                if (companyId && companyId !== sessionId) {
                    if (canSwitch) {
                        // The boot prefetch resolved against the OLD session
                        // company — drop it so the provider fetches the
                        // switched company's settings, not stale ones.
                        resetCompanyPrefetch();
                        await axios.post(`api/company/switch/${companyId}`);
                    }
                    user.current_company_id = companyId;
                } else if (companyId) {
                    // Same company as the session — normalize the type so
                    // Dashboard's currentCompanyId is the numeric id the
                    // sidebar finds against companies[].id.
                    user.current_company_id = companyId;
                }

                setUser(user);
            })
            .catch(async (err) => {
                if (cancelled) return;
                const status = err?.response?.status;
                // Auth-level rejection (401 guest, 403 suspended, …) is a
                // normal outcome — land on the login flow, not an error.
                if (status && status < 500) {
                    setUser(null);
                    return;
                }
                // Network failure (not a 401) with a cached identity → boot
                // into offline mode; the POS terminal can keep selling.
                if (!status) {
                    try {
                        const { offlineDb } = await import('./lib/offlineDb');
                        const cached = await offlineDb.meta.get('boot:user');
                        if (cached?.value?.id) {
                            setUser(cached.value);
                            return;
                        }
                    } catch { /* IndexedDB unavailable → error below */ }
                }
                setUser(null);
                setBootError(err?.code === 'ECONNABORTED' ? 'timeout' : 'unreachable');
            })
            .finally(() => { if (!cancelled) setLoading(false); });

        return () => { cancelled = true; };
    }, [bootNonce]);

    const retryBoot = () => {
        setBootError(null);
        setBootNonce((n) => n + 1);
    };

    useEffect(() => {
        if (user?.id) registerPush();
    }, [user?.id]);

    const resetUrlToBase = () => {
        // Drop any nav key / hash so the next session lands on the home page.
        const basePath = window.location.pathname.slice(0, window.location.pathname.lastIndexOf('/') + 1);
        if (window.location.pathname !== basePath || window.location.hash) {
            window.history.replaceState(null, '', basePath + window.location.search);
        }
    };

    const handleLogin = (loggedInUser) => {
        resetUrlToBase();
        // Sign-in changes the session context — the boot prefetch and the
        // modules singleton (possibly guest-401'd) must not leak across.
        resetCompanyPrefetch();
        setUser(loggedInUser);
        // LocaleProvider re-resolves the signed-in language preference
        // (and pushes an explicit guest choice up to the account first).
        window.dispatchEvent(new Event('app:login'));
    };

    const handleLogout = async () => {
        await unregisterPush();
        try {
            const res = await axios.post('api/logout');
            if (res.data.csrf_token) {
                window.refreshCsrfToken(res.data.csrf_token);
            }
        } catch (e) {
            // ignore — session may already be invalid
        }
        resetUrlToBase();
        resetCompanyPrefetch();
        setUser(null);
        window.dispatchEvent(new Event('app:login')); // locale falls back to guest/session choice
    };

    // Dead-session recovery — any api 401 while logged in means the session
    // died (idle expiry, server-side kill). Drop to the login screen instead
    // of letting every page mount toast "Failed to load" on a zombie shell.
    // Guarded on `user` so api/login's own 401s and guest probes no-op.
    useEffect(() => {
        if (!user) return undefined;
        const onExpired = () => {
            resetUrlToBase();
            setUser(null);
        };
        window.addEventListener('app:session-expired', onExpired);
        return () => window.removeEventListener('app:session-expired', onExpired);
    }, [user?.id]);

    // App-update check — fires once per sign-in (and once per session for
    // already-authenticated reloads). Native-only; returns null on web.
    // "Update later" clears it until the next login remounts the app.
    useEffect(() => {
        if (!user) return;
        checkAppUpdate().then(setAppUpdate);
    }, [user?.id]);

    // Mid-session revocation: a non-admin, non-employee account whose role has
    // been stripped of all permissions has nothing to do here. New logins are
    // denied by the login gate; this catches sessions that were already open.
    const blocked = user && !user.is_employee && !user.is_admin && (user.permissions || []).length === 0;

    // "What's new" — the newest published update (SYSTEM_UPDATES[0], fed by
    // the release checklist) pops once per user: the modal mounts whenever
    // last_seen_update_version differs and stays gone after acknowledge
    // stamps api/system-updates/seen. Older unseen entries never show —
    // the spec is the NEW update only; the System Updates page holds the
    // full history.
    const latestUpdate = SYSTEM_UPDATES[0] || null;
    const pendingUpdate = user && latestUpdate && user.last_seen_update_version !== latestUpdate.version
        ? latestUpdate
        : null;

    const acknowledgeUpdate = () => {
        const version = pendingUpdate?.version;
        if (!version) return;
        // Optimistic — the stamp is a preference, not transactional state;
        // a failed POST just shows the modal again on the next login.
        setUser((u) => (u ? { ...u, last_seen_update_version: version } : u));
        axios.post('api/system-updates/seen', { version }).catch(() => {});
    };

    const content = loading ? (
        <PageLoader />
    ) : user ? (
        user.email_unverified ? (
            <VerifyEmailScreen user={user} onVerified={(u) => setUser(u)} onLogout={handleLogout} />
        ) : user.force_password_change ? (
            <ForcePasswordChangeScreen user={user} onChanged={(u) => setUser(u)} onLogout={handleLogout} />
        ) : blocked ? (
            <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-slate-900 px-4">
                <div className="max-w-md w-full bg-white dark:bg-slate-800 rounded-xl shadow-lg p-8 text-center">
                    <h2 className="text-lg font-semibold text-gray-800 dark:text-white">{t('No access')}</h2>
                    <p className="mt-2 text-sm text-gray-500 dark:text-slate-400">
                        Your account has no permissions assigned. Contact an administrator.
                    </p>
                    <button
                        onClick={handleLogout}
                        className="mt-6 inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-indigo-600 rounded-lg hover:bg-indigo-700"
                    >
                        Sign out
                    </button>
                </div>
            </div>
        ) : user.is_employee ? (
            <CompanySettingsProvider>
                <LiveRefreshProvider>
                    <SubscriptionGate user={user} onLogout={handleLogout}>
                        <Suspense fallback={<PageLoader />}>
                            <EmployeePortal user={user} onLogout={handleLogout} />
                        </Suspense>
                        <WhatsNewModal release={pendingUpdate} onClose={acknowledgeUpdate} />
                    </SubscriptionGate>
                </LiveRefreshProvider>
            </CompanySettingsProvider>
        ) : (
            <CompanySettingsProvider>
                <LiveRefreshProvider>
                    <SubscriptionGate user={user} onLogout={handleLogout}>
                        <Suspense fallback={<PageLoader />}>
                            <Dashboard user={user} onLogout={handleLogout} />
                        </Suspense>
                        <WhatsNewModal release={pendingUpdate} onClose={acknowledgeUpdate} />
                    </SubscriptionGate>
                </LiveRefreshProvider>
            </CompanySettingsProvider>
        )
    ) : (
        <Suspense fallback={<PageLoader />}>
            {Capacitor.isNativePlatform() ? (
                <Login onLogin={handleLogin} registerComponent={SaRegisterPage} />
            ) : (
                <LandingPage onLogin={handleLogin} registerComponent={SaRegisterPage} />
            )}
        </Suspense>
    );

    return (
        <>
            {!splashGone && (
                <SplashScreen
                    loading={loading}
                    error={bootError}
                    onRetry={retryBoot}
                    revealing={reveal}
                    reduced={reducedMotion}
                />
            )}
            {content}
            {/* SA-05 — 423 → re-auth modal → replay; active for any
                signed-in screen, inert when no 423 arrives */}
            <PasswordConfirmGate />
            {/* APK update prompt — native only, sits above everything
                (incl. the what's-new modal) since an outdated shell is the
                more urgent notice */}
            <AppUpdatePrompt update={appUpdate} onClose={() => setAppUpdate(null)} />
        </>
    );
}
