import React, { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState } from 'react';
import axios from 'axios';
import { setDictionary, getLocale as getStoreLocale, translate } from '../../lib/translate';

const LocaleContext = createContext(null);

const STORAGE_KEY = 'ui_locale';
const CHOSEN_KEY = 'ui_locale_chosen';
const DICT_PREFIX = 'lang_dict_';

/**
 * Client dictionary cache — the network is the bottleneck, so:
 *  dictCache    — in-memory per locale, makes every repeat switch zero-fetch
 *  dictInflight — dedups concurrent fetches for the same locale
 *  localStorage — persisted snapshot, lets a reload paint the saved locale
 *                 on the very first frame instead of flashing English
 */
const dictCache = new Map();
const dictInflight = new Map();

function fetchDictionary(code) {
    if (!dictInflight.has(code)) {
        dictInflight.set(code, axios.get(`lang/api/dictionary/${code}`)
            .then((res) => ({
                strings: res.data?.strings || {},
                dir: res.data?.dir || 'ltr',
            }))
            .finally(() => dictInflight.delete(code)));
    }
    return dictInflight.get(code);
}

function persistSnapshot(code, strings, dir) {
    try {
        localStorage.setItem(DICT_PREFIX + code, JSON.stringify({ strings, dir }));
    } catch {
        // Quota — drop the snapshot rather than breaking the switch.
        try { localStorage.removeItem(DICT_PREFIX + code); } catch { /* ignore */ }
    }
}

function seedCachedLocale() {
    const code = localStorage.getItem(STORAGE_KEY);
    if (!code || code === 'en') return null;
    try {
        const snap = JSON.parse(localStorage.getItem(DICT_PREFIX + code) || 'null');
        if (snap && typeof snap.strings === 'object' && snap.strings) {
            return { code, strings: snap.strings, dir: snap.dir || 'ltr' };
        }
    } catch { /* corrupted snapshot — the network path below recovers */ }
    return null;
}

let seedResult;
function getSeed() {
    if (seedResult === undefined) seedResult = seedCachedLocale();
    return seedResult;
}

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
    const [locale, setLocaleState] = useState(() => {
        const seed = getSeed();
        if (seed) {
            dictCache.set(seed.code, seed);
            setDictionary(seed.code, seed.strings);
            applyDocumentLocale(seed.code, seed.dir);
            return seed.code;
        }
        return 'en';
    });
    const [dir, setDir] = useState(() => getSeed()?.dir || 'ltr');
    const [locales, setLocales] = useState([]);
    const [enabled, setEnabled] = useState(false);
    const [ready, setReady] = useState(false);
    // Bumped when a background revalidation swaps in fresher strings for the
    // ACTIVE locale — locale/dir are unchanged there, so without this in the
    // context deps the consumers would keep rendering the stale snapshot.
    const [dictVersion, setDictVersion] = useState(0);
    // True once an auth endpoint 401s (guest or dead session). Gates the
    // auth-only calls — a re-probe would 401 → interceptor probes api/user
    // → app:session-expired → boot() → 401 forever.
    const unauthedRef = useRef(false);

    const applyEnglish = useCallback(() => {
        setDictionary('en', {});
        applyDocumentLocale('en', 'ltr');
        setLocaleState('en');
        setDir('ltr');
    }, []);

    const loadDictionary = useCallback(async (code, metaDir) => {
        if (code === 'en') {
            applyEnglish();
            return;
        }

        const cached = dictCache.get(code);
        if (cached) {
            // Cache hit — apply synchronously, then revalidate silently.
            setDictionary(code, cached.strings);
            const effectiveDir = cached.dir || metaDir || 'ltr';
            applyDocumentLocale(code, effectiveDir);
            setLocaleState(code);
            setDir(effectiveDir);
            fetchDictionary(code).then((fresh) => {
                const changed = JSON.stringify(fresh.strings) !== JSON.stringify(cached.strings);
                dictCache.set(code, fresh);
                persistSnapshot(code, fresh.strings, fresh.dir);
                if (changed && getStoreLocale() === code) {
                    setDictionary(code, fresh.strings);
                    setDictVersion((v) => v + 1);
                }
            }).catch(() => { /* keep the cached copy on failure */ });
            return;
        }

        try {
            const fresh = await fetchDictionary(code);
            dictCache.set(code, fresh);
            persistSnapshot(code, fresh.strings, fresh.dir);
            setDictionary(code, fresh.strings);
            const effectiveDir = fresh.dir || metaDir || 'ltr';
            applyDocumentLocale(code, effectiveDir);
            setLocaleState(code);
            setDir(effectiveDir);
        } catch {
            // Dictionary unreachable — keep a stale snapshot if we seeded one
            // (offline boot still renders the saved language); otherwise stay
            // on English rather than breaking boot.
            const stale = dictCache.get(code);
            if (stale) {
                setDictionary(code, stale.strings);
                applyDocumentLocale(code, stale.dir || metaDir || 'ltr');
                setLocaleState(code);
                setDir(stale.dir || metaDir || 'ltr');
            } else {
                applyEnglish();
            }
        }
    }, [applyEnglish]);

    useEffect(() => {
        let cancelled = false;

        const boot = async () => {
            // The two probes are independent GETs — run them in parallel.
            // prefP never rejects so the locales failure path stays simple.
            const prefP = axios.get('lang/api/locale')
                .then((res) => ({ ok: true, res }))
                .catch((err) => ({ ok: false, err }));
            try {
                // The locales endpoint IS the probe — it 404s when the module
                // is absent and 403s when the package gate excludes it. It is
                // also guest-reachable, which api/modules/enabled is not.
                const meta = await axios.get('lang/api/locales');
                if (cancelled) return;
                const list = meta.data?.locales || [];
                if (!list.length) {
                    // Module off — a stale seed must not leak translations.
                    if (getSeed()) applyEnglish();
                    return;
                }
                setLocales(list);
                setEnabled(true);

                // Always-200 resolution — user->locale, then session, then
                // default. `authenticated` tells setLocale which write
                // endpoint applies without a doomed auth POST first.
                let code = meta.data?.default || 'en';
                let metaDir = 'ltr';
                const pref = await prefP;
                if (pref.ok) {
                    code = pref.res.data?.locale || code;
                    metaDir = pref.res.data?.dir || metaDir;
                    unauthedRef.current = pref.res.data?.authenticated === false;
                } else {
                    unauthedRef.current = true;
                    code = localStorage.getItem(STORAGE_KEY) || code;
                    metaDir = list.find((l) => l.code === code)?.dir || 'ltr';
                }
                // Server preference is authoritative — keep storage in sync
                // so the next boot seeds the right snapshot.
                localStorage.setItem(STORAGE_KEY, code);
                if (!cancelled) await loadDictionary(code, metaDir);

                // Idle-prefetch every other supported dictionary so the very
                // first manual switch is already a cache hit.
                setTimeout(() => {
                    if (cancelled) return;
                    list.map((l) => l.code)
                        .filter((c) => c && c !== 'en' && c !== getStoreLocale() && !dictCache.has(c))
                        .forEach((c) => fetchDictionary(c)
                            .then((fresh) => {
                                dictCache.set(c, fresh);
                                persistSnapshot(c, fresh.strings, fresh.dir);
                            })
                            .catch(() => {}));
                }, 1500);
            } catch {
                // Endpoints unreachable (module mid-deploy) — a seeded
                // dictionary still stands; nothing else to do.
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
    }, [loadDictionary, applyEnglish]);

    const setLocale = useCallback(async (code) => {
        const meta = locales.find((l) => l.code === code);
        const metaDir = meta?.dir || 'ltr';

        // The dictionary application is all the UI waits on. Persistence is
        // fire-and-forget — lang/api runs under `web` (session-held), so a
        // slow in-flight request would otherwise stall the visible switch.
        const persist = (endpoint) => axios.post(endpoint, { locale: code })
            .catch((err) => {
                if (endpoint === 'lang/api/locale' && err?.response?.status === 401) {
                    unauthedRef.current = true;
                    persist('lang/api/guest-locale');
                    localStorage.setItem(CHOSEN_KEY, '1');
                }
            });

        if (unauthedRef.current) {
            // Known guest/expired — straight to the session-only write.
            persist('lang/api/guest-locale');
            localStorage.setItem(STORAGE_KEY, code);
            localStorage.setItem(CHOSEN_KEY, '1');
        } else {
            persist('lang/api/locale');
            localStorage.setItem(STORAGE_KEY, code);
            localStorage.removeItem(CHOSEN_KEY);
        }

        await loadDictionary(code, metaDir);
    }, [locales, loadDictionary]);

    const t = useCallback((text, vars, opts) => translate(text, vars, opts), []);

    const value = useMemo(() => ({
        locale, dir, locales, enabled, ready, t, setLocale,
        isRtl: dir === 'rtl',
    }), [locale, dir, locales, enabled, ready, t, setLocale, dictVersion]);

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
