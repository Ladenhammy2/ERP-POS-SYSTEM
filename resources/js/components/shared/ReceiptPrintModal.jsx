import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import axios from 'axios';
import DOMPurify from 'dompurify';
import { Printer, X } from 'lucide-react';
import Button from './Button';
import { registerBackInterceptor } from '../../native/backButton';
import { useT } from './LocaleProvider';

const SCOPE = 'tr-doc';
const PRINT_ROOT_ID = 'thermal-receipt-print-root';

// Print-only copy of the receipt lives at body level so a plain window.print()
// can hide the whole app and emit just the receipt — the document's own
// @page rule (kept global by scopeCss) still sizes the roll.
const PRINT_CSS = `
#${PRINT_ROOT_ID} { display: none; }
@media print {
    body > *:not(#${PRINT_ROOT_ID}) { display: none !important; }
    #${PRINT_ROOT_ID} { display: block !important; }
    html, body { margin: 0 !important; padding: 0 !important; background: #ffffff !important; }
}`;

// Animation keyframes for the printer visual — always injected (they run
// while the receipt is still loading, unlike the scoped receipt styles).
const ANIM_CSS = `
@keyframes tr-hum { 0%,100% { transform: translateX(0); } 50% { transform: translateX(0.7px); } }
@keyframes tr-head { 0%,100% { left: 4%; } 50% { left: 78%; } }
@keyframes tr-jitter { 0%,100% { transform: translateX(0); } 50% { transform: translateX(-0.7px); } }
@keyframes tr-led-blink { 0%,100% { opacity: 1; } 50% { opacity: 0.25; } }
@keyframes tr-lcd-flicker { 0%,93%,100% { opacity: 1; } 95% { opacity: 0.55; } }`;

/**
 * Prefixes every selector in the receipt stylesheet with the scope class so
 * injected document styles cannot leak into the app. `body` maps to the
 * scope root; any selector containing '@' (e.g. @page, and comments glued to
 * at-rules) passes through untouched. Assumes no nested at-rules (@media).
 */
function scopeCss(css, scope) {
    const out = [];
    let i = 0;
    while (i < css.length) {
        const open = css.indexOf('{', i);
        if (open === -1) { out.push(css.slice(i)); break; }
        const close = css.indexOf('}', open + 1);
        if (close === -1) { out.push(css.slice(i)); break; }
        const sel = css.slice(i, open).trim();
        const block = css.slice(open, close + 1);
        if (!sel || sel.includes('@')) {
            out.push(sel ? `${sel} ${block}` : block);
        } else {
            const scoped = sel.split(',').map((s) => {
                const t = s.trim();
                if (!t) return t;
                return t === 'body' ? `.${scope}` : `.${scope} ${t}`;
            }).join(', ');
            out.push(`${scoped} ${block}`);
        }
        i = close + 1;
    }
    return out.join('\n');
}

/**
 * Thermal-receipt print preview. Fetches the receipt document
 * (api/sales/{id}/receipt) and renders it inline — no iframe — as a paper
 * strip feeding out of a CSS thermal printer pinned to the top of the
 * screen: the machine never moves, the receipt unrolls downward over the
 * dimmed app. Print only fires the OS dialog on explicit button press.
 */
export default function ReceiptPrintModal({ isOpen, onClose, url, paperWidth = 80 }) {
    const t = useT();
    const [markup, setMarkup] = useState('');
    const [styleText, setStyleText] = useState('');
    const [error, setError] = useState(false);
    const [contentH, setContentH] = useState(0);
    const [printing, setPrinting] = useState(false);
    const contentRef = useRef(null);

    // Hardware back dismisses the overlay before navigating history (native
    // only — registration is a no-op in browsers). LIFO order means the
    // most recently opened overlay closes first.
    useEffect(() => {
        if (!isOpen) return undefined;
        return registerBackInterceptor(() => {
            onClose?.();
            return true;
        });
    }, [isOpen]);

    // mm → CSS px @96dpi with a preview scale-up — physical size reads too
    // narrow on screen, so the strip renders ~35% larger than true width.
    const paperPx = Math.max(210, Math.round((paperWidth || 80) * 3.7795 * 1.35));
    // The machine is wider than the roll it takes — a real printer's shell
    // flanks the paper (roll compartment + electronics housing).
    const machinePx = Math.round(paperPx * 1.28);

    useEffect(() => {
        if (!isOpen || !url) return undefined;
        let cancelled = false;
        setMarkup('');
        setStyleText('');
        setError(false);
        setContentH(0);

        axios.get(url, { responseType: 'text', transformResponse: [(d) => d] })
            .then((res) => {
                if (cancelled) return;
                const doc = new DOMParser().parseFromString(String(res.data), 'text/html');
                const css = [...doc.querySelectorAll('style')]
                    .map((s) => s.textContent)
                    .join('\n');
                setStyleText(scopeCss(css, SCOPE));
                setMarkup(DOMPurify.sanitize(doc.body?.innerHTML || ''));
            })
            .catch(() => {
                if (!cancelled) setError(true);
            });
        return () => { cancelled = true; };
    }, [isOpen, url]);

    // Measure the injected receipt as it renders (logo/barcode images can
    // arrive late); ResizeObserver keeps the strip height in step so the
    // paper visibly "prints" out of the slot.
    useEffect(() => {
        const el = contentRef.current;
        if (!el) return undefined;
        const update = () => setContentH(el.scrollHeight || 0);
        update();
        const ro = new ResizeObserver(update);
        ro.observe(el);
        return () => ro.disconnect();
    }, [markup]);

    const loaded = !!markup;

    // "Printing" window covers the unroll animation (~1.3s) — drives the LCD,
    // head carriage, machine hum, LED blink and paper jitter.
    useEffect(() => {
        if (!loaded) { setPrinting(false); return undefined; }
        setPrinting(true);
        const t = setTimeout(() => setPrinting(false), 1500);
        return () => clearTimeout(t);
    }, [loaded]);

    const lcd = error ? 'ERROR' : printing ? 'PRINTING…' : loaded ? 'READY' : 'STANDBY';
    const maxPaperH = Math.round(
        (typeof window !== 'undefined' ? window.innerHeight : 700) * 0.62
    );
    // Paper "prints" out of the slot: grows from nothing to full receipt.
    const paperH = loaded ? Math.min(contentH + 18 || 40, maxPaperH) : (error ? 56 : 30);
    // True when the receipt is longer than the strip can show — it scrolls.
    const truncated = loaded && contentH + 18 > maxPaperH;

    const handlePrint = () => {
        if (!loaded) return;
        window.print();
    };

    // Torn-paper zigzag — an SVG row of downward white teeth under the strip.
    const teeth = Array.from(
        { length: Math.ceil(paperPx / 12) * 2 + 1 },
        (_, i) => `${i * 6},${i % 2 ? 9 : 0}`
    ).join(' ');

    if (!isOpen) return null;

    const handleOverlayClick = (e) => {
        if (e.target === e.currentTarget) onClose?.();
    };

    return createPortal(
        <div className="fixed inset-0 z-50 overflow-y-auto bg-slate-950/70" onClick={handleOverlayClick}>
            {/* Printer animation keyframes (always on) + scoped receipt
                styles + print-only rules (no iframe anywhere) */}
            <style>{ANIM_CSS}</style>
            {loaded && <style>{`${styleText}\n${PRINT_CSS}`}</style>}

            {/* Print-only copy: hidden on screen, the only visible node when
                the OS print dialog renders the page. Must stay a direct body
                child — the @media print rule hides every other body child. */}
            {loaded && createPortal(
                <div
                    id={PRINT_ROOT_ID}
                    className={SCOPE}
                    dangerouslySetInnerHTML={{ __html: markup }}
                />,
                document.body
            )}

            {/* Close — floats over the backdrop, no dialog chrome */}
            <button
                onClick={onClose}
                className="fixed top-4 end-4 p-2 rounded-full text-slate-400 hover:text-white hover:bg-slate-800/70 transition"
                aria-label={t('Close')}
            >
                <X className="w-5 h-5" />
            </button>

            {/* Machine pinned to the top; the strip feeds down out of it */}
            <div
                className="min-h-full flex flex-col items-center pt-[6vh] pb-10 px-4 select-none"
                onClick={handleOverlayClick}
            >
                {/* Printer body — two-face shell: glossy lid on top, control
                    face below (LCD, LED, vents, keys), recessed slot at base.
                    Hums faintly while the paper is feeding. */}
                <div style={{ width: machinePx }} className="max-w-[96vw] relative z-10">
                    <div
                        className="relative h-24 rounded-t-2xl bg-gradient-to-b from-slate-600 via-slate-800 to-slate-900 dark:from-slate-700 dark:via-slate-900 dark:to-slate-950 shadow-2xl border border-slate-500/60 dark:border-slate-800"
                        style={printing ? { animation: 'tr-hum .18s ease-in-out infinite' } : undefined}
                    >
                        {/* lid — glossy cover with a sheen sweep */}
                        <div className="absolute inset-x-2 top-1.5 h-11 rounded-t-xl rounded-b-md bg-gradient-to-b from-slate-300/60 via-slate-500/35 to-slate-700/45 dark:from-slate-500/55 dark:via-slate-700/35 dark:to-slate-800/50 border-b border-slate-400/40 shadow-[inset_0_1px_0_rgba(255,255,255,0.35)]">
                            <div className="absolute inset-x-0 top-0 h-3 rounded-t-xl bg-gradient-to-b from-white/25 to-transparent" />
                        </div>

                        {/* brand plate */}
                        <div className="absolute top-3 left-4 leading-none">
                            <div className="text-[9px] font-bold tracking-[0.25em] text-slate-100">{t('SEHACORE')}</div>
                            <div className="text-[7px] tracking-[0.2em] text-slate-400 mt-1">TP-{paperWidth} THERMAL</div>
                        </div>

                        {/* LCD status screen — real state, scanline texture */}
                        <div className="absolute top-2.5 left-1/2 -translate-x-1/2 w-24 h-6 rounded bg-emerald-950/95 border border-emerald-700/60 shadow-[inset_0_1px_5px_rgba(0,0,0,0.9),0_0_6px_rgba(16,185,129,0.25)] overflow-hidden">
                            <div className="absolute inset-0 bg-[repeating-linear-gradient(0deg,transparent_0_1px,rgba(0,0,0,0.35)_1px_2px)]" />
                            <div
                                className={`relative h-full flex items-center justify-center font-mono text-[8px] tracking-[0.25em] ${error ? 'text-red-300' : 'text-emerald-300'}`}
                                style={{ animation: 'tr-lcd-flicker 2.4s linear infinite' }}
                            >
                                {lcd}
                            </div>
                        </div>

                        {/* status LED — pulses while working, glows when ready */}
                        <div className="absolute top-3 right-4 flex flex-col items-center gap-1">
                            <div
                                className={`w-2.5 h-2.5 rounded-full ${error ? 'bg-red-400 shadow-[0_0_8px_2px_rgba(248,113,113,0.7)]' : (loaded && !printing) ? 'bg-emerald-400 shadow-[0_0_8px_2px_rgba(52,211,153,0.7)]' : 'bg-amber-400 shadow-[0_0_8px_2px_rgba(251,191,36,0.6)]'}`}
                                style={(!loaded || printing) && !error ? { animation: 'tr-led-blink 0.9s ease-in-out infinite' } : undefined}
                            />
                            <span className="text-[6px] tracking-widest text-slate-500">PWR</span>
                        </div>

                        {/* speaker vents (left) + membrane keys + power (right) */}
                        <div className="absolute bottom-3.5 left-5 flex items-center gap-1">
                            {[...Array(6)].map((_, i) => (
                                <span key={i} className="w-1 h-1 rounded-full bg-slate-950/80" />
                            ))}
                        </div>
                        <div className="absolute bottom-3 right-5 flex items-center gap-1.5">
                            <span className="w-5 h-1.5 rounded-full bg-slate-500/90 shadow-[inset_0_1px_1px_rgba(0,0,0,0.5)]" />
                            <span className="w-5 h-1.5 rounded-full bg-slate-500/90 shadow-[inset_0_1px_1px_rgba(0,0,0,0.5)]" />
                            <span className="w-4 h-4 rounded-full bg-slate-700 border border-slate-500/70 flex items-center justify-center shadow">
                                <svg viewBox="0 0 10 10" className="w-2.5 h-2.5 text-emerald-400" fill="none" stroke="currentColor" strokeWidth="1.4" strokeLinecap="round">
                                    <path d="M5 1v3" />
                                    <path d="M2.8 2.6a3.2 3.2 0 1 0 4.4 0" />
                                </svg>
                            </span>
                        </div>

                        {/* print-head carriage — sweeps the rail while printing;
                            the rail tracks the paper path, not the body width */}
                        <div
                            className="absolute bottom-6 left-1/2 -translate-x-1/2 max-w-full h-1.5 rounded bg-slate-950/60 shadow-[inset_0_1px_1px_rgba(0,0,0,0.6)]"
                            style={{ width: Math.min(paperPx + 60, machinePx - 32) }}
                        >
                            {printing && (
                                <div
                                    className="absolute top-0 w-9 h-2.5 -mt-0.5 rounded-sm bg-gradient-to-b from-slate-300 to-slate-500 border border-slate-400/70 shadow"
                                    style={{ animation: 'tr-head 0.9s ease-in-out infinite' }}
                                />
                            )}
                        </div>

                        {/* paper slot — recessed throat with a metal lip sized to
                            the roll, not the body; the strip tucks under it so
                            paper comes from inside */}
                        <div
                            className="absolute -bottom-0.5 left-1/2 -translate-x-1/2 max-w-full h-3 z-10"
                            style={{ width: Math.min(paperPx + 16, machinePx - 24) }}
                        >
                            <div className="absolute -top-1 inset-x-0 h-1 rounded-full bg-slate-400/60" />
                            <div className="absolute inset-0 bg-slate-950 rounded-t-sm shadow-[inset_0_3px_5px_rgba(0,0,0,0.95)]" />
                        </div>
                    </div>
                </div>

                {/* Paper strip unrolling from the slot — top edge tucks behind
                    the machine so it feeds out of the throat; jitters faintly
                    while the head is running. */}
                <div
                    className="relative -mt-2 z-0 flex justify-center items-start bg-white overflow-y-auto border-x border-slate-200 shadow-[0_10px_18px_-8px_rgba(15,23,42,0.35),inset_0_5px_6px_-5px_rgba(15,23,42,0.4)]"
                    style={{
                        width: `${paperPx}px`,
                        maxWidth: '94vw',
                        height: `${paperH}px`,
                        transition: 'height 1.3s cubic-bezier(0.22, 1, 0.36, 1)',
                        animation: printing ? 'tr-jitter .12s linear infinite' : undefined,
                    }}
                >
                    {loaded && (
                        <div
                            ref={contentRef}
                            className={SCOPE}
                            style={{ paddingTop: 10 }}
                            dangerouslySetInnerHTML={{ __html: markup }}
                        />
                    )}
                    {!loaded && !error && (
                        <div className="absolute inset-x-0 top-3 h-8 flex items-center justify-center text-[10px] text-slate-400 tracking-widest animate-pulse">
                            ···
                        </div>
                    )}
                    {error && (
                        <div className="absolute inset-0 flex items-center justify-center px-4 text-center text-[11px] text-red-500">
                            {t('Could not load the receipt.')}
                        </div>
                    )}
                </div>
                {/* torn edge */}
                <svg width={paperPx} height="9" preserveAspectRatio="none" viewBox={`0 0 ${paperPx} 9`} className="block drop-shadow-sm max-w-[94vw]">
                    <polygon points={teeth} fill="#ffffff" />
                </svg>

                <p className="mt-3 text-xs text-slate-400">
                    {error
                        ? t('Open the receipt in a new tab to print it.')
                        : truncated
                            ? t('Receipt ready — scroll the paper to see it all, then press Print.')
                            : loaded
                                ? t('Receipt ready — press Print to send it to the printer.')
                                : t('Printing…')}
                </p>

                {/* Floating actions — no panel behind them */}
                <div className="mt-4 flex items-center justify-center gap-2">
                    {error && (
                        <Button
                            variant="secondary"
                            onClick={() => window.open(url, '_blank')}
                        >
                            {t('Open in tab')}
                        </Button>
                    )}
                    <Button variant="secondary" onClick={onClose}>{t('Cancel')}</Button>
                    <Button variant="primary" icon={Printer} onClick={handlePrint} disabled={!loaded}>
                        {t('Print')}
                    </Button>
                </div>
            </div>
        </div>,
        document.body
    );
}
