import React, { Suspense, lazy } from 'react';
import { useCompanySettings, useDateFormatter, useT } from './shared';
import { modulePages } from '../moduleRegistry';
import { Lock, LogOut, RefreshCw } from 'lucide-react';

const MySubscriptionPage = modulePages['my.subscription']
    ? lazy(() => modulePages['my.subscription']().then((m) => ({ default: m.MySubscriptionPage })))
    : null;

/**
 * Subscription lock — wraps the whole app shell. When the session
 * company's subscription is past expiry + grace (status 'expired' from
 * api/company/current), every api/* call 402s anyway; this renders the
 * lock screen instead of a dashboard full of dead pages. Billing stays
 * reachable (superadmin/api/* is always allowed) so the owner can pay
 * from right here; employees get a contact-the-owner message instead.
 */
export default function SubscriptionGate({ user, onLogout, children }) {
    const { company, loading, refresh } = useCompanySettings();
    const { formatDate } = useDateFormatter();
    const t = useT();
    const sub = company?.subscription;
    // Superadmins bypass the middleware entirely — never lock them out.
    const locked = !user?.is_superadmin && sub?.status === 'expired';

    if (loading) {
        return (
            <div className="min-h-screen flex items-center justify-center bg-gray-50 dark:bg-slate-900">
                <div className="w-8 h-8 rounded-full border-[3px] border-slate-200 dark:border-slate-700 border-t-[#0795ad] animate-spin" />
            </div>
        );
    }

    if (!locked) {
        return children;
    }

    const planName = sub?.package || 'current';
    const endedOn = formatDate(sub?.trial_ends_at || sub?.ends_at);
    const isEmployee = !!user?.is_employee;

    return (
        <div className="min-h-screen bg-gray-50 dark:bg-slate-900 overflow-y-auto">
            <div className="max-w-3xl mx-auto px-4 py-10">
                <div className="bg-white dark:bg-slate-800 rounded-2xl shadow-lg p-8 text-center">
                    <div className="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-amber-100 dark:bg-amber-900/30">
                        <Lock className="h-7 w-7 text-amber-600 dark:text-amber-400" />
                    </div>
                    <h2 className="mt-4 text-xl font-semibold text-gray-800 dark:text-white">
                        {isEmployee ? t('This business account is locked') : t('Your subscription has expired')}
                    </h2>
                    <p className="mt-2 text-sm text-gray-500 dark:text-slate-400">
                        {isEmployee ? (
                            <>{t('The {plan} plan for {company}', { plan: planName, company: company?.name })}
                            {endedOn ? <> {t('ended on')} <span className="font-medium">{endedOn}</span></> : ` ${t('has expired')}`}.
                            {t('Please contact the account owner to renew it — all modules are locked until payment is confirmed.')}</>
                        ) : (
                            <>{t('Your {plan} plan', { plan: planName })}
                            {endedOn ? <> {t('ended on')} <span className="font-medium">{endedOn}</span></> : ` ${t('has expired')}`}.
                            {t('Renew below to restore full access — your data is safe and nothing is lost.')}</>
                        )}
                    </p>
                    <div className="mt-6 flex flex-col sm:flex-row items-center justify-center gap-3">
                        <button
                            onClick={refresh}
                            className="inline-flex items-center gap-2 rounded-lg border border-gray-200 dark:border-slate-600 px-4 py-2 text-sm font-medium text-gray-600 dark:text-slate-300 hover:bg-gray-50 dark:hover:bg-slate-700"
                        >
                            <RefreshCw className="h-4 w-4" /> {t("I've paid — check again")}
                        </button>
                        <button
                            onClick={onLogout}
                            className="inline-flex items-center gap-2 rounded-lg px-4 py-2 text-sm font-medium text-slate-400 hover:text-slate-600 dark:hover:text-slate-300"
                        >
                            <LogOut className="h-4 w-4" /> {t('Sign out')}
                        </button>
                    </div>
                </div>

                {!isEmployee && MySubscriptionPage && (
                    <div className="mt-6 rounded-2xl bg-white dark:bg-slate-800 shadow-lg p-6">
                        <Suspense fallback={
                            <div className="py-10 text-center text-sm text-gray-400">{t('Loading billing…')}</div>
                        }>
                            <MySubscriptionPage />
                        </Suspense>
                    </div>
                )}
            </div>
        </div>
    );
}
