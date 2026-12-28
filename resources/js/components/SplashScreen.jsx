import React, { useEffect, useState } from 'react';
import { Capacitor } from '@capacitor/core';
import { SplashScreen as NativeSplash } from '@capacitor/splash-screen';
import { t } from '@app/lib/translate';

/**
 * Animated app launcher — replaces the static boot splash.
 *
 * Timeline (ease-in-out cubic, all CSS):
 *   0.25–1.25s  brand circle expands from screen center to full bleed
 *   1.0–1.5s    logo scales in, slightly above center
 *   1.6–2.3s    logo unfolds — a clip-path circle opens from its center
 *   2.2–2.7s    system name fades in below the logo
 *   3.3s+       circular hole (masked iris) expands, revealing the app —
 *               only once the intro elapsed AND boot finished; a loading
 *               bar shows instead when the boot is still running; a boot
 *               failure swaps the bar for an error + Retry.
 *
 * The iris uses an animated --launcher-hole custom property feeding a
 * radial mask; browsers without registered custom-property animation get
 * a plain fade, as does prefers-reduced-motion (which also skips the
 * whole intro — static frame straight to the reveal).
 */
export default function SplashScreen({ loading = true, error = null, onRetry, revealing = false, reduced = false }) {
    const appName = import.meta.env.VITE_APP_NAME || 'Seha Core';
    const [barEligible, setBarEligible] = useState(false);

    // The masked iris needs CSS.registerProperty so --launcher-hole can
    // interpolate; anything older falls back to a simple fade.
    const [iris] = useState(() => {
        try {
            if (typeof CSS === 'undefined' || !CSS.registerProperty || !CSS.supports('mask-image', 'radial-gradient(#000, #000)')) {
                return false;
            }
            CSS.registerProperty({ name: '--launcher-hole', syntax: '<length-percentage>', inherits: false, initialValue: '0px' });
            return true;
        } catch {
            return false;
        }
    });

    // Handoff point: our launcher is painted, so the native launch splash
    // (kept up via launchAutoHide:false) can fade away now.
    useEffect(() => {
        if (!Capacitor.isNativePlatform()) return;
        NativeSplash.hide({ fadeOutDuration: 300 }).catch(() => {});
    }, []);

    // The loading bar only exists when the app is still booting after the
    // intro finishes — a fast boot never shows it.
    useEffect(() => {
        const t = setTimeout(() => setBarEligible(true), 3300);
        return () => clearTimeout(t);
    }, []);

    const showBar = barEligible && loading && !error;
    const exitMode = reduced || !iris ? 'launcher--fade' : 'launcher--iris';

    return (
        <div
            className={`launcher fixed inset-0 z-[100] overflow-hidden bg-[#0C1630] ${reduced ? 'launcher--reduced' : ''} ${
                revealing ? `${exitMode} pointer-events-none` : ''
            }`}
            aria-hidden={revealing}
            role="status"
            aria-label={appName}
        >
            {/* brand circle — expands from center over the navy stage */}
            <div className="launcher-circle" />

            {/* logo slightly above center + name below it */}
            <div className="absolute inset-0 flex flex-col items-center justify-center px-6 -translate-y-[7vh]">
                <img src="app-logo.png" alt={appName} className="launcher-logo w-28 h-28 sm:w-32 sm:h-32 object-contain" />
                <h1 className="launcher-name mt-6 text-2xl sm:text-3xl font-extrabold tracking-[0.18em] uppercase text-[#0C1630] text-center">
                    {appName}
                </h1>
            </div>

            {/* bottom area: indeterminate bar while booting past the intro,
                error + retry on boot failure */}
            {(showBar || error) && (
                <div className="absolute inset-x-0 bottom-[18%] flex flex-col items-center px-6">
                    {error ? (
                        <>
                            <p className="text-sm font-medium text-[#0C1630]/85 text-center">{t("Couldn't reach the server")}</p>
                            <button
                                type="button"
                                onClick={onRetry}
                                className="mt-4 px-6 py-2 rounded-full bg-[#0C1630] text-white text-sm font-semibold shadow-lg"
                            >
                                {t('Retry')}
                            </button>
                        </>
                    ) : (
                        <>
                            <div className="launcher-bar w-44 h-1 rounded-full bg-[#0C1630]/20 overflow-hidden">
                                <div className="launcher-bar-fill h-full w-1/3 rounded-full bg-[#0C1630]" />
                            </div>
                            <p className="mt-3 text-[11px] font-medium uppercase tracking-[0.3em] text-[#0C1630]/55">{t('Loading')}</p>
                        </>
                    )}
                </div>
            )}
        </div>
    );
}
