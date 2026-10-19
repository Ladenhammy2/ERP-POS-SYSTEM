import JsBarcode from 'jsbarcode';

/**
 * Render a barcode as standalone SVG markup for embedding in the print
 * document. The value falls back to the product SKU when no explicit
 * barcode exists; symbologies that reject the input (e.g. non-numeric
 * EAN-13) fall back to CODE128 — anything still invalid returns null so
 * the label can render text-only.
 */
export function barcodeSvgMarkup(value, format = 'CODE128', { showText = true } = {}) {
    const text = String(value ?? '').trim();
    if (!text) return null;

    for (const fmt of [format, 'CODE128']) {
        try {
            const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            JsBarcode(svg, text, {
                format: fmt,
                displayValue: showText,
                fontSize: 14,
                margin: 0,
                height: 40,
                width: 1.4,
            });
            return svg.outerHTML;
        } catch {
            // invalid input for this symbology — try the fallback
        }
    }
    return null;
}

export const BARCODE_TYPES = [
    { value: 'CODE128', label: 'Code 128 (auto)' },
    { value: 'EAN13', label: 'EAN-13' },
    { value: 'UPCA', label: 'UPC-A' },
    { value: 'CODE39', label: 'Code 39' },
];
