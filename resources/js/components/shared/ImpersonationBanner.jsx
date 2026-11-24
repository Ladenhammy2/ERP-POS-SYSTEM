import React, { useState } from 'react';
import axios from 'axios';
import { ShieldAlert, LogOut } from 'lucide-react';
import { useT } from './LocaleProvider';

/**
 * Shown app-wide while a superadmin is impersonating a tenant user.
 * `user.impersonated_by` is set by the Superadmin module's impersonation
 * flow — the banner only renders when that session flag exists, so it is
 * inert when the module is absent.
 */
export default function ImpersonationBanner({ user }) {
    const t = useT();
    const [leaving, setLeaving] = useState(false);
    const [error, setError] = useState(null);

    if (!user?.impersonated_by) return null;

    const leave = () => {
        setLeaving(true);
        setError(null);
        axios.post('superadmin/api/impersonation/leave')
            .then(() => window.location.reload())
            .catch(() => {
                setLeaving(false);
                setError(t('Could not end impersonation — log out to return to your account.'));
            });
    };

    return (
        <div className="flex items-center justify-between gap-3 bg-amber-500 px-4 py-2 text-sm font-medium text-amber-950">
            <span className="flex items-center gap-2">
                <ShieldAlert className="h-4 w-4 flex-shrink-0" />
                {t('You are impersonating')} <strong>{user.name}</strong>
            </span>
            <span className="flex items-center gap-3">
                {error && <span className="text-xs">{error}</span>}
                <button
                    type="button"
                    onClick={leave}
                    disabled={leaving}
                    className="inline-flex items-center gap-1.5 rounded-lg bg-amber-950/90 px-3 py-1 text-xs font-semibold text-white transition hover:bg-amber-900 disabled:opacity-60"
                >
                    <LogOut className="h-3.5 w-3.5" />
                    {leaving ? t('Leaving…') : t('Return to my account')}
                </button>
            </span>
        </div>
    );
}
