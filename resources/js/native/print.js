import { Capacitor } from '@capacitor/core';
import axios from 'axios';

/**
 * Native (Android WebView) printing.
 *
 * window.print() and iframe.contentWindow.print() are silent no-ops inside
 * a WebView — there is no print dialog — and a WebView can't render a PDF
 * inside an iframe at all. Printing therefore goes through
 * cordova-plugin-printer (bundled via capacitor-cordova-android-plugins),
 * which hands content to Android's PrintManager.
 *
 * installNativePrintShim() patches Window.prototype.print so every existing
 * HTML-side print call — window.print(), iframe.contentWindow.print(), and
 * popupWindow.print() — prints that window's document through the plugin
 * with zero changes at call sites. URL-based documents (PDF endpoints) must
 * go through printUrl() instead: the iframe can't even load them.
 */

export function isNativeApp() {
    try {
        return !!Capacitor?.isNativePlatform?.();
    } catch {
        return false;
    }
}

function printerPlugin() {
    return window.cordova?.plugins?.printer ?? null;
}

export function canNativePrint() {
    return isNativeApp() && !!printerPlugin();
}

let warned = false;
function nativePrintUnavailable() {
    if (warned) return;
    warned = true;
    try {
        window.alert('Printing needs the latest version of the app. Please update to print documents.');
    } catch { /* noop */ }
}

let failedWarned = false;
function nativePrintFailed() {
    if (failedWarned) return;
    failedWarned = true;
    try {
        window.alert('Could not open the print preview. Make sure a print service is enabled on this device (Settings → Printing), then try again.');
    } catch { /* noop */ }
}

function bufferToBase64(buffer) {
    const bytes = new Uint8Array(buffer);
    let binary = '';
    for (let i = 0; i < bytes.length; i += 0x8000) {
        binary += String.fromCharCode.apply(null, bytes.subarray(i, i + 0x8000));
    }
    return btoa(binary);
}

function isPdf(buffer) {
    const head = new Uint8Array(buffer.slice(0, 5));
    return String.fromCharCode(...head) === '%PDF-';
}

/** Print an HTML string via the native plugin. Resolves false when unavailable. */
export function printHtml(html, jobName = 'Document') {
    return new Promise((resolve) => {
        const printer = printerPlugin();
        const done = (ok) => {
            if (!ok) nativePrintFailed();
            resolve(ok);
        };
        if (!printer) return done(false);
        try {
            printer.print(html, { name: jobName }, (result) => done(result !== false));
        } catch {
            done(false);
        }
    });
}

/**
 * Fetch a server document and print it. Detects PDFs by magic bytes
 * (content-type is unreliable) and hands base64 to the plugin; HTML goes
 * through as markup. Resolves false when the plugin is missing.
 */
export async function printUrlNative(url, jobName = 'Document') {
    if (!canNativePrint()) {
        nativePrintUnavailable();
        return false;
    }
    try {
        const res = await axios.get(url, { responseType: 'arraybuffer' });
        let ok;
        if (isPdf(res.data)) {
            const printer = printerPlugin();
            ok = await new Promise((resolve) => {
                try {
                    printer.print(
                        `base64://${bufferToBase64(res.data)}`,
                        { name: jobName },
                        (result) => resolve(result !== false)
                    );
                } catch { resolve(false); }
            });
        } else {
            ok = await printHtml(new TextDecoder().decode(res.data), jobName);
        }
        if (!ok) nativePrintFailed();
        return ok;
    } catch {
        try { window.alert('Could not load the document for printing. Check your connection and try again.'); } catch { /* noop */ }
        return false;
    }
}

/** Print the current page's rendered DOM (native equivalent of window.print). */
export function printCurrentPage(jobName = 'Document') {
    return printHtml(printableHtmlFor(document), jobName);
}

/**
 * Builds the smallest document that still prints correctly. A marked print
 * root (the thermal receipt's PRINT_ROOT_ID, kept in sync with
 * ReceiptPrintModal) yields a tiny standalone doc — root subtree plus the
 * page's <style> blocks — instead of the entire app DOM. Serializing the
 * whole SPA (POS grid + every modal) can be tens of MB: the Cordova
 * bridge marshal plus the plugin's second WebView re-parsing it is what
 * OOM-killed the app on print. Pages without a print root keep the
 * full-document behaviour (their DOMs are small).
 */
function printableHtmlFor(doc) {
    const root = doc.getElementById('thermal-receipt-print-root');
    if (!root) return doc.documentElement.outerHTML;
    const styles = [...doc.querySelectorAll('style')]
        .map((s) => s.textContent).join('\n');
    return `<!doctype html><html><head><meta charset="utf-8"><style>${styles}</style></head><body>${root.outerHTML}</body></html>`;
}

/**
 * Patches Window.prototype.print on native so all HTML-side prints route
 * through the plugin. Must be installed before user code calls .print().
 */
let installed = false;
export function installNativePrintShim() {
    if (installed || !isNativeApp()) return;
    installed = true;
    Window.prototype.print = function print() {
        if (!canNativePrint()) {
            nativePrintUnavailable();
            return;
        }
        try {
            printHtml(printableHtmlFor(this.document))
                .then((ok) => { if (!ok) nativePrintFailed(); });
        } catch { /* cross-origin window — nothing printable */ }
    };
}
