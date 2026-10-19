import React, { useState, useEffect, Suspense, lazy } from 'react';
import axios from 'axios';
import Login from './components/Login';
import SplashScreen from './components/SplashScreen';
import { CompanySettingsProvider } from './components/shared';
import { modulePages } from './moduleRegistry';
import { registerPush, unregisterPush } from './native/pushNotifications';

const Dashboard = lazy(() => import('./components/Dashboard'));
const EmployeePortal = lazy(() => import('./modules/portal').then((m) => ({ default: m.EmployeePortal })));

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

export default function App() {
    const [user, setUser] = useState(null);
    const [loading, setLoading] = useState(true);
    const [splashMinElapsed, setSplashMinElapsed] = useState(false);
    const [splashGone, setSplashGone] = useState(false);

    // Keep the boot splash up briefly so it reads as a branded launch,
    // not a flash — it stays until the auth check resolves AND the
    // minimum display time passes, then fades out.
    useEffect(() => {
        const t = setTimeout(() => setSplashMinElapsed(true), 3000);
        return () => clearTimeout(t);
    }, []);

    const bootReady = !loading && splashMinElapsed;
    useEffect(() => {
        if (!bootReady) return undefined;
        const t = setTimeout(() => setSplashGone(true), 350);
        return () => clearTimeout(t);
    }, [bootReady]);

    useEffect(() => {
        // Warm the lazy page chunks while the splash is showing so the
        // dashboard/login appear instantly — no second loader after boot.
        Promise.allSettled([
            import('./components/Dashboard'),
            import('./modules/portal'),
            modulePages['sa.register'] ? modulePages['sa.register']() : Promise.resolve(),
        ]);

        axios.get('api/user')
            .then(async (res) => {
                const user = res.data.user;
                const companies = user?.companies || [];
                const storedId = Number(localStorage.getItem('current_company_id'));
                const isValid = (id) => id && companies.some((c) => c.id === id);

                // Only admins may switch companies — non-admins always use
                // the session-resolved company (the switch endpoint 403s).
                const canSwitch = user?.is_admin === true;
                const companyId =
                    (canSwitch && isValid(storedId)) ? storedId :
                    (isValid(user?.current_company_id) ? user.current_company_id :
                    companies[0]?.id || null);

                if (companyId && companyId !== user?.current_company_id) {
                    if (canSwitch) {
                        await axios.post(`api/company/switch/${companyId}`);
                    }
                    user.current_company_id = companyId;
                }

                setUser(user);
            })
            .catch(() => setUser(null))
            .finally(() => setLoading(false));
    }, []);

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
        setUser(loggedInUser);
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
        setUser(null);
    };

    // Mid-session revocation: a non-admin, non-employee account whose role has
    // been stripped of all permissions has nothing to do here. New logins are
    // denied by the login gate; this catches sessions that were already open.
    const blocked = user && !user.is_employee && !user.is_admin && (user.permissions || []).length === 0;

    const content = loading ? (
        <PageLoader />
    ) : user ? (
        blocked ? (
            <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-slate-900 px-4">
                <div className="max-w-md w-full bg-white dark:bg-slate-800 rounded-xl shadow-lg p-8 text-center">
                    <h2 className="text-lg font-semibold text-gray-800 dark:text-white">No access</h2>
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
                <Suspense fallback={<PageLoader />}>
                    <EmployeePortal user={user} onLogout={handleLogout} />
                </Suspense>
            </CompanySettingsProvider>
        ) : (
            <CompanySettingsProvider>
                <Suspense fallback={<PageLoader />}>
                    <Dashboard user={user} onLogout={handleLogout} />
                </Suspense>
            </CompanySettingsProvider>
        )
    ) : (
        <Suspense fallback={<PageLoader />}>
            <Login onLogin={handleLogin} registerComponent={SaRegisterPage} />
        </Suspense>
    );

    return (
        <>
            {!splashGone && <SplashScreen exiting={bootReady} />}
            {content}
        </>
    );
}
