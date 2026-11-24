import { t as tr } from './translate';

/**
 * Offline POS — client-rendered receipt.
 *
 * Server receipts are rendered from the real sale row — unreachable offline.
 * This builds a thermal-width HTML receipt from the local sale snapshot so
 * the customer still walks away with paper; it reprints the final INV-
 * number copy from the server after sync.
 */

function esc(s) {
    return String(s ?? '').replace(/[&<>"']/g, (c) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]
    ));
}

function money(n, symbol) {
    const v = Number(n) || 0;
    return `${symbol || ''}${v.toFixed(2)}`;
}

/**
 * @param display  saleDisplaySnapshot() output (lines + totals + payment)
 * @param opts     { companyName, currencySymbol, paperWidth, occurredAt, cashier }
 */
export function offlineReceiptHtml(display, opts = {}) {
    const width = Number(opts.paperWidth) || 80;
    const cur = opts.currencySymbol || '';
    const lines = display?.lines || [];
    const t = display?.totals || {};
    const ref = display?.offline_ref || 'OFFLINE';
    const when = opts.occurredAt ? new Date(opts.occurredAt) : new Date();

    const rows = lines.map((l) => `
        <tr>
            <td colspan="3" class="item">${esc(l.name)}</td>
        </tr>
        <tr>
            <td class="qty">${esc(l.qty)} × ${money(l.price, cur)}</td>
            <td></td>
            <td class="amt">${money(l.total, cur)}</td>
        </tr>`).join('');

    return `<!doctype html><html><head><meta charset="utf-8"><style>
        @page { margin: 0; }
        body { width: ${width}mm; margin: 0; padding: 4mm 2mm; font-family: monospace; font-size: 11px; color: #000; }
        .c { text-align: center; } .b { font-weight: bold; }
        table { width: 100%; border-collapse: collapse; }
        .qty { text-align: left; } .amt { text-align: right; }
        .item { padding-top: 4px; }
        hr { border: none; border-top: 1px dashed #000; margin: 4px 0; }
        .total td { font-weight: bold; font-size: 13px; padding-top: 3px; }
        .warn { font-size: 9px; margin-top: 6px; }
    </style></head><body>
        <div class="c b" style="font-size:14px">${esc(opts.companyName || 'Sale Receipt')}</div>
        <div class="c">${when.toLocaleString()}</div>
        <div class="c b">PROVISIONAL — ${esc(ref)}</div>
        ${display?.customer_name ? `<div class="c">Customer: ${esc(display.customer_name)}</div>` : ''}
        ${opts.cashier ? `<div class="c">Cashier: ${esc(opts.cashier)}</div>` : ''}
        <hr><table>${rows}</table><hr>
        <table>
            <tr><td>${tr('Subtotal')}</td><td></td><td class="amt">${money(t.subtotal, cur)}</td></tr>
            ${Number(t.discount) ? `<tr><td>${tr('Discount')}</td><td></td><td class="amt">-${money(t.discount, cur)}</td></tr>` : ''}
            ${(display?.applied_promotions || []).map((p) => `<tr><td>Promo: ${esc(p.name)}${p.code ? ` (${esc(p.code)})` : ''}</td><td></td><td class="amt">-${money(p.amount, cur)}</td></tr>`).join('')}
            ${Number(t.points) ? `<tr><td>${tr('Points Redeemed')}</td><td></td><td class="amt">-${money(t.points, cur)}</td></tr>` : ''}
            ${Number(t.tax) ? `<tr><td>Tax</td><td></td><td class="amt">${money(t.tax, cur)}</td></tr>` : ''}
            <tr class="total"><td>${tr('TOTAL')}</td><td></td><td class="amt">${money(t.grand, cur)}</td></tr>
            ${display?.payment ? `<tr><td>${esc(display.payment.method || 'PAID')}</td><td></td><td class="amt">${money(display.payment.amount, cur)}</td></tr>` : ''}
        </table>
        ${display?.loyalty && (display.loyalty.points_earned || display.loyalty.points_redeemed) ? `<hr><table>
            ${display.loyalty.points_earned ? `<tr><td>${tr('Points Earned')}</td><td></td><td class="amt">+${esc(display.loyalty.points_earned)}</td></tr>` : ''}
            ${display.loyalty.points_redeemed ? `<tr><td>${tr('Points Redeemed')}</td><td></td><td class="amt">-${esc(display.loyalty.points_redeemed)}</td></tr>` : ''}
            ${display.loyalty.new_balance != null ? `<tr><td>${tr('Points Balance')}</td><td></td><td class="amt">${esc(display.loyalty.new_balance)}</td></tr>` : ''}
        </table>` : ''}
        <hr>
        <div class="c">Thank you!</div>
        <div class="c warn">Offline sale — final invoice number assigned on sync.</div>
    </body></html>`;
}

/** Print via the same hidden-iframe trick the terminal uses for PDFs. */
export function printOfflineReceipt(display, opts = {}) {
    const html = offlineReceiptHtml(display, opts);
    const existing = document.getElementById('print-offline-iframe');
    if (existing) existing.remove();
    const iframe = document.createElement('iframe');
    iframe.id = 'print-offline-iframe';
    iframe.style.cssText = 'position:fixed;left:-9999px;top:-9999px;width:1px;height:1px;border:none';
    document.body.appendChild(iframe);
    const doc = iframe.contentWindow.document;
    doc.open();
    doc.write(html);
    doc.close();
    iframe.onload = () => {
        try { iframe.contentWindow.focus(); iframe.contentWindow.print(); } catch { /* popup blocked — receipt stays in preview */ }
    };
    return html;
}
