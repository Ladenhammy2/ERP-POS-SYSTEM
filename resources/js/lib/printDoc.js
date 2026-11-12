import { isNativeApp, canNativePrint, printUrlNative } from '../native/print';

/**
 * Print a server document by URL (invoice PDF, delivery note, receipt HTML…).
 *
 * Browser: hidden iframe → contentWindow.print() → window.open fallback —
 * the pattern every page used to inline.
 * Native: the WebView can't render PDFs in iframes and print() is a no-op,
 * so the document is fetched and handed to cordova-plugin-printer instead.
 */
export async function printUrl(url, jobName = 'Document') {
    if (isNativeApp()) {
        return printUrlNative(url, jobName);
    }

    return new Promise((resolve) => {
        const existing = document.getElementById('print-pdf-iframe');
        if (existing) existing.remove();

        const iframe = document.createElement('iframe');
        iframe.id = 'print-pdf-iframe';
        iframe.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:1px;height:1px;border:none;';
        iframe.src = url;
        iframe.onload = () => {
            try {
                iframe.contentWindow?.focus();
                iframe.contentWindow?.print();
            } catch {
                window.open(url, '_blank');
                iframe.remove();
            }
            resolve(true);
        };
        document.body.appendChild(iframe);
    });
}

export { isNativeApp, canNativePrint };
