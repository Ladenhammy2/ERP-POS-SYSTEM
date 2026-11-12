/**
 * docs-screenshot-sales.mjs — numbered-field screenshots for the sales area:
 * Sales tab (+row actions, payment modals), Create Sale form, Drafts tab,
 * Create Draft, Proforma tab, Create Proforma, Quotations, Create Quotation,
 * Sales Returns tab, Create Return wizard, View Return.
 *
 * Badges restart per page: list shots are always 1-8 (header, add button,
 * tab strip, filters, toolbar, table, row actions, pagination); form shots
 * continue 9+ field by field.
 *
 * Usage: node scripts/docs-screenshot-sales.mjs
 * Requires scripts/.docs-demo.json (seed-docs-demo.php).
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const BASE = 'https://localhost/pay';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const OUT_DIR = 'resources/js/modules/admin/docs/sales';
const CHROME = [
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
].find((p) => fs.existsSync(p));

const M = JSON.parse(fs.readFileSync('scripts/.docs-demo.json', 'utf8'));
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: true,
    defaultViewport: { width: 1440, height: 900, deviceScaleFactor: 1.5 },
    args: ['--force-device-scale-factor=1'],
    acceptInsecureCerts: true,
});
const page = await browser.newPage();
await page.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'light' }]);
await page.evaluateOnNewDocument(() => { localStorage.setItem('theme', 'light'); });

const api = (method, url, body) => page.evaluate(async ({ method, url, body }) => {
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const res = await fetch(url, {
        method,
        headers: { 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    let json = null;
    try { json = await res.json(); } catch { /* non-json */ }
    return { status: res.status, json };
}, { method, url, body });

// ── login + demo company ────────────────────────────────────────────────
await page.goto(BASE, { waitUntil: 'networkidle2', timeout: 60000 });
await sleep(1500);
if (await page.waitForSelector('input[type=email]', { timeout: 8000 }).then(() => true).catch(() => false)) {
    await page.type('input[type=email]', M.user.email);
    await page.type('input[type=password]', M.user.password);
    await page.$eval('input[type=email]', (el) => el.closest('form').requestSubmit());
    await page.waitForFunction(() => !document.querySelector('input[type=email]'), { timeout: 30000 }).catch(() => {});
    await sleep(2500);
}
{
    const probe = await api('GET', `${BASE}/api/user`);
    if (probe.status !== 200) throw new Error('not authenticated');
    const sw = await api('POST', `${BASE}/api/company/switch/${M.company_id}`);
    if (sw.status >= 400) throw new Error('company switch failed');
    console.log('  session ok — demo company', M.company_id);
}

fs.mkdirSync(OUT_DIR, { recursive: true });

// ── overlay machinery (same as docs-screenshot-product-details.mjs) ─────
const clearOverlays = () => page.evaluate(() =>
    document.querySelectorAll('.__docnum,.__docring').forEach((e) => e.remove()));

const annotate = async (fields) => {
    const placed = await page.evaluate((specs) => {
        const byText = (scope, sel, text) => [...scope.querySelectorAll(sel)].find((e) => (e.textContent || '').trim().startsWith(text));
        const find = (s) => {
            const scope = (s.within && document.querySelector(s.within)) || document;
            switch (s.kind) {
                case 'sel': {
                    let el = s.idx ? scope.querySelectorAll(s.sel)[s.idx] : scope.querySelector(s.sel);
                    for (let i = 0; el && i < (s.up || 0); i++) el = el.parentElement;
                    return el || null;
                }
                case 'h2':
                case 'h3': {
                    const h = byText(scope, s.kind, s.text);
                    return h ? h.parentElement : null;
                }
                case 'card': {
                    const t = [...scope.querySelectorAll('p, h3, h4, span, div, fieldset, legend')]
                        .filter((e) => (e.textContent || '').trim().startsWith(s.text))
                        .sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0];
                    return t ? (t.closest('.rounded-xl') || t.closest('fieldset') || t.parentElement) : null;
                }
                case 'lbl': {
                    return [...scope.querySelectorAll('label')].find((e) => (e.textContent || '').trim().startsWith(s.text)) || null;
                }
                case 'label': {
                    const lab = [...scope.querySelectorAll('label')].find((e) => (e.textContent || '').trim().startsWith(s.text));
                    return lab ? lab.parentElement : null;
                }
                case 'msg': {
                    return [...scope.querySelectorAll('p')].find((e) => (e.textContent || '').includes(s.text)) || null;
                }
                case 'footer': {
                    const c = [...scope.querySelectorAll('button')].find((e) => (e.textContent || '').trim() === 'Cancel');
                    return c ? c.parentElement : null;
                }
                case 'filterstrip': {
                    const f = [...scope.querySelectorAll('button, span, div, p')].find((e) => (e.textContent || '').trim() === 'Filters');
                    if (!f) return null;
                    let node = f;
                    for (let i = 0; i < 6 && node; i++) {
                        if (node.className && /rounded|border/.test(String(node.className)) && node.querySelector('button, input, select')) return node;
                        node = node.parentElement;
                    }
                    return f.parentElement;
                }
                case 'toolbar': {
                    const search = (document.querySelector('main') || scope).querySelector('input[placeholder*="Search"]');
                    if (!search) return null;
                    let node = search;
                    for (let i = 0; i < 8 && node; i++) {
                        const r = node.getBoundingClientRect();
                        if (node.querySelectorAll('button').length >= 2 && r.width > 500 && r.width < 1400) return node;
                        node = node.parentElement;
                    }
                    return search.parentElement;
                }
                case 'pagination': {
                    const s = [...(document.querySelector('main') || scope).querySelectorAll('span')]
                        .find((e) => (e.textContent || '').trim().startsWith('Showing'));
                    if (!s) return null;
                    return s.closest('div.flex.flex-wrap') || s.parentElement;
                }
                case 'rowaction': {
                    const td = scope.querySelector('tbody tr td:last-child button');
                    return td || scope.querySelector('tbody tr td:last-child');
                }
                case 'tabstrip': {
                    const nav = [...document.querySelectorAll('main div.border-b nav')].find((n) =>
                        [...n.querySelectorAll('button')].some((b) => (b.textContent || '').includes('Drafts')));
                    return nav ? nav.closest('div.border-b') : null;
                }
                case 'btn': {
                    const all = [...scope.querySelectorAll('button')].filter((e) => (e.textContent || '').trim().startsWith(s.text) && e.offsetParent);
                    return s.last ? (all[all.length - 1] || null) : (all[0] || null);
                }
                case 'menupanel': {
                    // open row-action dropdown — the floating menu under the row
                    const menus = [...document.querySelectorAll('main .absolute, main [class*="dropdown"], main .z-50')]
                        .filter((e) => e.offsetParent && e.querySelectorAll('button').length >= 3 && e.getBoundingClientRect().width < 320);
                    return menus[0] || null;
                }
                case 'text': {
                    const els = [...scope.querySelectorAll('span, p, div, label, h3, h4, legend, strong')]
                        .filter((e) => e.children.length <= 3 && (e.textContent || '').trim().startsWith(s.text));
                    return els.sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0] || null;
                }
                default: return null;
            }
        };
        const out = [];
        for (const s of specs) {
            const el = find(s);
            if (!el) { out.push({ n: s.n, ok: false }); continue; }
            const r = el.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) { out.push({ n: s.n, ok: false, dbg: 'zero-size ' + el.tagName }); continue; }
            const dbg = `${el.tagName.toLowerCase()} "${(el.textContent || '').trim().slice(0, 34)}" @${Math.round(r.left)},${Math.round(r.top)} ${Math.round(r.width)}x${Math.round(r.height)}`;
            const ring = document.createElement('div');
            ring.className = '__docring';
            ring.style.cssText = `position:fixed;left:${r.left - 5}px;top:${r.top - 5}px;width:${r.width + 10}px;height:${r.height + 10}px;border:3px solid #f43f5e;border-radius:9px;pointer-events:none;z-index:2147483640;`;
            const badge = document.createElement('div');
            badge.className = '__docnum';
            badge.style.cssText = `position:fixed;left:${r.left - 16}px;top:${r.top - 16}px;width:26px;height:26px;border-radius:50%;background:#f43f5e;color:#fff;font:700 14px/26px Arial;text-align:center;box-shadow:0 0 8px rgba(244,63,94,.7);pointer-events:none;z-index:2147483647;`;
            badge.textContent = String(s.n);
            document.body.appendChild(ring);
            document.body.appendChild(badge);
            out.push({ n: s.n, ok: true, dbg });
        }
        return out;
    }, fields);
    for (const p of placed) console.log(p.ok ? `    ${p.n}: ${p.dbg}` : `  ! field ${p.n} not found${p.dbg ? ' (' + p.dbg + ')' : ''}`);
};

const shot = async (file, fields, opts = {}) => {
    if (opts.viewportH) {
        await page.setViewport({ width: 1440, height: opts.viewportH, deviceScaleFactor: 1.5 });
        await sleep(500);
    }
    if (opts.scrollToTop) {
        await page.evaluate(() => (document.querySelector('main') || document.scrollingElement).scrollTo({ top: 0, behavior: 'instant' }));
        await sleep(400);
    }
    if (opts.scrollSel) {
        await page.evaluate((sel) => document.querySelector(sel)?.scrollIntoView({ block: 'start', behavior: 'instant' }), opts.scrollSel);
        await sleep(400);
    }
    await annotate(fields);
    await sleep(300);
    const rect = await page.evaluate(() => {
        const rings = [...document.querySelectorAll('.__docring')];
        if (!rings.length) return null;
        let x1 = 1e9, y1 = 1e9, x2 = -1e9, y2 = -1e9;
        for (const r of rings) {
            const b = r.getBoundingClientRect();
            x1 = Math.min(x1, b.left); y1 = Math.min(y1, b.top);
            x2 = Math.max(x2, b.right); y2 = Math.max(y2, b.bottom);
        }
        return { x: x1, y: y1, width: x2 - x1, height: y2 - y1 };
    });
    if (!rect) { console.log(`  ! ${file}: no rings placed`); await clearOverlays(); return; }
    const pad = 30;
    const vw = page.viewport().width, vh = page.viewport().height;
    const clipH = Math.min(rect.height + pad * 2, vh - Math.max(0, rect.y - pad));
    const clipW = Math.min(rect.width + pad * 2, vw - Math.max(0, rect.x - pad));
    if (clipH <= 0 || clipW <= 0) {
        console.log(`  ! ${file}: rings outside viewport (y=${Math.round(rect.y)} vh=${vh})`);
        await clearOverlays();
        return;
    }
    await page.screenshot({
        path: path.join(OUT_DIR, `${file}.png`),
        clip: {
            x: Math.max(0, rect.x - pad),
            y: Math.max(0, rect.y - pad),
            width: clipW,
            height: clipH,
        },
    });
    console.log(`  ${file}.png`);
    await clearOverlays();
    if (opts.viewportH) {
        await page.setViewport({ width: 1440, height: 900, deviceScaleFactor: 1.5 });
        await sleep(400);
    }
};

// ── shared helpers ──────────────────────────────────────────────────────
const clickText = (sel, text) => page.evaluate(({ sel, text }) => {
    const el = [...document.querySelectorAll(sel)].find((e) => (e.textContent || '').trim().startsWith(text) && e.offsetParent);
    if (!el) return false;
    el.click();
    return true;
}, { sel, text });

const clickExact = (sel, text, last) => page.evaluate(({ sel, text, last }) => {
    const all = [...document.querySelectorAll(sel)].filter((e) => (e.textContent || '').trim() === text && e.offsetParent);
    const el = last ? all[all.length - 1] : all[0];
    if (!el) return false;
    el.click();
    return true;
}, { sel, text, last });

const waitRows = () => page.waitForFunction(() =>
    document.querySelector('tbody tr td:last-child button'),
    { timeout: 30000 }).catch(() => console.log('  ! table rows did not load'));

const waitFilters = () => page.waitForFunction(() =>
    !((document.querySelector('main')?.innerText) || '').includes('Loading…'),
    { timeout: 20000 }).catch(() => console.log('  ! filter chips still loading'));

const clickTab = (label) => page.evaluate((label) => {
    const nav = [...document.querySelectorAll('main div.border-b nav')].find((n) =>
        [...n.querySelectorAll('button')].some((b) => (b.textContent || '').trim().startsWith(label)));
    const btn = nav && [...nav.querySelectorAll('button')].find((b) => (b.textContent || '').trim().startsWith(label));
    if (btn) { btn.click(); return true; }
    return false;
}, label);

const MODAL = '.fixed.inset-0.z-50';
const closeModal = async () => {
    await page.evaluate(() => {
        const m = document.querySelector('.fixed.inset-0.z-50');
        if (!m) return;
        const x = m.querySelector('button[aria-label="Close"]') ||
            [...m.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Cancel');
        if (x) x.click();
    });
    await sleep(500);
};

const openRowMenu = async () => {
    await page.evaluate(() => {
        const b = document.querySelector('tbody tr td:last-child button');
        if (b) { b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click(); }
    });
    await sleep(600);
};

const hideFooter = () => page.evaluate(() => { const f = document.querySelector('footer'); if (f) f.style.display = 'none'; });

const listFields = (titleText, addBtn) => [
    { n: 1, kind: 'h2', text: titleText },
    { n: 2, kind: 'btn', text: addBtn },
    { n: 3, kind: 'tabstrip' },
    { n: 4, kind: 'filterstrip' },
    { n: 5, kind: 'toolbar' },
    { n: 6, kind: 'sel', sel: '.datatable-scroll' },
    { n: 7, kind: 'rowaction' },
    { n: 8, kind: 'pagination' },
];
// standalone list pages (Quotations) have no tab strip — renumber down.
const listFieldsNoTab = (titleText, addBtn) => [
    { n: 1, kind: 'h2', text: titleText },
    { n: 2, kind: 'btn', text: addBtn },
    { n: 3, kind: 'filterstrip' },
    { n: 4, kind: 'toolbar' },
    { n: 5, kind: 'sel', sel: '.datatable-scroll' },
    { n: 6, kind: 'rowaction' },
    { n: 7, kind: 'pagination' },
];

// Create forms render only after their mount fetches resolve — wait for the
// meta-card labels (present on every line-item form; the product-search
// input alone can appear earlier and race the mount).
const waitForm = () => page.waitForFunction(
    () => document.querySelectorAll('main label').length > 5,
    { timeout: 45000 },
).catch(() => console.log('  ! form did not mount'));

// ═══════════════════ SEEDING ════════════════════════════════════════════
console.log('\n=== seeding demo records ===');
// search-products returns [] for an empty term — use a broad letter match.
const prod = await api('GET', `${BASE}/api/sales/search-products?search=a&per_page=25`);
const product = (prod.json?.data || []).filter((p) => (p.available_qty ?? 0) > 0)
    .sort((a, b) => b.available_qty - a.available_qty)[0] || prod.json?.data?.[0];
const cust = await api('GET', `${BASE}/api/customers/search?search=&per_page=3`);
const customer = cust.json?.data?.[0];
console.log('  product:', product?.name, 'qty', product?.available_qty, '| customer:', customer?.name);
const today = new Date().toISOString().slice(0, 10);
const nextMonth = new Date(Date.now() + 30 * 86400e3).toISOString().slice(0, 10);
const line = (pid, price) => ({ product_id: pid, quantity: 1, unit_price: price, discount_type: 'NONE', discount_value: 0 });

// draft sale
{
    const drafts = await api('GET', `${BASE}/api/sales?status=DRAFT&per_page=1`);
    if ((drafts.json?.meta?.total ?? drafts.json?.total ?? drafts.json?.data?.length ?? 0) === 0 && product) {
        const r = await api('POST', `${BASE}/api/sales`, {
            customer_id: customer?.id, sale_date: today, status: 'DRAFT',
            items: [line(product.id, product.selling_price || 10)],
        });
        console.log('  draft sale:', r.status, r.json?.message || '');
    }
}
// unpaid completed sale (so the Payment row action exists)
{
    const unpaid = await api('GET', `${BASE}/api/sales?payment_status=UNPAID&status=COMPLETED&per_page=1`);
    if ((unpaid.json?.meta?.total ?? unpaid.json?.total ?? unpaid.json?.data?.length ?? 0) === 0 && product) {
        const r = await api('POST', `${BASE}/api/sales`, {
            customer_id: customer?.id, sale_date: today, status: 'COMPLETED',
            items: [line(product.id, product.selling_price || 10)],
        });
        console.log('  unpaid sale:', r.status, r.json?.message || '');
    }
}
// quotation
{
    const q = await api('GET', `${BASE}/api/quotations?per_page=1`);
    if ((q.json?.meta?.total ?? q.json?.total ?? q.json?.data?.length ?? 0) === 0 && product) {
        const r = await api('POST', `${BASE}/api/quotations`, {
            customer_id: customer?.id, quote_date: today, valid_until: nextMonth, status: 'SENT',
            items: [line(product.id, product.selling_price || 10)],
        });
        console.log('  quotation:', r.status, r.json?.message || '');
    }
}
// proforma
{
    const p = await api('GET', `${BASE}/api/proformas?per_page=1`);
    if ((p.json?.meta?.total ?? p.json?.total ?? p.json?.data?.length ?? 0) === 0 && product) {
        const r = await api('POST', `${BASE}/api/proformas`, {
            customer_id: customer?.id, proforma_date: today, valid_until: nextMonth, status: 'SENT',
            items: [line(product.id, product.selling_price || 10)],
        });
        console.log('  proforma:', r.status, r.json?.message || '');
    }
}
// sales return (partial, qty 1, against the newest completed sale)
{
    const rets = await api('GET', `${BASE}/api/sales-returns?per_page=1`);
    if ((rets.json?.meta?.total ?? rets.json?.total ?? rets.json?.data?.length ?? 0) === 0) {
        const sales = await api('GET', `${BASE}/api/sales?status=COMPLETED&per_page=50&sort=-created_at`);
        const sale = (sales.json?.data || []).find((s) => parseFloat(s.grand_total || 0) > 0 && (s.items?.length ?? 0) === 0 === false);
        let item = null, saleId = null;
        for (const s of sales.json?.data || []) {
            const d = await api('GET', `${BASE}/api/sales/${s.id}`);
            const it = (d.json?.data?.items || d.json?.items || [])[0];
            if (it) { item = it; saleId = s.id; break; }
        }
        if (item) {
            const r = await api('POST', `${BASE}/api/sales-returns`, {
                sale_id: saleId, return_date: today, reason: 'CUSTOMER_RETURN',
                items: [{ sale_item_id: item.id, quantity: 1, condition: 'RESALABLE' }],
            });
            console.log('  return:', r.status, r.json?.message || JSON.stringify(r.json?.errors || ''));
        } else console.log('  ! no sale items for return seeding');
    }
}

// ═══════════════════ 1 · SALES TAB ══════════════════════════════════════
console.log('\n=== sales — Sales tab ===');
await page.goto(`${BASE}/pos.sales`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() => document.body.innerText.includes('Sales'), { timeout: 30000 }).catch(() => {});
await waitRows(); await waitFilters(); await hideFooter(); await sleep(2000);

await shot('s-list', listFields('Sales', 'New Sale'), { viewportH: 1300, scrollToTop: true });

// row actions menu — open on first row (newest sale)
await openRowMenu();
await shot('s-actions', [{ n: 9, kind: 'menupanel' }]);
await page.keyboard.press('Escape');
await sleep(400);

// Payment modal — needs a row with balance_due > 0 (unpaid sale seeded)
{
    // find the row whose Payment cell shows Unpaid/Partially and open its menu
    const opened = await page.evaluate(() => {
        const rows = [...document.querySelectorAll('tbody tr')];
        const row = rows.find((r) => /Unpaid|Partially Paid/.test(r.textContent || ''));
        const b = row && row.querySelector('td:last-child button');
        if (!b) return false;
        b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click();
        return true;
    });
    if (opened) {
        await sleep(600);
        if (await clickText('main .absolute button, main [class*="dropdown"] button, .fixed button', 'Payment')) {
            // the modal animates in — rings measured too early are offset/stretched
            await sleep(1500);
            await shot('s-payment', [
                { n: 10, kind: 'label', text: 'Payment Date', within: MODAL },
                { n: 11, kind: 'label', text: 'Amount', within: MODAL },
                { n: 12, kind: 'label', text: 'Payment Method', within: MODAL },
                { n: 13, kind: 'label', text: 'Payment Account', within: MODAL },
                { n: 14, kind: 'label', text: 'Reference No', within: MODAL },
                { n: 15, kind: 'label', text: 'Collected By', within: MODAL },
                { n: 16, kind: 'label', text: 'Notes', within: MODAL },
                { n: 17, kind: 'footer', within: MODAL },
            ], { viewportH: 1100 });
            await closeModal();
        } else console.log('  ! Payment menu item not found');
        await page.keyboard.press('Escape'); await sleep(400);
    } else console.log('  ! no unpaid/partial row found');
}

// View Payment modal — paid row
{
    const opened = await page.evaluate(() => {
        const rows = [...document.querySelectorAll('tbody tr')];
        const row = rows.find((r) => (r.textContent || '').includes('Paid') && !(r.textContent || '').includes('Unpaid'));
        const b = row && row.querySelector('td:last-child button');
        if (!b) return false;
        b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click();
        return true;
    });
    if (opened) {
        await sleep(600);
        if (await clickText('main .absolute button, main [class*="dropdown"] button, .fixed button', 'View Payment')) {
            await page.waitForFunction(() => {
                const m = document.querySelector('.fixed.inset-0.z-50');
                return m !== null && !(m.innerText || '').includes('Loading') && m.querySelector('tbody tr') !== null;
            }, { timeout: 20000 }).catch(() => console.log('  ! payment records did not load'));
            await sleep(500);
            await shot('s-payments', [
                { n: 18, kind: 'card', text: 'Payment Records', within: MODAL },
            ], { viewportH: 1100 });
            await closeModal();
        } else console.log('  ! View Payment menu item not found');
        await page.keyboard.press('Escape'); await sleep(400);
    } else console.log('  ! no paid row found');
}

// delete confirmation
await openRowMenu();
if (await clickText('main .absolute button, main [class*="dropdown"] button, .fixed button', 'Delete')) {
    await sleep(700);
    await shot('s-delete', [
        { n: 19, kind: 'msg', text: 'Are you sure', within: MODAL },
        { n: 20, kind: 'footer', within: MODAL },
    ]);
    await closeModal();
}

// ═══════════════════ 2 · CREATE SALE ════════════════════════════════════
console.log('\n=== cs — Create Sale ===');
await page.goto(`${BASE}/pos.sales.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm();
await sleep(1500); await hideFooter();

await shot('cs-meta', [
    { n: 1, kind: 'label', text: 'Invoice Number' },
    { n: 2, kind: 'label', text: 'Branch / Location' },
    { n: 3, kind: 'label', text: 'Customer' },
    { n: 4, kind: 'label', text: 'Sale Date' },
    { n: 5, kind: 'label', text: 'Price Type' },
    { n: 6, kind: 'label', text: 'Items' },
], { scrollToTop: true });

// add a product to the cart so the lines table shows a real row
{
    const cartRows = () => page.evaluate(() => document.querySelectorAll('main tbody button[title*="Click to edit"]').length);
    const inp = await page.$('main input[placeholder*="Search product"]');
    if (inp && product) {
        for (let attempt = 0; attempt < 2 && (await cartRows()) === 0; attempt++) {
            await inp.click();
            await inp.type(product.name.slice(0, 8), { delay: 40 });
            await sleep(1800);
            let clicked = await page.evaluate(() => {
                const btn = [...document.querySelectorAll('main div[class*="z-30"] button, main div[class*="z-40"] button')]
                    .find((b) => !b.disabled && b.offsetParent);
                if (btn) { btn.click(); return true; }
                return false;
            });
            if (!clicked) {
                // keyboard path — highlight first result then Enter
                await page.keyboard.press('ArrowDown');
                await sleep(250);
                await page.keyboard.press('Enter');
                await sleep(600);
            }
            console.log(`  cart pick attempt ${attempt + 1}:`, clicked || (await cartRows()) > 0);
        }
        await page.keyboard.press('Escape');
    }
}

await shot('cs-lines', [
    { n: 7, kind: 'sel', sel: 'input[placeholder*="Search product"]' },
    { n: 8, kind: 'card', text: 'Line Items' },
]);

// Edit Item modal — click the product-name cell of the first cart row
{
    const opened = await page.evaluate(() => {
        const b = document.querySelector('main tbody button[title*="Click to edit"]');
        if (b) { b.click(); return true; }
        return false;
    });
    if (opened) {
        await sleep(700);
        // pick a non-NONE discount type so the Discount Value field renders
        await page.evaluate(() => {
            const m = document.querySelector('.fixed.inset-0.z-50');
            const b = m && [...m.querySelectorAll('button')].find((e) => (e.textContent || '').trim() === 'Fixed');
            if (b) b.click();
        });
        await sleep(400);
        await shot('cs-itemmodal', [
            { n: 9, kind: 'label', text: 'Unit Price', within: MODAL },
            { n: 10, kind: 'label', text: 'Discount Type', within: MODAL },
            { n: 11, kind: 'label', text: 'Discount Value', within: MODAL },
            { n: 12, kind: 'label', text: 'Note', within: MODAL },
            { n: 13, kind: 'footer', within: MODAL },
        ]);
        await closeModal();
    } else console.log('  ! item edit cell not found');
}

await shot('cs-discount-tax', [
    { n: 14, kind: 'card', text: 'Invoice Discount' },
    { n: 15, kind: 'card', text: 'Order Tax' },
], { scrollSel: 'legend' });

await shot('cs-shipping', [
    { n: 16, kind: 'label', text: 'Sale Person' },
    { n: 17, kind: 'label', text: 'Shipping Address' },
    { n: 18, kind: 'label', text: 'Shipping Charges' },
    { n: 19, kind: 'label', text: 'Shipping Status' },
    { n: 20, kind: 'label', text: 'Delivered To' },
    { n: 21, kind: 'label', text: 'Delivery Person' },
    { n: 22, kind: 'label', text: 'Shipping Document' },
]);

await shot('cs-notes-pay', [
    { n: 23, kind: 'card', text: 'Notes' },
    { n: 24, kind: 'card', text: 'Payment Collection' },
]);

await shot('cs-summary', [
    { n: 25, kind: 'card', text: 'Financial Summary' },
    { n: 26, kind: 'footer' },
], { viewportH: 1200 });

// ═══════════════════ 3 · DRAFTS TAB ═════════════════════════════════════
console.log('\n=== drafts — Drafts tab ===');
await page.goto(`${BASE}/pos.sales`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows();
if (await clickTab('Drafts')) {
    await sleep(1500); await waitRows(); await hideFooter(); await sleep(800);
    await shot('d-list', listFields('Sales', 'Create Draft'), { viewportH: 1300, scrollToTop: true });
    await openRowMenu();
    await shot('d-actions', [{ n: 9, kind: 'menupanel' }]);
    await page.keyboard.press('Escape'); await sleep(400);
} else console.log('  ! Drafts tab not found');

// ═══════════════════ 4 · CREATE DRAFT ═══════════════════════════════════
console.log('\n=== cd — Create Draft ===');
await page.goto(`${BASE}/pos.sales.create_draft`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm();
await sleep(1500); await hideFooter();

await shot('cd-meta', [
    { n: 1, kind: 'label', text: 'Invoice Number' },
    { n: 2, kind: 'label', text: 'Branch / Location' },
    { n: 3, kind: 'label', text: 'Customer' },
    { n: 4, kind: 'label', text: 'Sale Date' },
    { n: 5, kind: 'label', text: 'Price Type' },
    { n: 6, kind: 'label', text: 'Items' },
], { scrollToTop: true });

await shot('cd-lines', [
    { n: 7, kind: 'sel', sel: 'input[placeholder*="Search product"]' },
    { n: 8, kind: 'card', text: 'Line Items' },
]);

await shot('cd-tail', [
    { n: 9, kind: 'text', text: 'Draft mode' },
    { n: 10, kind: 'footer' },
], { viewportH: 1750 });

// ═══════════════════ 5 · PROFORMA TAB ═══════════════════════════════════
console.log('\n=== pf — Proforma tab ===');
await page.goto(`${BASE}/pos.sales`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows();
if (await clickTab('Proforma')) {
    await sleep(1500); await waitRows(); await hideFooter(); await sleep(800);
    await shot('pf-list', listFields('Sales', 'Create Proforma'), { viewportH: 1300, scrollToTop: true });
    await openRowMenu();
    await shot('pf-actions', [{ n: 9, kind: 'menupanel' }]);
    await page.keyboard.press('Escape'); await sleep(400);
} else console.log('  ! Proforma tab not found');

// ═══════════════════ 6 · CREATE PROFORMA ════════════════════════════════
console.log('\n=== cpf — Create Proforma ===');
await page.goto(`${BASE}/pos.proformas.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm();
await sleep(1500); await hideFooter();

await shot('cpf-meta', [
    { n: 1, kind: 'label', text: 'Proforma Number' },
    { n: 2, kind: 'label', text: 'Branch / Location' },
    { n: 3, kind: 'label', text: 'Customer' },
    { n: 4, kind: 'label', text: 'Proforma Date' },
    { n: 5, kind: 'label', text: 'Items' },
    { n: 6, kind: 'label', text: 'Valid Until' },
    { n: 7, kind: 'label', text: 'Expected Ship Date' },
    { n: 8, kind: 'label', text: 'Prepared By' },
    { n: 9, kind: 'label', text: 'Payment Terms' },
], { viewportH: 1200, scrollToTop: true });

await shot('cpf-lines', [
    { n: 10, kind: 'sel', sel: 'input[placeholder*="Search product"]' },
    { n: 11, kind: 'card', text: 'Line Items' },
]);

await shot('cpf-terms', [
    { n: 12, kind: 'card', text: 'Proforma Discount' },
    { n: 13, kind: 'card', text: 'Order Tax' },
    { n: 14, kind: 'card', text: 'Terms' },
]);

await shot('cpf-summary', [
    { n: 15, kind: 'card', text: 'Financial Summary' },
    { n: 16, kind: 'footer' },
], { viewportH: 1200 });

// ═══════════════════ 7 · QUOTATIONS ═════════════════════════════════════
console.log('\n=== q — Quotations ===');
await page.goto(`${BASE}/pos.quotations`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() => document.body.innerText.includes('Quotation'), { timeout: 30000 }).catch(() => {});
await waitRows(); await waitFilters(); await hideFooter(); await sleep(1200);

await shot('q-list', listFieldsNoTab('Quotations', 'New Quotation'), { viewportH: 1300, scrollToTop: true });
await openRowMenu();
await shot('q-actions', [{ n: 8, kind: 'menupanel' }]);
await page.keyboard.press('Escape'); await sleep(400);

// ═══════════════════ 8 · CREATE QUOTATION ═══════════════════════════════
console.log('\n=== cq — Create Quotation ===');
await page.goto(`${BASE}/pos.quotations.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm();
await sleep(1500); await hideFooter();

await shot('cq-meta', [
    { n: 1, kind: 'label', text: 'Quote Number' },
    { n: 2, kind: 'label', text: 'Branch' },
    { n: 3, kind: 'label', text: 'Customer' },
    { n: 4, kind: 'label', text: 'Quote Date' },
    { n: 5, kind: 'label', text: 'Valid Until' },
    { n: 6, kind: 'label', text: 'Prepared By' },
    { n: 7, kind: 'label', text: 'Items' },
], { scrollToTop: true });

await shot('cq-lines', [
    { n: 8, kind: 'sel', sel: 'input[placeholder*="Search product"]' },
    { n: 9, kind: 'card', text: 'Line Items' },
]);

await shot('cq-terms', [
    { n: 10, kind: 'card', text: 'Quote Discount' },
    { n: 11, kind: 'card', text: 'Order Tax' },
    { n: 12, kind: 'card', text: 'Terms' },
]);

await shot('cq-summary', [
    { n: 13, kind: 'card', text: 'Financial Summary' },
    { n: 14, kind: 'footer' },
], { viewportH: 1200 });

// ═══════════════════ 9 · SALES RETURNS ══════════════════════════════════
console.log('\n=== ret — Sales Returns tab ===');
await page.goto(`${BASE}/pos.sales_returns`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows();
// ensure returns tab active
await clickTab('Sales Returns');
await sleep(1500); await waitRows(); await hideFooter(); await sleep(800);
await shot('r-list', [
    { n: 1, kind: 'h2', text: 'Sales' },
    { n: 2, kind: 'btn', text: 'New Return' },
    { n: 3, kind: 'tabstrip' },
    { n: 4, kind: 'filterstrip' },
    { n: 5, kind: 'toolbar' },
    { n: 6, kind: 'sel', sel: '.datatable-scroll' },
    { n: 7, kind: 'rowaction' },
    { n: 8, kind: 'pagination' },
], { viewportH: 1300, scrollToTop: true });

// view return — first row's inline View icon
{
    const opened = await page.evaluate(() => {
        const b = document.querySelector('tbody tr button[title="View"]');
        if (b) { b.click(); return true; }
        return false;
    });
    if (opened) {
        await page.waitForFunction(() => document.body.innerText.includes('Return Information'), { timeout: 20000 }).catch(() => {});
        await sleep(1200); await hideFooter();
        await shot('r-view', [
            { n: 9, kind: 'sel', sel: 'main h2' },
            { n: 10, kind: 'btn', text: 'Print PDF' },
            { n: 11, kind: 'card', text: 'Return Information' },
            { n: 12, kind: 'card', text: 'Original Sale' },
            { n: 13, kind: 'card', text: 'Returned Items' },
            { n: 14, kind: 'card', text: 'Financial Summary' },
            { n: 15, kind: 'card', text: 'Refund Information' },
        ], { viewportH: 1600, scrollToTop: true });
        await page.goBack({ waitUntil: 'networkidle2' }).catch(() => {});
        await sleep(1000);
    } else console.log('  ! return View button not found');
}

// create return — step 1 (invoice lookup)
console.log('\n=== ret-create — Create Sales Return ===');
await page.goto(`${BASE}/pos.sales_returns.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() => document.body.innerText.includes('Search Original Invoice'), { timeout: 30000 }).catch(() => {});
await sleep(1200); await hideFooter();
{
    // fetch a real invoice number to drive step 1 → step 2
    const inv = (await api('GET', `${BASE}/api/sales?status=COMPLETED&per_page=1&sort=-created_at`)).json?.data?.[0]?.invoice_no;
    await shot('r-search', [
        { n: 1, kind: 'text', text: 'Search Original Invoice' },
        { n: 2, kind: 'sel', sel: 'input[placeholder*="invoice number"]', up: 1 },
        { n: 3, kind: 'btn', text: 'Search' },
    ]);
    if (inv) {
        await page.type('input[placeholder*="invoice number"]', inv, { delay: 20 });
        await page.evaluate(() => {
            const b = [...document.querySelectorAll('main button')].find((e) => (e.textContent || '').trim() === 'Search' && e.offsetParent);
            if (b) b.click();
        });
        await page.waitForFunction(() => document.body.innerText.includes('Return Qty'), { timeout: 20000 }).catch(() => console.log('  ! step 2 did not render'));
        await sleep(1200); await hideFooter();
        await shot('r-meta', [
            { n: 4, kind: 'label', text: 'Invoice Number' },
            { n: 5, kind: 'label', text: 'Customer' },
            { n: 6, kind: 'label', text: 'Return Date' },
            { n: 7, kind: 'label', text: 'Reason' },
        ], { scrollToTop: true });
        // turn on the Exchange option so the Replacement Items cart renders
        await page.evaluate(() => {
            const lab = [...document.querySelectorAll('main label')].find((l) => (l.textContent || '').includes('Exchange —'));
            const box = lab && lab.querySelector('input[type=checkbox]');
            if (box && !box.checked) box.click();
        });
        await sleep(800);
        await shot('r-items', [
            { n: 8, kind: 'sel', sel: 'main table' },
            { n: 9, kind: 'card', text: 'Replacement Items' },
        ], { viewportH: 1400 });
        // back out of exchange and set a return qty so the refund section shows
        await page.evaluate(() => {
            const lab = [...document.querySelectorAll('main label')].find((l) => (l.textContent || '').includes('Exchange —'));
            const box = lab && lab.querySelector('input[type=checkbox]');
            if (box && box.checked) box.click();
            const qty = document.querySelector('main table input[type=number]');
            if (qty) {
                const setter = Object.getOwnPropertyDescriptor(window.HTMLInputElement.prototype, 'value').set;
                setter.call(qty, '1');
                qty.dispatchEvent(new Event('input', { bubbles: true }));
            }
        });
        await sleep(800);
        await shot('r-refund', [
            { n: 10, kind: 'card', text: 'Refund Method' },
            { n: 11, kind: 'card', text: 'Notes' },
            { n: 12, kind: 'card', text: 'Return Impact' },
            { n: 13, kind: 'card', text: 'Financial Summary' },
            { n: 14, kind: 'footer' },
        ], { viewportH: 1500 });
    }
}

await browser.close();
console.log('\nDONE');
