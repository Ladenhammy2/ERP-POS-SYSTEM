/**
 * docs-screenshot-purchases.mjs — numbered-field screenshots for the purchases
 * area: Purchase Orders tab (+actions, quick-view modal, delete), Create
 * Purchase Order, Receive Purchase (GRN) form, Completed Purchases tab
 * (+actions, payment modal, payment records, quick-view modal, delete),
 * Completed Purchase view page, Goods Received Notes list + GRN view.
 *
 * Badges restart per page: list shots are 1-8 chrome (header, add button,
 * tab strip, filters, toolbar, table, row actions, pagination); forms and
 * modals continue field by field.
 *
 * Usage: node scripts/docs-screenshot-purchases.mjs
 * Requires scripts/.docs-demo.json (seed-docs-demo.php).
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const BASE = 'https://localhost/pay';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const OUT_DIR = 'resources/js/modules/admin/docs/purchases';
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

// ── overlay machinery (same as docs-screenshot-sales.mjs) ───────────────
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
                        [...n.querySelectorAll('button')].some((b) => (b.textContent || '').includes('Purchase')));
                    return nav ? nav.closest('div.border-b') : null;
                }
                case 'btn': {
                    const all = [...scope.querySelectorAll('button')].filter((e) => (e.textContent || '').trim().startsWith(s.text) && e.offsetParent);
                    return s.last ? (all[all.length - 1] || null) : (all[0] || null);
                }
                case 'menupanel': {
                    const menus = [...document.querySelectorAll('main .absolute, main [class*="dropdown"], main .z-50')]
                        .filter((e) => e.offsetParent && e.querySelectorAll('button').length >= 3 && e.getBoundingClientRect().width < 320);
                    return menus[0] || null;
                }
                case 'modalpanel': {
                    const m = document.querySelector('.fixed.inset-0.z-50');
                    if (!m) return null;
                    const panel = [...m.querySelectorAll('div')].find((d) => d.offsetParent && /rounded-(xl|2xl)/.test(d.className) && d.getBoundingClientRect().width > 500);
                    return panel || null;
                }
                case 'actionrow': {
                    // bottom action-bar of a form/view page: last .border-t row with buttons
                    const rows = [...(document.querySelector('main') || document).querySelectorAll('div.border-t')]
                        .filter((d) => d.offsetParent && d.querySelectorAll('button').length >= 1 && d.getBoundingClientRect().width > 400);
                    return rows.sort((a, b) => b.getBoundingClientRect().top - a.getBoundingClientRect().top)[0] || null;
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

const openRowMenu = async (match) => {
    await page.evaluate((match) => {
        const rows = [...document.querySelectorAll('tbody tr')];
        const row = match ? rows.find((r) => (r.textContent || '').includes(match)) : rows[0];
        const b = row && row.querySelector('td:last-child button');
        if (b) { b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click(); }
    }, match);
    await sleep(600);
};

const clickRowCell = (match) => page.evaluate((match) => {
    const rows = [...document.querySelectorAll('tbody tr')];
    const row = match ? rows.find((r) => (r.textContent || '').includes(match)) : rows[0];
    const cell = row && row.querySelector('td:nth-child(2)');
    if (!cell) return false;
    cell.click();
    return true;
}, match);

const hideFooter = () => page.evaluate(() => { const f = document.querySelector('footer'); if (f) f.style.display = 'none'; });

const waitForm = () => page.waitForFunction(
    () => document.querySelectorAll('main label').length > 5,
    { timeout: 45000 },
).catch(() => console.log('  ! form did not mount'));

// pick a row-menu item inside the floating dropdown
const menuItem = (text) => clickText('main .absolute button, main [class*="dropdown"] button, .fixed button', text);

// ═══════════════════ SEEDING ════════════════════════════════════════════
console.log('\n=== seeding demo records ===');
const today = new Date().toISOString().slice(0, 10);
const nextMonth = new Date(Date.now() + 30 * 86400e3).toISOString().slice(0, 10);
const supplierId = M.supplier_ids[0];
const P = Object.values(M.products);
const prodA = P.find((p) => p.name && p.name.includes('Amoxicillin')) || P[0];
const prodB = P.find((p) => p.name && p.name.includes('Paracetamol')) || P[1];
console.log('  supplier:', supplierId, '| products:', prodA?.name, '/', prodB?.name);

// an ORDERED purchase order — powers the Receive row action + receive picker
{
    const ordered = await api('GET', `${BASE}/api/purchase-orders?status=ORDERED,PENDING&per_page=1`);
    const total = ordered.json?.meta?.total ?? ordered.json?.total ?? ordered.json?.data?.length ?? 0;
    if (total === 0 && supplierId && prodA) {
        const r = await api('POST', `${BASE}/api/purchase-orders`, {
            supplier_id: supplierId,
            order_date: today,
            expected_date: nextMonth,
            status: 'ORDERED',
            notes: 'Quarterly restock order for fast-moving antibiotics and analgesics.',
            invoice_discount_type: 'PERCENTAGE',
            invoice_discount_value: 5,
            shipping_charges: 25,
            shipping_status: 'PENDING',
            client_request_id: 'docs-po-' + Date.now(),
            items: [
                { product_id: prodA.id, ordered_qty: 60, unit_cost: prodA.cost || 8, discount_type: 'NONE', discount_value: 0 },
                { product_id: prodB.id, ordered_qty: 120, unit_cost: prodB.cost || 2.5, discount_type: 'NONE', discount_value: 0 },
            ],
        });
        console.log('  seeded ORDERED PO:', r.status, r.json?.message || JSON.stringify(r.json?.errors || r.json || '').slice(0, 200));
    } else console.log('  ordered/pending PO already present:', total);
}
// find the receivable PO id for the receive form (PARTIALLY_RECEIVED preferred)
let receivePO = null;
{
    const pr = await api('GET', `${BASE}/api/purchase-orders?status=PARTIALLY_RECEIVED&per_page=1`);
    receivePO = pr.json?.data?.[0] || null;
    if (!receivePO) {
        const or = await api('GET', `${BASE}/api/purchase-orders?status=ORDERED&per_page=1&sort=-created_at`);
        receivePO = or.json?.data?.[0] || null;
    }
    console.log('  receive target:', receivePO?.po_number, receivePO?.status);
}
// a partially-paid or unpaid completed PO for the payment modal — the
// payment_status filter key exists but isn't a query param, so filter rows
// client-side from the completed set.
let payPO = null, paidPO = null;
{
    const all = await api('GET', `${BASE}/api/purchase-orders?status=FULLY_RECEIVED,PARTIALLY_RECEIVED&per_page=50&sort=-created_at`);
    const rows = all.json?.data || [];
    payPO = rows.find((r) => r.payment_status === 'PARTIALLY_PAID')
        || rows.find((r) => r.payment_status === 'UNPAID')
        || rows.find((r) => parseFloat(r.balance_due || 0) > 0)
        || null;
    paidPO = rows.find((r) => parseFloat(r.total_paid || 0) > 0) || null;
    console.log('  payment target:', payPO?.po_number, payPO?.payment_status, '| paid target:', paidPO?.po_number);
}

// ═══════════════════ 1 · PURCHASE ORDERS TAB ════════════════════════════
console.log('\n=== po — Purchase Orders tab ===');
await page.goto(`${BASE}/pos.purchases`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() => document.body.innerText.includes('Purchases'), { timeout: 30000 }).catch(() => {});
await waitRows(); await waitFilters(); await hideFooter(); await sleep(2000);

await shot('po-list', [
    { n: 1, kind: 'h2', text: 'Purchases' },
    { n: 2, kind: 'btn', text: 'Create Purchase Order' },
    { n: 3, kind: 'tabstrip' },
    { n: 4, kind: 'filterstrip' },
    { n: 5, kind: 'toolbar' },
    { n: 6, kind: 'sel', sel: '.datatable-scroll' },
    { n: 7, kind: 'rowaction' },
    { n: 8, kind: 'pagination' },
], { viewportH: 1300, scrollToTop: true });

// row actions — the ORDERED row shows the fullest menu (View/Edit/Receive/Delete)
{
    await page.evaluate(() => {
        const rows = [...document.querySelectorAll('tbody tr')];
        const row = rows.find((r) => /Ordered/.test(r.textContent || '') && !/Received/.test(r.textContent || ''))
            || rows.find((r) => /Partially Received/.test(r.textContent || ''))
            || rows[0];
        const b = row && row.querySelector('td:last-child button');
        if (b) { b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click(); }
    });
    await sleep(600);
    await shot('po-actions', [{ n: 9, kind: 'menupanel' }]);
    await page.keyboard.press('Escape'); await sleep(400);
}

// row-click quick view — PurchaseOrderViewModal (waits for the loaded body,
// not just the frame)
if (await clickRowCell()) {
    await page.waitForFunction(() => {
        const m = document.querySelector('.fixed.inset-0.z-50');
        return m !== null && (m.innerText || '').includes('Grand Total');
    }, { timeout: 20000 }).catch(() => console.log('  ! quick view modal did not load'));
    await sleep(800);
    await shot('po-view-modal', [{ n: 10, kind: 'modalpanel' }], { viewportH: 1100 });
    await closeModal();
}

// delete confirmation (open on the ORDERED row — cancel afterwards)
await page.evaluate(() => {
    const rows = [...document.querySelectorAll('tbody tr')];
    const row = rows.find((r) => /Ordered/.test(r.textContent || '') && !/Received/.test(r.textContent || '')) || rows[0];
    const b = row && row.querySelector('td:last-child button');
    if (b) { b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click(); }
});
await sleep(600);
if (await menuItem('Delete')) {
    await sleep(700);
    await shot('po-delete', [
        { n: 11, kind: 'msg', text: 'Are you sure', within: MODAL },
        { n: 12, kind: 'footer', within: MODAL },
    ]);
    await closeModal();
}

// ══════════════ 2 · VIEW PURCHASE ORDER PAGE (via View action) ══════════
console.log('\n=== po-view — Purchase Order detail page ===');
await page.evaluate(() => {
    const rows = [...document.querySelectorAll('tbody tr')];
    const row = rows.find((r) => /Partially Received|Ordered/.test(r.textContent || '') && !/Fully/.test(r.textContent || '')) || rows[0];
    const b = row && row.querySelector('td:last-child button');
    if (b) { b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click(); }
});
await sleep(600);
if (await menuItem('View')) {
    await page.waitForFunction(() => document.body.innerText.includes('Purchase Order —'), { timeout: 20000 }).catch(() => {});
    await sleep(1200); await hideFooter();
    await shot('po-view', [
        { n: 1, kind: 'sel', sel: 'main h2' },
        { n: 2, kind: 'card', text: 'PO Number' },
        { n: 3, kind: 'card', text: 'Line Items' },
        { n: 4, kind: 'card', text: 'Financial Summary' },
        { n: 5, kind: 'actionrow' },
    ], { viewportH: 1500, scrollToTop: true });
    // back to list
    await clickText('main button', 'Back to List');
    await sleep(1200); await waitRows();
} else console.log('  ! View menu item not found');

// ═══════════════════ 3 · CREATE PURCHASE ORDER ══════════════════════════
console.log('\n=== cpo — Create Purchase Order ===');
await page.goto(`${BASE}/pos.purchases.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm();
await sleep(1500); await hideFooter();

await shot('cpo-meta', [
    { n: 1, kind: 'label', text: 'PO Number' },
    { n: 2, kind: 'label', text: 'Branch / Location' },
    { n: 3, kind: 'label', text: 'Supplier' },
    { n: 4, kind: 'label', text: 'Order Date' },
    { n: 5, kind: 'label', text: 'Expected Delivery' },
], { scrollToTop: true });

// pick a product so the line-items grid has a real row
{
    // purchases cart rows are inline inputs (no "Click to edit" modal cells)
    const cartRows = () => page.evaluate(() =>
        [...document.querySelectorAll('main tbody tr')].filter((r) => r.querySelector('input, select')).length);
    const inp = await page.$('main input[placeholder*="Search product"]');
    if (inp && prodA) {
        for (let attempt = 0; attempt < 2 && (await cartRows()) === 0; attempt++) {
            await inp.click({ clickCount: 3 }); // clear any leftover query
            await page.keyboard.press('Backspace');
            await inp.type(prodA.name.slice(0, 8), { delay: 40 });
            // wait until the result dropdown actually renders buttons
            const ddReady = await page.waitForFunction(() =>
                [...document.querySelectorAll('main div[class*="z-30"] button')]
                    .some((b) => b.offsetParent && !b.disabled),
                { timeout: 12000 }).then(() => true).catch(() => false);
            let clicked = false;
            if (ddReady) {
                clicked = await page.evaluate(() => {
                    const btn = [...document.querySelectorAll('main div[class*="z-30"] button, main div[class*="z-40"] button')]
                        .find((b) => !b.disabled && b.offsetParent);
                    if (btn) { btn.click(); return true; }
                    return false;
                });
            }
            if (!clicked) {
                await page.keyboard.press('ArrowDown');
                await sleep(250);
                await page.keyboard.press('Enter');
                await sleep(600);
            }
            await sleep(500);
            console.log(`  cart pick attempt ${attempt + 1}:`, clicked || (await cartRows()) > 0);
        }
        await page.keyboard.press('Escape');
    }
}

await shot('cpo-lines', [
    { n: 6, kind: 'sel', sel: 'input[placeholder*="Search product"]' },
    { n: 7, kind: 'card', text: 'Line Items' },
]);

await shot('cpo-terms', [
    { n: 8, kind: 'card', text: 'Invoice Discount' },
    { n: 9, kind: 'card', text: 'Order Tax' },
], { scrollSel: 'legend' });

await shot('cpo-shipping', [
    { n: 10, kind: 'label', text: 'Shipping Address' },
    { n: 11, kind: 'label', text: 'Shipping Charges' },
    { n: 12, kind: 'label', text: 'Shipping Status' },
    { n: 13, kind: 'label', text: 'Delivered To' },
    { n: 14, kind: 'label', text: 'Delivery Person' },
    { n: 15, kind: 'label', text: 'Shipping Document' },
]);

await shot('cpo-tail', [
    { n: 16, kind: 'card', text: 'Notes & Payment Terms' },
    { n: 17, kind: 'card', text: 'Order Financial Summary' },
    { n: 18, kind: 'footer' },
], { viewportH: 1400 });

// ═══════════════════ 4 · RECEIVE PURCHASE (GRN form) ════════════════════
console.log('\n=== rc — Receive Purchase form ===');
await page.goto(`${BASE}/pos.purchases.receive`, { waitUntil: 'networkidle2', timeout: 60000 });
// the GRN form needs next-grn-number + the picker list — wait for its labels
const rcMounted = await page.waitForFunction(() =>
    document.querySelectorAll('main label').length >= 5
    && (document.querySelector('main')?.innerText || '').includes('PO Reference'),
    { timeout: 60000 }).then(() => true).catch(() => false);
if (!rcMounted) {
    const dbg = await page.evaluate(() => (document.querySelector('main')?.innerText || document.body.innerText || '').slice(0, 300));
    console.log('  ! receive form did not mount — page shows:', JSON.stringify(dbg));
}
await sleep(1500); await hideFooter();

await shot('rc-picker', [
    { n: 1, kind: 'label', text: 'Supplier' },
    { n: 2, kind: 'label', text: 'PO Reference' },
    { n: 3, kind: 'label', text: 'Branch / Location' },
    { n: 4, kind: 'label', text: 'Delivery Note / Invoice #' },
    { n: 5, kind: 'label', text: 'Received Date' },
], { scrollToTop: true });

// load the receivable PO via the PO Reference async select
if (receivePO) {
    const inp = await page.$('main input[placeholder*="Search purchase order"]');
    if (inp) {
        await inp.click();
        await inp.type(receivePO.po_number, { delay: 35 });
        await sleep(2000);
        const picked = await page.evaluate((po) => {
            const btn = [...document.querySelectorAll('main div[class*="z-40"] button, main .z-40 button')]
                .find((b) => (b.textContent || '').includes(po) && b.offsetParent);
            if (btn) { btn.click(); return true; }
            // fallback: any visible dropdown button
            const any = [...document.querySelectorAll('main div[class*="z-40"] button')].find((b) => b.offsetParent && !b.disabled);
            if (any) { any.click(); return 'fallback'; }
            return false;
        }, receivePO.po_number);
        console.log('  po pick:', picked);
        if (picked) {
            await page.waitForFunction(() => document.body.innerText.includes('Step 2: Receiving Grid'), { timeout: 20000 }).catch(() => {});
            await sleep(1500);
        }
    }
}

await shot('rc-grid', [
    { n: 6, kind: 'text', text: 'Step 2: Receiving Grid' },
    { n: 7, kind: 'sel', sel: 'main tbody tr input[placeholder="0"]' },
    { n: 8, kind: 'sel', sel: 'main tbody tr input[placeholder="B-XXX"], main tbody tr input[placeholder="N/A"]' },
    { n: 9, kind: 'sel', sel: 'main tbody tr td:last-child button' },
]);

await shot('rc-terms', [
    { n: 10, kind: 'card', text: 'Invoice Discount (from PO)' },
    { n: 11, kind: 'card', text: 'Order Tax (from PO)' },
    { n: 12, kind: 'card', text: 'Shipping Details (from PO)' },
], { viewportH: 1400 });

await shot('rc-notes', [
    { n: 13, kind: 'card', text: 'Notes' },
    { n: 14, kind: 'card', text: 'Payment Collection' },
]);

// toggle "Collect payment now" so the payment fields render
{
    const toggled = await page.evaluate(() => {
        const box = [...document.querySelectorAll('main input[type=checkbox]')]
            .find((c) => (c.closest('label')?.textContent || '').includes('Collect payment'));
        if (!box) return false;
        box.scrollIntoView({ block: 'center', behavior: 'instant' });
        box.click();
        return true;
    });
    console.log('  payment toggle:', toggled);
    await sleep(700);
    if (toggled) {
        await shot('rc-pay', [
            { n: 15, kind: 'label', text: 'Method' },
            { n: 16, kind: 'label', text: 'Amount' },
            { n: 17, kind: 'label', text: 'Reference No' },
            { n: 18, kind: 'label', text: 'Payment Date' },
            { n: 19, kind: 'label', text: 'Payment Notes' },
        ]);
    }
}

await shot('rc-summary', [
    { n: 20, kind: 'card', text: 'Receiving & Payment Summary' },
    { n: 21, kind: 'footer' },
], { viewportH: 1500 });

// ═══════════════════ 5 · COMPLETED PURCHASES TAB ════════════════════════
console.log('\n=== cp — Completed Purchases tab ===');
await page.goto(`${BASE}/pos.purchases`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows();
if (await clickTab('Completed Purchases')) {
    await sleep(1500); await waitRows(); await hideFooter(); await sleep(800);

    await shot('cp-list', [
        { n: 1, kind: 'h2', text: 'Purchases' },
        { n: 2, kind: 'tabstrip' },
        { n: 3, kind: 'filterstrip' },
        { n: 4, kind: 'toolbar' },
        { n: 5, kind: 'sel', sel: '.datatable-scroll' },
        { n: 6, kind: 'rowaction' },
        { n: 7, kind: 'pagination' },
    ], { viewportH: 1300, scrollToTop: true });

    // actions menu — partially-paid row shows View/View Payment/Payment/Delete
    await openRowMenu(payPO?.po_number);
    await shot('cp-actions', [{ n: 8, kind: 'menupanel' }]);
    await page.keyboard.press('Escape'); await sleep(400);

    // payment modal on the partially-paid/unpaid row
    if (payPO) {
        await openRowMenu(payPO.po_number);
        if (await menuItem('Payment')) {
            await sleep(1500); // modal animates in — wait before measuring rings
            await shot('cp-payment', [
                { n: 9, kind: 'label', text: 'Payment Date', within: MODAL },
                { n: 10, kind: 'label', text: 'Amount', within: MODAL },
                { n: 11, kind: 'label', text: 'Payment Method', within: MODAL },
                { n: 12, kind: 'label', text: 'Payment Account', within: MODAL },
                { n: 13, kind: 'label', text: 'Reference No', within: MODAL },
                { n: 14, kind: 'label', text: 'Notes', within: MODAL },
                { n: 15, kind: 'footer', within: MODAL },
            ], { viewportH: 1100 });
            await closeModal();
        } else console.log('  ! Payment menu item not found');
        await page.keyboard.press('Escape'); await sleep(400);
    }

    // payment records modal on a paid row
    {
        const target = paidPO?.po_number || payPO?.po_number;
        await openRowMenu(target);
        if (await menuItem('View Payment')) {
            await page.waitForFunction(() => {
                const m = document.querySelector('.fixed.inset-0.z-50');
                return m !== null && !(m.innerText || '').includes('Loading') && m.querySelector('tbody tr') !== null;
            }, { timeout: 20000 }).catch(() => console.log('  ! payment records did not load'));
            await sleep(500);
            await shot('cp-payments', [
                { n: 16, kind: 'card', text: 'Payment Records', within: MODAL },
            ], { viewportH: 1100 });
            await closeModal();
        } else console.log('  ! View Payment menu item not found');
        await page.keyboard.press('Escape'); await sleep(400);
    }

    // row-click quick view — CompletedPurchaseViewModal
    if (await clickRowCell()) {
        await page.waitForFunction(() => {
            const m = document.querySelector('.fixed.inset-0.z-50');
            return m !== null && (m.innerText || '').includes('Received');
        }, { timeout: 20000 }).catch(() => console.log('  ! completed quick view did not load'));
        await sleep(800);
        await shot('cp-view-modal', [{ n: 17, kind: 'modalpanel' }], { viewportH: 1100 });
        await closeModal();
    }

    // delete confirmation
    await openRowMenu();
    if (await menuItem('Delete')) {
        await sleep(700);
        await shot('cp-delete', [
            { n: 18, kind: 'msg', text: 'Are you sure', within: MODAL },
            { n: 19, kind: 'footer', within: MODAL },
        ]);
        await closeModal();
    }
} else console.log('  ! Completed Purchases tab not found');

// ══════════════ 6 · VIEW COMPLETED PURCHASE PAGE (View action) ══════════
console.log('\n=== cv — Completed Purchase detail page ===');
{
    // still on completed tab? if not, reopen it
    const onCompleted = await page.evaluate(() =>
        [...document.querySelectorAll('main div.border-b nav button')].some((b) => (b.textContent || '').includes('Completed Purchases') && b.className.includes('border-indigo')));
    if (!onCompleted) {
        await clickTab('Completed Purchases');
        await sleep(1200); await waitRows();
    }
    await openRowMenu(paidPO?.po_number);
    if (await menuItem('View')) {
        await page.waitForFunction(() => document.body.innerText.includes('Completed Purchase —'), { timeout: 20000 }).catch(() => {});
        await sleep(1200); await hideFooter();
        await shot('cv-page', [
            { n: 1, kind: 'sel', sel: 'main h2' },
            { n: 2, kind: 'card', text: 'Received Items' },
            { n: 3, kind: 'card', text: 'GRN History' },
            { n: 4, kind: 'card', text: 'Received Financial Summary' },
            { n: 5, kind: 'actionrow' },
        ], { viewportH: 1600, scrollToTop: true });
        await clickText('main button', 'Back to List');
        await sleep(1000);
    } else console.log('  ! View menu item not found (completed)');
}

// ═══════════════════ 7 · GOODS RECEIVED NOTES ═══════════════════════════
console.log('\n=== grn — Goods Received Notes ===');
await page.goto(`${BASE}/pos.grns`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() => document.body.innerText.includes('Goods Received Notes'), { timeout: 30000 }).catch(() => {});
await waitRows(); await waitFilters(); await hideFooter(); await sleep(1200);

await shot('grn-list', [
    { n: 1, kind: 'h2', text: 'Goods Received Notes' },
    { n: 2, kind: 'filterstrip' },
    { n: 3, kind: 'toolbar' },
    { n: 4, kind: 'sel', sel: '.datatable-scroll' },
    { n: 5, kind: 'rowaction' },
    { n: 6, kind: 'pagination' },
], { viewportH: 1300, scrollToTop: true });

// view GRN — row action 'View' navigates to pos.grns.view
await openRowMenu();
if (await menuItem('View')) {
    await page.waitForFunction(() => document.body.innerText.includes('GRN —'), { timeout: 20000 }).catch(() => {});
    await sleep(1200); await hideFooter();
    await shot('grn-view', [
        { n: 7, kind: 'sel', sel: 'main h2' },
        { n: 8, kind: 'card', text: 'GRN Number' },
        { n: 9, kind: 'card', text: 'Received Items' },
        { n: 10, kind: 'card', text: 'Financial Summary' },
        { n: 11, kind: 'card', text: 'Linked Payments' },
    ], { viewportH: 1500, scrollToTop: true });
} else console.log('  ! GRN View menu item not found');

console.log('\nDone — files in', OUT_DIR);
await browser.close();
