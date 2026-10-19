import React, { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import axios from 'axios';
import DOMPurify from 'dompurify';
import { Printer } from 'lucide-react';
import Modal from './Modal';
import Button from './Button';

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
 * (api/sales/{id}/receipt) and renders it inline — no iframe — inside a CSS
 * thermal printer whose paper strip unrolls to reveal the live receipt.
 * Print only fires the OS dialog on explicit button press.
 */
export default function ReceiptPrintModal({ isOpen, onClose, url, paperWidth = 80 }) {
    const [markup, setMarkup] = useState('');
    const [styleText, setStyleText] = useState('');
    const [error, setError] = useState(false);
    const [contentH, setContentH] = useState(0);
    const contentRef = useRef(null);

    // mm → CSS px @96dpi, floored so the strip never gets awkwardly thin
    const paperPx = Math.max(210, Math.round((paperWidth || 80) * 3.7795));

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
    const maxPaperH = Math.round(
        (typeof window !== 'undefined' ? window.innerHeight : 700) * 0.55
    );
    // Paper "prints" out of the slot: grows from nothing to full receipt.
    const paperH = loaded ? Math.min(contentH + 18 || 40, maxPaperH) : (error ? 56 : 30);

    const handlePrint = () => {
        if (!loaded) return;
        window.print();
    };

    // Torn-paper zigzag — an SVG row of downward white teeth under the strip.
    const teeth = Array.from(
        { length: Math.ceil(paperPx / 12) * 2 + 1 },
        (_, i) => `${i * 6},${i % 2 ? 9 : 0}`
    ).join(' ');

    return (
        <Modal
            isOpen={isOpen}
            onClose={onClose}
            title="Print Receipt"
            size="sm"
            footer={
                <div className="flex items-center justify-end gap-2">
                    {error && (
                        <Button
                            variant="secondary"
                            onClick={() => window.open(url, '_blank')}
                        >
                            Open in tab
                        </Button>
                    )}
                    <Button variant="secondary" onClick={onClose}>Cancel</Button>
                    <Button variant="primary" icon={Printer} onClick={handlePrint} disabled={!loaded}>
                        Print
                    </Button>
                </div>
            }
        >
            {/* Scoped receipt styles + print-only rules (no iframe anywhere) */}
            {loaded && <style>{`${styleText}\n${PRINT_CSS}`}</style>}

            {/* Print-only copy: hidden on screen, the only visible node when
                the OS print dialog renders the page. */}
            {loaded && createPortal(
                <div
                    id={PRINT_ROOT_ID}
                    className={SCOPE}
                    dangerouslySetInnerHTML={{ __html: markup }}
                />,
                document.body
            )}

            <div className="flex flex-col items-center py-2 select-none">
                {/* Printer body */}
                <div style={{ width: paperPx + 28 }} className="max-w-full">
                    <div className="relative h-20 rounded-t-2xl bg-gradient-to-b from-slate-500 via-slate-700 to-slate-800 dark:from-slate-700 dark:via-slate-900 dark:to-slate-950 shadow-xl border border-slate-600 dark:border-slate-800">
                        {/* top cover */}
                        <div className="absolute inset-x-3 top-2 h-9 rounded-t-xl rounded-b-md bg-gradient-to-b from-slate-400/70 to-slate-600/50 dark:from-slate-600 dark:to-slate-800 border-b border-slate-500/50" />
                        {/* brand + status LED */}
                        <div className="absolute top-4 left-5 text-[10px] font-semibold tracking-[0.2em] text-slate-200 uppercase">
                            Thermal {paperWidth}mm
                        </div>
                        <div className={`absolute top-4 right-5 w-2.5 h-2.5 rounded-full ${loaded ? 'bg-emerald-400' : 'bg-amber-400 animate-pulse'}`} />
                        {/* buttons */}
                        <div className="absolute bottom-2.5 right-5 flex items-center gap-1.5">
                            <span className="w-5 h-1.5 rounded-full bg-slate-500/90" />
                            <span className="w-5 h-1.5 rounded-full bg-slate-500/90" />
                            <span className={`w-3 h-3 rounded-full border ${loaded ? 'border-emerald-300 bg-emerald-500/80' : 'border-amber-300 bg-amber-500/80'}`} />
                        </div>
                        {/* paper slot */}
                        <div className="absolute -bottom-0.5 left-4 right-4 h-2.5 bg-slate-950 rounded-t-sm shadow-[inset_0_2px_3px_rgba(0,0,0,0.9)]" />
                    </div>
                </div>

                {/* Paper strip unrolling from the slot — receipt markup is
                    injected inline so it renders live as the strip grows. */}
                <div
                    className="relative bg-white overflow-hidden shadow-[0_10px_18px_-8px_rgba(15,23,42,0.35),inset_0_5px_6px_-5px_rgba(15,23,42,0.4)]"
                    style={{
                        width: `${paperPx}px`,
                        height: `${paperH}px`,
                        transition: 'height 1.3s cubic-bezier(0.22, 1, 0.36, 1)',
                    }}
                >
                    {loaded && (
                        <div
                            ref={contentRef}
                            className={SCOPE}
                            dangerouslySetInnerHTML={{ __html: markup }}
                        />
                    )}
                    {!loaded && !error && (
                        <div className="absolute inset-x-0 top-0 h-8 flex items-center justify-center text-[10px] text-slate-400 tracking-widest animate-pulse">
                            ···
                        </div>
                    )}
                    {error && (
                        <div className="absolute inset-0 flex items-center justify-center px-4 text-center text-[11px] text-red-500">
                            Could not load the receipt.
                        </div>
                    )}
                </div>
                {/* torn edge */}
                <svg width={paperPx} height="9" preserveAspectRatio="none" viewBox={`0 0 ${paperPx} 9`} className="block drop-shadow-sm">
                    <polygon points={teeth} fill="#ffffff" />
                </svg>

                <p className="mt-3 text-xs text-slate-400 dark:text-slate-500">
                    {error
                        ? 'Open the receipt in a new tab to print it.'
                        : loaded
                            ? 'Receipt ready — press Print to send it to the printer.'
                            : 'Printing…'}
                </p>
            </div>
        </Modal>
    );
}
