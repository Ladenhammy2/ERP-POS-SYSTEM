import React, { useEffect, useState, Suspense } from 'react';
import axios from 'axios';
import { X } from 'lucide-react';
import Login from '../components/Login';
import LandingNav from './LandingNav';
import Hero from './Hero';
import Pillars from './Pillars';
import About from './About';
import StatsBand from './StatsBand';
import FeatureGrid from './FeatureGrid';
import GetStarted from './GetStarted';
import AssistantFeature from './features/AssistantFeature';
import InventoryFeature from './features/InventoryFeature';
import PurchasesFeature from './features/PurchasesFeature';
import ExpiryFeature from './features/ExpiryFeature';
import CrmFeature from './features/CrmFeature';
import NotificationsFeature from './features/NotificationsFeature';
import RepairFeature from './features/RepairFeature';
import AssetsFeature from './features/AssetsFeature';
import HrmFeature from './features/HrmFeature';
import PlatformFeature from './features/PlatformFeature';
import RecycleBinFeature from './features/RecycleBinFeature';
import OfflinePosFeature from './features/OfflinePosFeature';
import BackupsFeature from './features/BackupsFeature';
import MonitorFeature from './features/MonitorFeature';
import LoyaltyFeature from './features/LoyaltyFeature';
import LabelsFeature from './features/LabelsFeature';
import AccountingFeature from './features/AccountingFeature';
import Pricing from './Pricing';
import Contact from './Contact';
import LandingFooter from './LandingFooter';
import { useRevealGroup } from './useReveal';

// Params the emailed links land on — the auth overlay must open
// immediately for them (Login reads the query string itself).
const AUTH_PARAMS = ['reset_token', 'verified', 'verify_error', 'activate_url'];

// Feature detail pages live on hashes so they're linkable and browser
// back drops you on the landing — same mechanism as section anchors.
const HASH_FEATURES = {
    assistant: 'assistant', inventory: 'inventory', purchases: 'purchases',
    expiry: 'expiry', crm: 'crm', notifications: 'notifications',
    repairs: 'repairs', assets: 'assets', hrm: 'hrm',
    platform: 'platform', 'recycle-bin': 'recycle-bin',
    'offline-pos': 'offline-pos', backups: 'backups', monitor: 'monitor',
    loyalty: 'loyalty', labels: 'labels', accounting: 'accounting',
};
const featureFromHash = () => HASH_FEATURES[window.location.hash.slice(1)] ?? null;

function AuthFallback() {
    return (
        <div className="min-h-screen flex items-center justify-center bg-white">
            <div className="w-8 h-8 rounded-full border-[3px] border-slate-200 border-t-[#0795ad] animate-spin" />
        </div>
    );
}

/**
 * Public marketing page — the guest view of the SPA on web. All auth
 * CTAs open the existing Login component as a full-screen overlay so
 * the landing's scroll position survives, and deep links (password
 * reset, email verification) auto-open it on arrival.
 */
export default function LandingPage({ onLogin, registerComponent }) {
    const [authMode, setAuthMode] = useState(null); // null | 'login' | 'register'
    const [feature, setFeature] = useState(featureFromHash);
    const [contact, setContact] = useState(null);
    const root = useRevealGroup();

    useEffect(() => {
        const p = new URLSearchParams(window.location.search);
        if (AUTH_PARAMS.some((k) => p.get(k))) setAuthMode('login');
    }, []);

    useEffect(() => {
        const sync = () => setFeature(featureFromHash());
        window.addEventListener('hashchange', sync);
        return () => window.removeEventListener('hashchange', sync);
    }, []);

    // Public support details for the contact block — endpoint is
    // throttled public-catalog; failure just hides the info rows.
    useEffect(() => {
        axios.get('superadmin/api/contact-info')
            .then((res) => setContact(res.data || null))
            .catch(() => setContact(null));
    }, []);

    // Smooth anchor scrolling — scoped to the landing's lifetime so the
    // app's own scroll behavior is untouched.
    useEffect(() => {
        document.documentElement.style.scrollBehavior = 'smooth';
        return () => { document.documentElement.style.scrollBehavior = ''; };
    }, []);

    // Page scale — the landing reads small on large displays; raising the
    // root font-size to 125% (20px) scales every rem-based utility
    // (type, spacing, max-w-7xl containers) uniformly, like a browser
    // zoom. Tiered by viewport so phones and the mobile WebView shrink
    // to a compact density instead of the oversized flat-125% layout.
    // Restored on unmount so the app shell keeps its own density.
    useEffect(() => {
        const html = document.documentElement;
        const prev = html.style.fontSize;
        const applyScale = () => {
            const w = window.innerWidth;
            html.style.fontSize =
                w >= 1280 ? '125%' :
                w >= 1024 ? '112.5%' :
                w >= 640 ? '87.5%' : '81.25%';
        };
        applyScale();
        window.addEventListener('resize', applyScale);
        return () => {
            window.removeEventListener('resize', applyScale);
            html.style.fontSize = prev;
        };
    }, []);

    useEffect(() => {
        document.body.style.overflow = authMode || feature ? 'hidden' : '';
        return () => { document.body.style.overflow = ''; };
    }, [authMode, feature]);

    const openLogin = () => setAuthMode('login');
    const openRegister = () => setAuthMode('register');
    const openFeature = (key) => { window.location.hash = key; };
    const closeFeature = () => {
        // pushState doesn't fire hashchange — sync state manually.
        history.pushState('', document.title, window.location.pathname + window.location.search);
        setFeature(null);
    };

    return (
        <div ref={root} className="font-display bg-white text-slate-600 antialiased scroll-smooth">
            <LandingNav onLogin={openLogin} onRegister={openRegister} />
            <main>
                <Hero onRegister={openRegister} />
                <Pillars />
                <About />
                <StatsBand />
                <FeatureGrid onFeature={openFeature} />
                <GetStarted onRegister={openRegister} />
                <Pricing onRegister={openRegister} />
                <Contact contact={contact} />
            </main>
            <LandingFooter onLogin={openLogin} onRegister={openRegister} />

            {feature === 'assistant' && (
                <AssistantFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'inventory' && (
                <InventoryFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'purchases' && (
                <PurchasesFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'expiry' && (
                <ExpiryFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'crm' && (
                <CrmFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'notifications' && (
                <NotificationsFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'repairs' && (
                <RepairFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'assets' && (
                <AssetsFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'hrm' && (
                <HrmFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'platform' && (
                <PlatformFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'recycle-bin' && (
                <RecycleBinFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'offline-pos' && (
                <OfflinePosFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'backups' && (
                <BackupsFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'monitor' && (
                <MonitorFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'loyalty' && (
                <LoyaltyFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'accounting' && (
                <AccountingFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}
            {feature === 'labels' && (
                <LabelsFeature onBack={closeFeature} onRegister={openRegister} onLogin={openLogin} />
            )}

            {authMode && (
                <div className="fixed inset-0 z-[100] overflow-y-auto bg-white">
                    <button
                        onClick={() => setAuthMode(null)}
                        aria-label="Back to site"
                        className="fixed top-4 right-4 z-[110] w-11 h-11 rounded-full bg-slate-900/70 text-white flex items-center justify-center hover:bg-slate-900 transition shadow-lg"
                    >
                        <X size={19} />
                    </button>
                    <Suspense fallback={<AuthFallback />}>
                        <Login
                            onLogin={onLogin}
                            registerComponent={registerComponent}
                            initialMode={authMode}
                        />
                    </Suspense>
                </div>
            )}
        </div>
    );
}
