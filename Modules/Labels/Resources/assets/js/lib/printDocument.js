import { t } from '@app/lib/translate';
import { barcodeSvgMarkup } from './barcodes';

const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

/**
 * Build the standalone print document markup for a sheet or roll of
 * stickers. Every product in `items` produces `qty` identical stickers.
 *
 * items:   [{ product: {name, sku, barcode, barcode_type, selling_price, tax_inclusive, brand}, qty, packing_date, expiry_date }]
 * options: { show_name, show_price, price_with_tax, show_business, show_barcode, show_code, show_brand, show_packing, show_expiry,
 *            force_barcode_type }   — batch override; when unset each sticker
 *            uses product.barcode_type, then the preset's barcode_type
 * setting: preset row (inches)
 * meta:    { company_name, currency_code }
 * formatPrice: (value, currency) => string  — useCurrencyFormatter's formatCurrency
 */
export function buildLabelsHtml({ items, options, setting, meta, formatPrice }) {
    const o = options;
    const stickers = [];

    items.forEach((item) => {
        const p = item.product;
        const qty = Math.max(0, parseInt(item.qty, 10) || 0);
        const code = p.barcode || p.sku;
        const format = o.force_barcode_type || p.barcode_type || setting.barcode_type || 'CODE128';
        const svg = o.show_barcode ? barcodeSvgMarkup(code, format, { showText: o.show_code }) : null;

        for (let i = 0; i < qty; i++) {
            stickers.push(`<div class="sticker">
    ${o.show_business ? `<div class="f-business">${esc(meta.company_name)}</div>` : ''}
    ${o.show_name ? `<div class="f-name">${esc(p.name)}</div>` : ''}
    ${o.show_brand && p.brand ? `<div class="f-brand">${esc(p.brand)}</div>` : ''}
    ${o.show_price ? `<div class="f-price">${esc(formatPrice(p.selling_price, meta.currency_code))}</div>` : ''}
    ${o.show_packing && item.packing_date ? `<div class="f-date">${esc(t('PKD: {date}', { date: item.packing_date }))}</div>` : ''}
    ${o.show_expiry && item.expiry_date ? `<div class="f-date">${esc(t('EXP: {date}', { date: item.expiry_date }))}</div>` : ''}
    ${svg ? `<div class="f-barcode">${svg}</div>` : ''}
    ${!svg && o.show_code ? `<div class="f-code">${esc(code)}</div>` : ''}
</div>`);
        }
    });

    const s = setting;
    const stickerCss = `width:${s.width}in;height:${s.height}in;`;

    // Continuous roll: one sticker per printed page. Sheet: flex grid on
    // a paper-sized page with margins + inter-sticker gaps.
    const css = s.is_continuous ? `
@page { size: ${s.width}in ${s.height}in; margin: 0; }
html, body { margin: 0; padding: 0; }
.sticker { ${stickerCss} page-break-after: always; }
.sticker:last-child { page-break-after: auto; }
` : `
@page { size: ${s.paper_width}in ${s.paper_height}in; margin: 0; }
html, body { margin: 0; }
body { padding: ${s.top_margin}in 0 0 ${s.left_margin}in; }
.sheet { display: flex; flex-wrap: wrap; width: ${s.paper_width - s.left_margin}in; }
.sticker { ${stickerCss} margin: 0 ${s.col_distance}in ${s.row_distance}in 0; page-break-inside: avoid; }
`;

    const body = s.is_continuous
        ? stickers.join('\n')
        : `<div class="sheet">\n${stickers.join('\n')}\n</div>`;

    return `<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>${esc(t('Labels'))}</title>
<style>
${css}
.sticker { box-sizing: border-box; overflow: hidden; text-align: center;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    font-family: Arial, Helvetica, sans-serif; color: #000; }
.f-business { font-size: 7pt; font-weight: 700; letter-spacing: 0.3pt; }
.f-name { font-size: 8pt; font-weight: 600; line-height: 1.1; max-height: 2.2em; overflow: hidden; }
.f-brand { font-size: 6.5pt; color: #333; }
.f-price { font-size: 9pt; font-weight: 700; }
.f-date { font-size: 6.5pt; }
.f-code { font-size: 7pt; font-family: monospace; letter-spacing: 1pt; }
.f-barcode svg { max-width: 95%; height: auto; }
</style></head>
<body>
${body}
</body></html>`;
}

/**
 * Open a print window with the generated document and trigger the print
 * dialog. Returns the window handle or null when blocked by the browser.
 */
export function printLabels(payload) {
    const html = buildLabelsHtml(payload);
    const win = window.open('', '_blank', 'width=900,height=700');
    if (!win) return null;

    win.document.write(html);
    win.document.close();
    win.focus();
    // Give the renderer a tick to layout before printing.
    setTimeout(() => { win.print(); }, 150);
    return win;
}
