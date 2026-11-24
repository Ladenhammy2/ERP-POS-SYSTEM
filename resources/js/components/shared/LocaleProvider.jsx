import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { setDictionary, getLocale as getStoreLocale, translate } from '../../lib/translate';

const LocaleContext = createContext(null);

const STORAGE_KEY = 'ui_locale';
const CHOSEN_KEY = 'ui_locale_chosen';

function applyDocumentLocale(locale, dir) {
    const root = document.documentElement;
    root.lang = locale;
    root.dir = dir || 'ltr';
}

/**
 * Language state for the whole SPA — mounted once in main.jsx so both the
 * authed app and the guest Login page share it.
 *
 * Plug-and-play contract: when the Localization module isn't enabled for
 * this company the provider never touches the network and every t() call
 * is identity — the app behaves exactly as it does today.
 */
export function LocaleProvider({ children }) {
    const [locale, setLocaleState] = useState('en');
    const [dir, setDir] = useState('ltr');
    const [locales, setLocales] = useState([]);
    const [enabled, setEnabled] = useState(false);
    const [ready, setReady] = useState(false);
    // True once an auth endpoint 401s (guest or dead session). Gates the
    // auth-only calls — a re-probe would 401 → interceptor probes api/user
    // → app:session-expired → boot() → 401 forever.
    const unauthedRef = useRef(false);

    const loadDictionary = useCallback(async (code, metaDir) => {
        if (code === 'en') {
            setDictionary('en', {});
            applyDocumentLocale('en', 'ltr');
            setLocaleState('en');
            setDir('ltr');
            return;
        }
        try {
            const res = await axios.get(`lang/api/dictionary/${code}`);
            setDictionary(code, res.data?.strings || {});
            const effectiveDir = res.data?.dir || metaDir || 'ltr';
            applyDocumentLocale(code, effectiveDir);
            setLocaleState(code);
            setDir(effectiveDir);
        } catch {
            // Dictionary unreachable → stay on English rather than breaking boot.
            setDictionary('en', {});
            applyDocumentLocale('en', 'ltr');
            setLocaleState('en');
            setDir('ltr');
        }
    }, []);

    useEffect(() => {
        let cancelled = false;

        const boot = async () => {
            try {
                // The locales endpoint IS the probe — it 404s when the module
                // is absent and 403s when the package gate excludes it. It is
                // also guest-reachable, which api/modules/enabled is not.
                const meta = await axios.get('lang/api/locales');
                if (cancelled) return;
                const list = meta.data?.locales || [];
                if (!list.length) return;
                setLocales(list);
                setEnabled(true);

                // Always-200 resolution — user->locale, then session, then
                // default. `authenticated` tells setLocale which write
                // endpoint applies without a doomed auth POST first.
                let code = meta.data?.default || 'en';
                let metaDir = 'ltr';
                try {
                    const pref = await axios.get('lang/api/locale');
                    code = pref.data?.locale || code;
                    metaDir = pref.data?.dir || metaDir;
                    unauthedRef.current = pref.data?.authenticated === false;
                } catch {
                    unauthedRef.current = true;
                    code = localStorage.getItem(STORAGE_KEY) || code;
                    metaDir = list.find((l) => l.code === code)?.dir || 'ltr';
                }
                if (!cancelled) await loadDictionary(code, metaDir);
            } catch {
                // Endpoints unreachable (module mid-deploy) — stay English.
            } finally {
                if (!cancelled) setReady(true);
            }
        };

        boot();

        // Re-resolve after sign-in — the user's saved preference replaces
        // the guest choice; an explicit guest pick is pushed up to their
        // account first.
        const onLogin = async () => {
            unauthedRef.current = false;
            if (localStorage.getItem(CHOSEN_KEY)) {
                const code = localStorage.getItem(STORAGE_KEY);
                if (code) {
                    try { await axios.post('lang/api/locale', { locale: code }); } catch { /* not authed */ }
                    localStorage.removeItem(CHOSEN_KEY);
                }
            }
            boot();
        };
        // Session died — never re-probe auth endpoints here: a 401 is what
        // the interceptor turned into this event, so another auth call
        // would re-dispatch it forever. Re-resolve from localStorage only.
        const onSessionExpired = () => {
            unauthedRef.current = true;
            boot();
        };
        window.addEventListener('app:login', onLogin);
        window.addEventListener('app:session-expired', onSessionExpired);
        return () => {
            cancelled = true;
            window.removeEventListener('app:login', onLogin);
            window.removeEventListener('app:session-expired', onSessionExpired);
        };
    }, [loadDictionary]);

    const setLocale = useCallback(async (code) => {
        const meta = locales.find((l) => l.code === code);
        const metaDir = meta?.dir || 'ltr';

        if (unauthedRef.current) {
            // Known guest/expired — straight to the session-only write.
            try { await axios.post('lang/api/guest-locale', { locale: code }); } catch { /* session only */ }
            localStorage.setItem(STORAGE_KEY, code);
            localStorage.setItem(CHOSEN_KEY, '1');
            await loadDictionary(code, metaDir);
            return;
        }

        try {
            // Persist for signed-in users; guests get a session-only write.
            // A 401 just means guest — the session endpoint covers them.
            const res = await axios.post('lang/api/locale', { locale: code });
            localStorage.setItem(STORAGE_KEY, code);
            localStorage.removeItem(CHOSEN_KEY);
            await loadDictionary(code, res.data?.dir || metaDir);
        } catch (err) {
            if (err?.response?.status === 401) {
                unauthedRef.current = true;
                try { await axios.post('lang/api/guest-locale', { locale: code }); } catch { /* session only */ }
                localStorage.setItem(STORAGE_KEY, code);
                localStorage.setItem(CHOSEN_KEY, '1');
                await loadDictionary(code, metaDir);
            } else {
                throw err;
            }
        }
    }, [locales, loadDictionary]);

    const t = useCallback((text, vars, opts) => translate(text, vars, opts), []);

    const value = useMemo(() => ({
        locale, dir, locales, enabled, ready, t, setLocale,
        isRtl: dir === 'rtl',
    }), [locale, dir, locales, enabled, ready, t, setLocale]);

    return (
        <LocaleContext.Provider value={value}>
            {children}
        </LocaleContext.Provider>
    );
}

/** Full locale state — switchers and direction-aware components. */
export function useLocale() {
    const ctx = useContext(LocaleContext);
    if (!ctx) {
        // Provider absent (tests, module-less mounts) — safe identity shape.
        return {
            locale: getStoreLocale(), dir: 'ltr', locales: [], enabled: false,
            ready: true, t: translate, setLocale: async () => {}, isRtl: false,
        };
    }
    return ctx;
}

/** Just the translator — the common case for page components. */
export function useT() {
    return useLocale().t;
}

/**
 * Inline JSX convenience — <T>Sign in</T> renders translated text.
 * Prefer useT()/t() for attributes and strings needing interpolation.
 */
export function T({ children, vars }) {
    const { t } = useLocale();
    return <>{t(typeof children === 'string' ? children : '', vars)}</>;
}

export default LocaleProvider;
