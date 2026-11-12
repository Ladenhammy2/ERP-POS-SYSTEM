/**
 * docs-screenshot-ops.mjs — numbered-field screenshots for the operations
 * area: Stock Transfers (list, actions, receive/cancel/delete modals, view,
 * create form), Stock Adjustments (list, actions, quick view, post/delete
 * confirms, view page, create form), Expenses (KPIs, list, actions, payment
 * modals, cancel/reject modals, create form, view page, categories tab),
 * Suppliers (list, delete, create form, import tab + preview results),
 * Customers (same shape), Recycle Bin (KPIs, type tabs, restore/delete).
 *
 * Badges restart per page: list shots are 1-8 chrome (header, add button,
 * tabs/filters, toolbar, table, row actions, totals, pagination); forms
 * and modals continue field by field.
 *
 * Usage: node scripts/docs-screenshot-ops.mjs
 * Requires scripts/.docs-demo.json (seed-docs-demo.php).
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const BASE = 'https://localhost/pay';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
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
page.on('pageerror', (e) => console.log('  [pageerror]', String(e).slice(0, 140)));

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

// ── overlay machinery ───────────────────────────────────────────────────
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
                        s.match
                            ? [...n.querySelectorAll('button')].some((b) => (b.textContent || '').includes(s.match))
                            : n.querySelectorAll('button').length >= 2);
                    return nav ? nav.closest('div.border-b') : null;
                }
                case 'typetabs': {
                    // recycle-bin button grid — the wrap div whose DIRECT
                    // children are the type buttons (the page wrapper would
                    // also match a descendant count)
                    const wraps = [...(document.querySelector('main') || document).querySelectorAll('div')]
                        .filter((d) => d.offsetParent && d.querySelectorAll(':scope > button').length >= 8);
                    return wraps.sort((a, b) => a.getBoundingClientRect().top - b.getBoundingClientRect().top)[0] || null;
                }
                case 'btn': {
                    const all = [...scope.querySelectorAll('button')].filter((e) => (e.textContent || '').trim().startsWith(s.text) && e.offsetParent);
                    return s.last ? (all[all.length - 1] || null) : (all[0] || null);
                }
                case 'menupanel': {
                    const menus = [...document.querySelectorAll('main .absolute, main [class*="dropdown"], main .z-50')]
                        .filter((e) => e.offsetParent && e.querySelectorAll('button').length >= (s.min || 3) && e.getBoundingClientRect().width < 320);
                    return menus[0] || null;
                }
                case 'modalpanel': {
                    const m = document.querySelector('.fixed.inset-0.z-50');
                    if (!m) return null;
                    const panel = [...m.querySelectorAll('div')].find((d) => d.offsetParent && /rounded-(xl|2xl)/.test(d.className) && d.getBoundingClientRect().width > 400);
                    return panel || null;
                }
                case 'actionrow': {
                    const rows = [...(document.querySelector('main') || document).querySelectorAll('div.border-t')]
                        .filter((d) => d.offsetParent && d.querySelectorAll('button').length >= 1 && d.getBoundingClientRect().width > 400);
                    return rows.sort((a, b) => b.getBoundingClientRect().top - a.getBoundingClientRect().top)[0] || null;
                }
                case 'kpi': {
                    // KPI card containing label text — smallest ancestor with the big number
                    const t = [...(document.querySelector('main') || scope).querySelectorAll('p, span, div')]
                        .filter((e) => e.children.length <= 3 && (e.textContent || '').trim() === s.text)
                        .sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0];
                    if (!t) return null;
                    let node = t;
                    for (let i = 0; i < 6 && node; i++) {
                        const r = node.getBoundingClientRect();
                        if (r.width > 140 && r.width < 400 && r.height > 60) return node;
                        node = node.parentElement;
                    }
                    return t.parentElement;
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

const shot = async (dir, file, fields, opts = {}) => {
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
    fs.mkdirSync(`${dir}`, { recursive: true });
    await page.screenshot({
        path: path.join(dir, `${file}.png`),
        clip: { x: Math.max(0, rect.x - pad), y: Math.max(0, rect.y - pad), width: clipW, height: clipH },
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

const clickTypeTab = (label) => page.evaluate((label) => {
    const btn = [...document.querySelectorAll('main button')].find((b) =>
        b.offsetParent && (b.textContent || '').trim().startsWith(label) && b.querySelector('svg'));
    if (btn) { btn.click(); return true; }
    return false;
}, label);

const MODAL = '.fixed.inset-0.z-50';
const closeModal = async () => {
    await page.evaluate(() => {
        const m = document.querySelector('.fixed.inset-0.z-50');
        if (!m) return;
        const x = m.querySelector('button[aria-label="Close"]') ||
            [...m.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Cancel') ||
            [...m.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Close');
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

const hideFooter = () => page.evaluate(() => { const f = document.querySelector('footer'); if (f) f.style.display = 'none'; });

const waitForm = (marker) => page.waitForFunction(
    (marker) => {
        const t = document.querySelector('main')?.innerText || '';
        if (t.includes('Loading')) return false;
        return marker ? t.includes(marker) : document.querySelectorAll('main label').length > 2;
    },
    { timeout: 45000 }, marker,
).catch(() => console.log('  ! form did not mount'));

const menuItem = (text) => clickText('main .absolute button, main [class*="dropdown"] button, .fixed button', text);

// CartTable product pick — type term, wait for dropdown, click first result
const pickCartProduct = async (term) => {
    const inputSel = 'main input[placeholder*="Search product"], main input[placeholder*="product"]';
    const input = await page.$(inputSel);
    if (!input) return false;
    await input.click({ clickCount: 3 });
    await input.type(term, { delay: 20 });
    const ok = await page.waitForFunction(() =>
        document.querySelectorAll('main div.absolute button').length > 0,
        { timeout: 12000 }).then(() => true).catch(() => false);
    if (!ok) return false;
    const picked = await page.evaluate(() => {
        const b = [...document.querySelectorAll('main div.absolute button')].find((x) => x.offsetParent);
        if (!b) return false;
        b.click();
        return true;
    });
    await sleep(600);
    return picked;
};

const cartHasRow = () => page.evaluate(() =>
    [...document.querySelectorAll('main table tbody tr')].some((tr) => tr.querySelector('input, select')));

// AsyncSelect pick — focus() opens the dropdown (onClick alone doesn't fire
// React's onFocus in headless), wait for items, click preferred/first option
const pickAsync = async (placeholderSubstr, preferText) => {
    const found = await page.evaluate((ph) => {
        const i = [...document.querySelectorAll('main input')].find((x) => (x.placeholder || '').includes(ph));
        if (i) { i.scrollIntoView({ block: 'center', behavior: 'instant' }); i.focus(); return true; }
        return false;
    }, placeholderSubstr);
    if (!found) { console.log(`  ! async pick "${placeholderSubstr}": input missing`); return false; }
    const ok = await page.waitForFunction(() =>
        [...document.querySelectorAll('div.absolute, div.fixed')].some((d) => d.offsetParent && d.querySelectorAll('button').length > 0),
        { timeout: 12000 }).then(() => true).catch(() => false);
    if (!ok) { console.log(`  ! async pick "${placeholderSubstr}": no dropdown`); return false; }
    await sleep(300);
    const picked = await page.evaluate((prefer) => {
        const drops = [...document.querySelectorAll('div.absolute, div.fixed')].filter((d) => d.offsetParent && d.querySelectorAll('button').length > 0);
        const drop = drops[drops.length - 1];
        const btns = [...drop.querySelectorAll('button')].filter((x) => x.offsetParent);
        const b = btns.find((x) => prefer && (x.textContent || '').includes(prefer)) || btns[0];
        if (!b) return null;
        const label = (b.textContent || '').trim().slice(0, 60);
        b.click();
        return label;
    }, preferText || null);
    console.log(`  picked ${placeholderSubstr}: ${picked || 'none'}`);
    await sleep(500);
    return !!picked;
};

// Row action-menu state — DataTableActionMenu stays open after an item click
// (modal sits on top), so a second click on the row TOGGLES it shut. Always
// normalize to closed first, then open exactly once.
const menuOpen = () => page.evaluate(() =>
    [...document.querySelectorAll('main .absolute, main [class*="dropdown"], main .z-50')]
        .some((e) => e.offsetParent && e.querySelectorAll('button').length >= 2 && e.getBoundingClientRect().width < 320));

const clickRowBtn = (match) => page.evaluate((match) => {
    const rows = [...document.querySelectorAll('tbody tr')];
    const row = match ? rows.find((r) => (r.textContent || '').includes(match)) : rows[0];
    const b = row && row.querySelector('td:last-child button');
    if (b) { b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click(); return true; }
    return false;
}, match);

const closeMenus = async () => {
    for (let i = 0; i < 5; i++) {
        if (!(await menuOpen())) return;
        await page.evaluate(() => {
            const btns = [...document.querySelectorAll('tbody tr td:last-child button')].filter((b) => b.offsetParent);
            const open = btns.find((b) => b.closest('td') && b.closest('td').querySelector('.absolute, [class*="dropdown"], .z-50'));
            (open || btns[0])?.click();
        });
        await sleep(400);
    }
};

const ensureMenuOpen = async (match) => {
    if (await menuOpen()) await closeMenus();
    await clickRowBtn(match);
    await sleep(600);
    if (!(await menuOpen())) { await clickRowBtn(match); await sleep(600); }
};

// Tab strip — wait for the nav to mount, click, then wait for a content marker
const clickTabWait = async (label, marker) => {
    const nav = await page.waitForFunction((label) =>
        [...document.querySelectorAll('main div.border-b nav')].some((n) =>
            [...n.querySelectorAll('button')].some((b) => (b.textContent || '').trim().startsWith(label))),
        { timeout: 20000 }, label).then(() => true).catch(() => false);
    if (!nav) { console.log(`  ! tab "${label}" nav missing`); return false; }
    await clickTab(label);
    await sleep(800);
    if (marker) {
        await page.waitForFunction((m) => (document.querySelector('main')?.innerText || '').includes(m),
            { timeout: 20000 }, marker).catch(() => console.log(`  ! tab "${label}" marker "${marker}" missing`));
    }
    return true;
};

// ═══════════════════ SEEDING ════════════════════════════════════════════
console.log('\n=== seeding demo records ===');
const today = new Date().toISOString().slice(0, 10);
const P = Object.values(M.products);
const prodA = P.find((p) => p.name && p.name.includes('Paracetamol')) || P[0];
const prodB = P.find((p) => p.name && p.name.includes('Amoxicillin')) || P[1];
const prodC = P.find((p) => p.name && p.name.includes('Cough')) || P[2];
console.log('  products:', prodA?.name, '/', prodB?.name, '/', prodC?.name);

// 1) Branches — needed for transfers. api/branches/search includes a virtual
// HQ row with id=0 (company-level stock); the destination must be a REAL
// branch (id > 0), otherwise source == destination and the POST 422s.
let branchId = null;
{
    let list = (await api('GET', `${BASE}/api/branches`)).json?.data || [];
    if (!list.length) {
        const b1 = await api('POST', `${BASE}/api/branches`, { name: 'Wau Branch', code: 'WAU', city: 'Wau', country: 'South Sudan', phone: '+211 900 000 011', is_active: true });
        const b2 = await api('POST', `${BASE}/api/branches`, { name: 'Bentiu Branch', code: 'BTU', city: 'Bentiu', country: 'South Sudan', is_active: true });
        console.log('  branches created:', b1.status, b2.status);
        list = (await api('GET', `${BASE}/api/branches`)).json?.data || [];
    }
    branchId = list[0]?.id;
    console.log('  branches:', list.map((b) => `${b.id}:${b.name}`).join(', '), '→ dest', branchId);
}

// 2) Stock transfers — DRAFT + IN_TRANSIT (HQ=0 → branch)
const ensureTransfer = async (status, suffix) => {
    const res = await api('POST', `${BASE}/api/stock-transfers`, {
        client_request_id: `docs-st-${suffix}-${Date.now()}`,
        source_branch_id: 0,
        destination_branch_id: branchId,
        dispatch_date: today,
        carrier_name: 'Juba Freight Services',
        reference_no: `WB-${suffix}`,
        notes: status === 'DRAFT' ? 'Monthly replenishment — pending dispatch.' : 'Routine branch replenishment dispatch.',
        status,
        items: [
            { product_id: prodA.id, source_batch_id: null, quantity: status === 'DRAFT' ? 40 : 25, unit_cost: prodA.cost, batch_number: null, mfg_date: null, expiry_date: null },
            { product_id: prodB.id, source_batch_id: null, quantity: status === 'DRAFT' ? 20 : 15, unit_cost: prodB.cost, batch_number: null, mfg_date: null, expiry_date: null },
        ],
    });
    return res.json?.data?.id || res.json?.id;
};
let draftTransferId = null, transitTransferId = null;
{
    const list = (await api('GET', `${BASE}/api/stock-transfers`)).json?.data || [];
    draftTransferId = list.find((t) => t.status === 'DRAFT')?.id;
    transitTransferId = list.find((t) => t.status === 'IN_TRANSIT')?.id;
    if (!draftTransferId) draftTransferId = await ensureTransfer('DRAFT', 'D');
    if (!transitTransferId) transitTransferId = await ensureTransfer('IN_TRANSIT', 'T');
    console.log('  transfers: draft=', draftTransferId, 'transit=', transitTransferId);
}

// 3) Stock adjustments — draft + posted
let draftAdjId = null, postedAdjId = null;
{
    const list = (await api('GET', `${BASE}/api/stock-adjustments`)).json?.data || [];
    draftAdjId = list.find((a) => a.status === 'draft')?.id;
    postedAdjId = list.find((a) => a.status === 'posted')?.id;
    if (!draftAdjId) {
        const r = await api('POST', `${BASE}/api/stock-adjustments`, {
            client_request_id: `docs-sa-d-${Date.now()}`,
            branch_id: 0, adjustment_date: today, status: 'draft',
            notes: 'Routine monthly shelf audit count — verify before posting.',
            items: [
                { product_id: prodA.id, batch_id: null, direction: 'ADD', adjusted_quantity: 5, reason: 'FOUND', notes: 'Found behind counter shelf' },
                { product_id: prodB.id, batch_id: null, direction: 'SUBTRACT', adjusted_quantity: 2, reason: 'DAMAGED', notes: 'Crushed blister packs' },
            ],
        });
        draftAdjId = r.json?.data?.id;
        console.log('  adjustment draft:', r.status, draftAdjId);
    }
    if (!postedAdjId) {
        const r = await api('POST', `${BASE}/api/stock-adjustments`, {
            client_request_id: `docs-sa-p-${Date.now()}`,
            branch_id: 0, adjustment_date: today, status: 'posted',
            notes: 'Quarterly reconciliation — posted after physical count.',
            items: [
                { product_id: prodC.id, batch_id: null, direction: 'SUBTRACT', adjusted_quantity: 3, reason: 'EXPIRED', notes: 'Expired lot written off' },
            ],
        });
        postedAdjId = r.json?.data?.id;
        console.log('  adjustment posted:', r.status, postedAdjId, r.status >= 400 ? JSON.stringify(r.json).slice(0, 200) : '');
    }
}

// 4) Expense categories + expenses (DRAFT, SUBMITTED, APPROVED+payment)
let catId = null, expDraft = null, expSubmitted = null, expApproved = null;
{
    const cats = (await api('GET', `${BASE}/api/expense-categories`)).json?.data || [];
    catId = cats[0]?.id;
    if (!catId) {
        await api('POST', `${BASE}/api/expense-categories`, { name: 'Utilities', code: 'UTIL', description: 'Electricity, water, internet', status: 'active' });
        const r2 = await api('POST', `${BASE}/api/expense-categories`, { name: 'Rent & Facilities', code: 'RENT', description: 'Premises and facilities', status: 'active' });
        const cats2 = (await api('GET', `${BASE}/api/expense-categories`)).json?.data || [];
        catId = cats2.find((c) => c.name === 'Utilities')?.id || cats2[0]?.id;
        console.log('  expense categories seeded:', catId);
    }
    const list = (await api('GET', `${BASE}/api/expenses`)).json?.data || [];
    expDraft = list.find((e) => e.status === 'DRAFT')?.id;
    expSubmitted = list.find((e) => ['SUBMITTED', 'PENDING_APPROVAL'].includes(e.status))?.id;
    expApproved = list.find((e) => e.status === 'APPROVED')?.id;
    const mk = (status, desc, payee, amount, ref) => api('POST', `${BASE}/api/expenses`, {
        client_request_id: `docs-exp-${ref}-${Date.now()}`,
        expense_date: today, category_id: catId, payee_name: payee,
        description: desc, reference_no: ref, amount, status,
        notes: 'Seeded for documentation.',
    });
    if (!expDraft) { const r = await mk('DRAFT', 'Printer paper and office stationery', 'Juba Office Mart', 45.00, 'REC-DRAFT'); expDraft = r.json?.data?.id; }
    if (!expSubmitted) { const r = await mk('SUBMITTED', 'Monthly internet subscription — head office', 'MTN South Sudan', 120.00, 'REC-SUB'); expSubmitted = r.json?.data?.id; }
    if (!expApproved) {
        const r = await mk('SUBMITTED', 'Generator fuel — weekly top-up', 'Nile Petroleum', 300.00, 'REC-APR');
        expApproved = r.json?.data?.id;
        if (expApproved) {
            await api('POST', `${BASE}/api/expenses/${expApproved}/approve`);
            await api('POST', `${BASE}/api/expenses/${expApproved}/payments`, {
                client_request_id: `docs-expp-${Date.now()}`,
                amount: 120.00, payment_method: 'CASH_UNLINKED', payment_date: today,
                reference_no: 'PV-001', notes: 'Part payment',
            });
        }
    } else {
        // ensure it has a payment so View Payments exists
        const p = await api('GET', `${BASE}/api/expenses/${expApproved}/payments`);
        if (!(p.json?.data || []).length) {
            await api('POST', `${BASE}/api/expenses/${expApproved}/payments`, {
                client_request_id: `docs-expp-${Date.now()}`,
                amount: 50.00, payment_method: 'CASH_UNLINKED', payment_date: today, reference_no: 'PV-002',
            });
        }
    }
    console.log('  expenses: draft=', expDraft, 'submitted=', expSubmitted, 'approved=', expApproved, 'cat=', catId);
}

// 5) Recycle bin — one trashed customer, supplier and stock transfer
// (expenses have no DELETE route — a trashed one is seeded via tinker if
// needed; sales types are left for manual demo data).
{
    const counts = (await api('GET', `${BASE}/api/trash/counts`)).json?.data || {};
    if (!(counts.customers || 0)) {
        const cu = await api('POST', `${BASE}/api/customers`, { name: 'Recycle Demo Customer', type: 'individual', phone: '+211 900 111 222', is_active: true });
        const id = cu.json?.data?.id || cu.json?.id;
        if (id) await api('DELETE', `${BASE}/api/customers/${id}`);
    }
    if (!(counts.suppliers || 0)) {
        const su = await api('POST', `${BASE}/api/suppliers`, { name: 'Recycle Demo Supplier', type: 'business', phone: '+211 900 333 444', is_active: true });
        const id = su.json?.data?.id || su.json?.id;
        if (id) await api('DELETE', `${BASE}/api/suppliers/${id}`);
    }
    if (!(counts.stock_transfers || 0) && branchId) {
        const tr = await api('POST', `${BASE}/api/stock-transfers`, {
            client_request_id: `docs-trash-st-${Date.now()}`, source_branch_id: 0, destination_branch_id: branchId,
            dispatch_date: today, status: 'DRAFT',
            items: [{ product_id: prodA.id, source_batch_id: null, quantity: 1, unit_cost: prodA.cost }],
        });
        const id = tr.json?.data?.id;
        if (id) await api('DELETE', `${BASE}/api/stock-transfers/${id}`);
    }
    const counts2 = (await api('GET', `${BASE}/api/trash/counts`)).json?.data || {};
    console.log('  trash counts:', JSON.stringify(counts2));
}

// ═══════════════════ 1. STOCK TRANSFERS ═════════════════════════════════
console.log('\n=== Stock Transfers ===');
const ST_DIR = 'resources/js/modules/admin/docs/stock-transfers';
await page.goto(`${BASE}/pos.stock_transfer`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows(); await waitFilters(); await hideFooter();

await shot(ST_DIR, 'st-list', [
    { n: 1, kind: 'h2', text: 'Stock Transfers' },
    { n: 2, kind: 'btn', text: 'New Transfer' },
    { n: 3, kind: 'filterstrip' },
    { n: 4, kind: 'toolbar' },
    { n: 5, kind: 'sel', sel: 'main table', up: 1 },
    { n: 6, kind: 'rowaction' },
    { n: 7, kind: 'pagination' },
]);

// actions menu on the IN_TRANSIT row (Receive Stock visible)
await ensureMenuOpen('In Transit');
await shot(ST_DIR, 'st-actions', [
    { n: 1, kind: 'menupanel' },
    { n: 2, kind: 'sel', sel: 'main table', up: 1 },
]);
// open Receive Stock modal from the menu (menu stays open under the modal)
await menuItem('Receive Stock');
await page.waitForFunction(() => (document.querySelector('.fixed.inset-0.z-50')?.innerText || '').length > 50, { timeout: 15000 }).catch(() => {});
await sleep(1000);
await shot(ST_DIR, 'st-receive', [
    { n: 1, kind: 'modalpanel' },
    { n: 2, kind: 'btn', text: 'Confirm Receipt' },
]);
await closeModal(); await closeMenus();

// Cancel modal on the same transit row
await ensureMenuOpen('In Transit');
await menuItem('Cancel');
await sleep(1200);
await shot(ST_DIR, 'st-cancel', [{ n: 1, kind: 'modalpanel' }]);
await closeModal(); await closeMenus();

// Delete confirm on the DRAFT row
await ensureMenuOpen('Draft');
await menuItem('Delete');
await sleep(1200);
await shot(ST_DIR, 'st-delete', [{ n: 1, kind: 'modalpanel' }]);
await closeModal(); await closeMenus();

// view page — IN_TRANSIT row (shows Receive Stock button)
if (transitTransferId) {
    await ensureMenuOpen('In Transit');
    await menuItem('View');
    await page.waitForFunction(() => (document.querySelector('main')?.innerText || '').includes('Transfer Summary'), { timeout: 30000 }).catch(() => {});
    await sleep(800); await hideFooter();
    await shot(ST_DIR, 'st-view', [
        { n: 1, kind: 'h2', text: 'STR' },
        { n: 2, kind: 'btn', text: 'Print Waybill' },
        { n: 3, kind: 'btn', text: 'Receive Stock' },
        { n: 4, kind: 'card', text: 'From (Source)' },
        { n: 5, kind: 'card', text: 'Transfer Details' },
        { n: 6, kind: 'card', text: 'To (Destination)' },
        { n: 7, kind: 'h3', text: 'Items (' },
        { n: 8, kind: 'card', text: 'Transfer Summary' },
        { n: 9, kind: 'card', text: 'Receipt Status' },
    ], { viewportH: 1300, scrollToTop: true });
    await page.evaluate(() => { // back to list
        const b = [...document.querySelectorAll('main button')].find((x) => x.querySelector('svg') && x.closest('div')?.querySelector('h2'));
        if (b) b.click();
    });
    await sleep(800);
}

// create form
await page.goto(`${BASE}/pos.stock_transfer.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm('Item & Batch'); await sleep(1500); await hideFooter();
// pick source (HQ) then destination — AsyncSelect opens on focus()
await pickAsync('source branch', 'Head Office');
await pickAsync('destination', 'Wau');
// product search is disabled until a source is picked
if (!(await cartHasRow())) await pickCartProduct(prodA.name.split(' ')[0]);
if (!(await cartHasRow())) await pickCartProduct(prodB.name.split(' ')[0]);
await sleep(600);
await page.evaluate(() => { // set qty for realism
    const inp = [...document.querySelectorAll('main table tbody input')].find((i) => i.type === 'number' && i.closest('tr'));
    if (inp) { const ev = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set; ev.call(inp, '40'); inp.dispatchEvent(new Event('input', { bubbles: true })); }
});
await sleep(400);
await shot(ST_DIR, 'cst-meta', [
    { n: 1, kind: 'label', text: 'Transfer Number' },
    { n: 2, kind: 'label', text: 'Transfer Date' },
    { n: 3, kind: 'label', text: 'Source Location' },
    { n: 4, kind: 'label', text: 'Destination Branch' },
]);
await shot(ST_DIR, 'cst-lines', [
    { n: 1, kind: 'sel', sel: 'main input[placeholder*="Search product"]' },
    { n: 2, kind: 'sel', sel: 'main table' },
    { n: 3, kind: 'sel', sel: 'main table tbody tr td:last-child button' },
]);
await shot(ST_DIR, 'cst-tail', [
    { n: 1, kind: 'card', text: 'Dispatch Details' },
    { n: 2, kind: 'card', text: 'Notes / Reason' },
    { n: 3, kind: 'card', text: 'Transfer Summary' },
    { n: 4, kind: 'card', text: 'Total Transfer Value' },
    { n: 5, kind: 'footer' },
], { viewportH: 1300 });

// ═══════════════════ 2. STOCK ADJUSTMENTS ═══════════════════════════════
console.log('\n=== Stock Adjustments ===');
const SA_DIR = 'resources/js/modules/admin/docs/stock-adjustments';
await page.goto(`${BASE}/pos.stock_adjustments`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows(); await waitFilters(); await hideFooter();

await shot(SA_DIR, 'sa-list', [
    { n: 1, kind: 'h2', text: 'Stock Adjustments' },
    { n: 2, kind: 'btn', text: 'Add Adjustment' },
    { n: 3, kind: 'filterstrip' },
    { n: 4, kind: 'toolbar' },
    { n: 5, kind: 'sel', sel: 'main table', up: 1 },
    { n: 6, kind: 'rowaction' },
    { n: 7, kind: 'pagination' },
]);

// actions on a draft row (shows Post Adjustment + Cancel)
await ensureMenuOpen('Draft');
await shot(SA_DIR, 'sa-actions', [
    { n: 1, kind: 'menupanel' },
    { n: 2, kind: 'sel', sel: 'main table', up: 1 },
]);

// Post Adjustment confirm
await menuItem('Post Adjustment');
await sleep(1500);
await shot(SA_DIR, 'sa-post', [{ n: 1, kind: 'modalpanel' }]);
await closeModal(); await closeMenus();

// Delete confirm
await ensureMenuOpen('Draft');
await menuItem('Delete');
await sleep(1200);
await shot(SA_DIR, 'sa-delete', [{ n: 1, kind: 'modalpanel' }]);
await closeModal(); await closeMenus();

// view page on the posted adjustment
await ensureMenuOpen('Posted');
await menuItem('View');
await page.waitForFunction(() => (document.querySelector('main')?.innerText || '').includes('Adjustment Items'), { timeout: 30000 }).catch(() => {});
await sleep(800); await hideFooter();
await shot(SA_DIR, 'sa-view', [
    { n: 1, kind: 'h2', text: 'ADJ' },
    { n: 2, kind: 'sel', sel: 'main div.flex.items-center.gap-3.flex-wrap', idx: 0 },
    { n: 3, kind: 'card', text: 'Adjustment Details' },
    { n: 4, kind: 'card', text: 'Summary' },
    { n: 5, kind: 'h3', text: 'Adjustment Items' },
], { viewportH: 1250, scrollToTop: true });

// create form — only 3 labels, wait on the items section title instead
await page.goto(`${BASE}/pos.stock_adjustment.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm('Adjustment Items'); await sleep(1000); await hideFooter();
if (!(await cartHasRow())) await pickCartProduct(prodC.name.split(' ')[0]);
if (!(await cartHasRow())) await pickCartProduct(prodA.name.split(' ')[0]);
await sleep(800);
await shot(SA_DIR, 'csa-meta', [
    { n: 1, kind: 'label', text: 'Reference #' },
    { n: 2, kind: 'label', text: 'Branch / Location' },
    { n: 3, kind: 'label', text: 'Adjustment Date' },
]);
await shot(SA_DIR, 'csa-lines', [
    { n: 1, kind: 'sel', sel: 'main input[placeholder*="Search product"]' },
    { n: 2, kind: 'sel', sel: 'main table' },
    { n: 3, kind: 'sel', sel: 'main table tbody tr td:last-child button' },
]);
await shot(SA_DIR, 'csa-tail', [
    { n: 1, kind: 'card', text: 'Audit Notes' },
    { n: 2, kind: 'card', text: 'Summary' },
    { n: 3, kind: 'footer' },
], { viewportH: 1200 });

// ═══════════════════ 3. EXPENSES ════════════════════════════════════════
console.log('\n=== Expenses ===');
const EX_DIR = 'resources/js/modules/admin/docs/expenses';
await page.goto(`${BASE}/pos.expenses`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows(); await waitFilters(); await sleep(1000); await hideFooter();

await shot(EX_DIR, 'exp-list', [
    { n: 1, kind: 'h2', text: 'Expenses' },
    { n: 2, kind: 'btn', text: 'New Expense' },
    { n: 3, kind: 'tabstrip', match: 'Categories' },
    { n: 4, kind: 'kpi', text: 'Today' },
    { n: 5, kind: 'filterstrip' },
    { n: 6, kind: 'toolbar' },
    { n: 7, kind: 'sel', sel: 'main table', up: 1 },
    { n: 8, kind: 'rowaction' },
    { n: 9, kind: 'pagination' },
]);

// actions menu on the approved+partial row (fullest menu)
await ensureMenuOpen('Partial');
await shot(EX_DIR, 'exp-actions', [
    { n: 1, kind: 'menupanel' },
    { n: 2, kind: 'sel', sel: 'main table', up: 1 },
]);

// payment modal — menu is already open on the right row
await menuItem('Add Payment');
await page.waitForFunction(() => (document.querySelector('.fixed.inset-0.z-50')?.innerText || '').includes('Record Payment'), { timeout: 20000 }).catch(() => {});
await sleep(1500);
await shot(EX_DIR, 'exp-payment', [
    { n: 1, kind: 'modalpanel' },
    { n: 2, kind: 'btn', text: 'Record Payment' },
]);
await closeModal(); await closeMenus();

// payment records modal
await ensureMenuOpen('Partial');
await menuItem('View Payments');
await page.waitForFunction(() => !((document.querySelector('.fixed.inset-0.z-50')?.innerText || '').includes('Loading payment')), { timeout: 20000 }).catch(() => {});
await sleep(1500);
await shot(EX_DIR, 'exp-payments', [{ n: 1, kind: 'modalpanel' }]);
await closeModal(); await closeMenus();

// cancel modal on the draft row
await ensureMenuOpen('Draft');
await menuItem('Cancel');
await sleep(1200);
await shot(EX_DIR, 'exp-cancel', [{ n: 1, kind: 'modalpanel' }]);
await closeModal(); await closeMenus();

// reject modal on the submitted/pending-approval row
await ensureMenuOpen('Submitted');
if (!(await menuOpen())) await ensureMenuOpen('Pending');
const hadReject = await menuItem('Reject');
await sleep(1200);
if (hadReject) {
    await shot(EX_DIR, 'exp-reject', [{ n: 1, kind: 'modalpanel' }]);
    await closeModal();
}
await closeMenus();

// create expense form
await page.goto(`${BASE}/pos.expenses.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm(); await sleep(1000); await hideFooter();
await shot(EX_DIR, 'ce-form', [
    { n: 1, kind: 'label', text: 'Expense Number' },
    { n: 2, kind: 'label', text: 'Expense Date' },
    { n: 3, kind: 'label', text: 'Category' },
    { n: 4, kind: 'label', text: 'Payee' },
    { n: 5, kind: 'label', text: 'Description' },
    { n: 6, kind: 'label', text: 'Reference No' },
]);
await shot(EX_DIR, 'ce-amount', [
    { n: 1, kind: 'card', text: 'Amount' },
    { n: 2, kind: 'card', text: 'Notes' },
    { n: 3, kind: 'btn', text: 'Create Draft Expense' },
    { n: 4, kind: 'btn', text: 'Create Expense' },
], { viewportH: 1200 });

// view expense (approved row)
await page.goto(`${BASE}/pos.expenses`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows(); await sleep(600);
await ensureMenuOpen('Partial');
if (!(await menuOpen())) await ensureMenuOpen('Approved');
await menuItem('View');
await page.waitForFunction(() => (document.querySelector('main')?.innerText || '').includes('General Information'), { timeout: 30000 }).catch(() => {});
await sleep(800); await hideFooter();
await shot(EX_DIR, 'exp-view', [
    { n: 1, kind: 'sel', sel: 'main .flex.gap-3' },
    { n: 2, kind: 'card', text: 'General Information' },
    { n: 3, kind: 'card', text: 'Description' },
    { n: 4, kind: 'card', text: 'Amount' },
    { n: 5, kind: 'card', text: 'Payment History' },
], { viewportH: 1350, scrollToTop: true });

// categories tab — wait for the strip, then for the categories table
await page.goto(`${BASE}/pos.expenses`, { waitUntil: 'networkidle2', timeout: 60000 });
await clickTabWait('Categories', 'New Category');
await waitRows(); await waitFilters(); await hideFooter();
await shot(EX_DIR, 'cats-list', [
    { n: 1, kind: 'btn', text: 'New Category' },
    { n: 2, kind: 'filterstrip' },
    { n: 3, kind: 'sel', sel: 'main table', up: 1 },
    { n: 4, kind: 'rowaction' },
]);
await clickText('main button', 'New Category');
await sleep(1200);
await shot(EX_DIR, 'cats-modal', [
    { n: 1, kind: 'modalpanel' },
]);
await closeModal();

// ═══════════════════ 4. SUPPLIERS ═══════════════════════════════════════
console.log('\n=== Suppliers ===');
const SU_DIR = 'resources/js/modules/admin/docs/suppliers';
await page.goto(`${BASE}/pos.suppliers`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows(); await waitFilters(); await hideFooter();

await shot(SU_DIR, 'sup-list', [
    { n: 1, kind: 'h2', text: 'Suppliers' },
    { n: 2, kind: 'btn', text: 'Add Supplier' },
    { n: 3, kind: 'tabstrip', match: 'Import' },
    { n: 4, kind: 'filterstrip' },
    { n: 5, kind: 'toolbar' },
    { n: 6, kind: 'sel', sel: 'main table', up: 1 },
    { n: 7, kind: 'rowaction' },
    { n: 8, kind: 'pagination' },
]);

await ensureMenuOpen();
await shot(SU_DIR, 'sup-actions', [
    { n: 1, kind: 'menupanel', min: 2 },
    { n: 2, kind: 'sel', sel: 'main table', up: 1 },
]);

await menuItem('Delete');
await sleep(1200);
await shot(SU_DIR, 'sup-delete', [{ n: 1, kind: 'modalpanel' }]);
await closeModal(); await closeMenus();

// create form — 3 sections
await page.goto(`${BASE}/pos.suppliers.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm(); await sleep(1000); await hideFooter();
await shot(SU_DIR, 'csup-info', [
    { n: 1, kind: 'label', text: 'Supplier Name' },
    { n: 2, kind: 'label', text: 'Code' },
    { n: 3, kind: 'label', text: 'Supplier Type' },
    { n: 4, kind: 'label', text: 'Contact Person' },
    { n: 5, kind: 'label', text: 'Website' },
    { n: 6, kind: 'label', text: 'Tax Number' },
    { n: 7, kind: 'label', text: 'Registration Number' },
]);
await shot(SU_DIR, 'csup-contact', [
    { n: 1, kind: 'label', text: 'Email' },
    { n: 2, kind: 'label', text: 'Phone' },
    { n: 3, kind: 'label', text: 'Address' },
    { n: 4, kind: 'label', text: 'City' },
    { n: 5, kind: 'label', text: 'State' },
    { n: 6, kind: 'label', text: 'Postal Code' },
    { n: 7, kind: 'label', text: 'Country' },
]);
await shot(SU_DIR, 'csup-fin', [
    { n: 1, kind: 'label', text: 'Opening Balance' },
    { n: 2, kind: 'label', text: 'Bank Name' },
    { n: 3, kind: 'label', text: 'Bank Account' },
    { n: 4, kind: 'label', text: 'Lead Time' },
    { n: 5, kind: 'label', text: 'Payment Terms' },
    { n: 6, kind: 'label', text: 'Notes' },
    { n: 7, kind: 'sel', sel: 'input#sup_active', up: 1 },
    { n: 8, kind: 'footer' },
], { viewportH: 1250 });

// import tab — upload fixture, preview results
await page.goto(`${BASE}/pos.suppliers`, { waitUntil: 'networkidle2', timeout: 60000 });
await clickTabWait('Import Suppliers', 'How to import');
await sleep(600); await hideFooter();
await shot(SU_DIR, 'sup-import', [
    { n: 1, kind: 'h2', text: 'Import Suppliers' },
    { n: 2, kind: 'btn', text: 'Download Template' },
    { n: 3, kind: 'card', text: 'How to import' },
    { n: 4, kind: 'lbl', text: 'Upload File' },
    { n: 5, kind: 'lbl', text: 'Skip rows with errors' },
    { n: 6, kind: 'lbl', text: 'File has a header row' },
    { n: 7, kind: 'btn', text: 'Preview' },
    { n: 8, kind: 'btn', text: 'Import Suppliers', last: true },
], { viewportH: 1100 });

// fixture CSV — valid row + error row for a realistic preview
fs.writeFileSync('scripts/.docs-import-suppliers.csv', [
    'name,code,type,contact_person,email,phone,alt_phone,website,tax_number,registration_number,address,city,state,postal_code,country,opening_balance,bank_name,bank_account,lead_time_days,payment_terms,notes,is_active',
    'Equatoria Medical Supplies,,business,Joseph Ladu,sales@equatoria-med.ss,+211 912 345 001,,https://equatoria-med.ss,TIN-2201,REG-9901,Plot 14 Hai Malakal,Juba,Central Equatoria,81111,South Sudan,0,Equity Bank,1002345001,5,Net 14,Primary pharmaceutical wholesaler,1',
    'Upper Nile Pharma Depot,,business,,,+211 912 345 002,,,,,Industrial Area,Malakal,Upper Nile,,South Sudan,150.50,,,,Net 30,,1',
    'Bad Type Row,,superstore,,,,,,,,,,Juba,,,South Sudan,0,,,,,,1',
].join('\n'));
{
    const fi = await page.$('main input[type=file]');
    if (fi) await fi.uploadFile(path.resolve('scripts/.docs-import-suppliers.csv'));
    else console.log('  ! supplier import file input missing');
}
await sleep(1000);
await clickText('main button', 'Preview');
await page.waitForFunction(() => (document.querySelector('main')?.innerText || '').includes('Preview Results'), { timeout: 30000 }).catch(() => {});
await sleep(1000); await hideFooter();
await shot(SU_DIR, 'sup-import-results', [
    { n: 1, kind: 'text', text: 'Preview Results' },
    { n: 2, kind: 'text', text: 'Errors' },
], { viewportH: 1400, scrollToTop: false });

// ═══════════════════ 5. CUSTOMERS ═══════════════════════════════════════
console.log('\n=== Customers ===');
const CU_DIR = 'resources/js/modules/admin/docs/customers';
await page.goto(`${BASE}/pos.customers`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitRows(); await waitFilters(); await hideFooter();

await shot(CU_DIR, 'cust-list', [
    { n: 1, kind: 'h2', text: 'Customers' },
    { n: 2, kind: 'btn', text: 'Add Customer' },
    { n: 3, kind: 'tabstrip', match: 'Import' },
    { n: 4, kind: 'filterstrip' },
    { n: 5, kind: 'toolbar' },
    { n: 6, kind: 'sel', sel: 'main table', up: 1 },
    { n: 7, kind: 'rowaction' },
    { n: 8, kind: 'pagination' },
]);

await ensureMenuOpen();
await shot(CU_DIR, 'cust-actions', [
    { n: 1, kind: 'menupanel', min: 2 },
    { n: 2, kind: 'sel', sel: 'main table', up: 1 },
]);

await menuItem('Delete');
await sleep(1200);
await shot(CU_DIR, 'cust-delete', [{ n: 1, kind: 'modalpanel' }]);
await closeModal(); await closeMenus();

await page.goto(`${BASE}/pos.customers.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await waitForm(); await sleep(1000); await hideFooter();
await shot(CU_DIR, 'ccust-info', [
    { n: 1, kind: 'label', text: 'Customer Name' },
    { n: 2, kind: 'label', text: 'Code' },
    { n: 3, kind: 'label', text: 'Customer Type' },
    { n: 4, kind: 'label', text: 'Tax Number' },
    { n: 5, kind: 'label', text: 'Registration Number' },
]);
await shot(CU_DIR, 'ccust-contact', [
    { n: 1, kind: 'label', text: 'Email' },
    { n: 2, kind: 'label', text: 'Phone' },
    { n: 3, kind: 'label', text: 'Address' },
    { n: 4, kind: 'label', text: 'City' },
    { n: 5, kind: 'label', text: 'State' },
    { n: 6, kind: 'label', text: 'Postal Code' },
    { n: 7, kind: 'label', text: 'Country' },
]);
await shot(CU_DIR, 'ccust-fin', [
    { n: 1, kind: 'label', text: 'Opening Balance' },
    { n: 2, kind: 'label', text: 'Credit Limit' },
    { n: 3, kind: 'label', text: 'Payment Terms' },
    { n: 4, kind: 'label', text: 'Notes' },
    { n: 5, kind: 'sel', sel: 'input#cust_active', up: 1 },
    { n: 6, kind: 'footer' },
], { viewportH: 1250 });

await page.goto(`${BASE}/pos.customers`, { waitUntil: 'networkidle2', timeout: 60000 });
await clickTabWait('Import Customers', 'How to import');
await sleep(600); await hideFooter();
await shot(CU_DIR, 'cust-import', [
    { n: 1, kind: 'h2', text: 'Import Customers' },
    { n: 2, kind: 'btn', text: 'Download Template' },
    { n: 3, kind: 'card', text: 'How to import' },
    { n: 4, kind: 'lbl', text: 'Upload File' },
    { n: 5, kind: 'lbl', text: 'Skip rows with errors' },
    { n: 6, kind: 'lbl', text: 'File has a header row' },
    { n: 7, kind: 'btn', text: 'Preview' },
    { n: 8, kind: 'btn', text: 'Import Customers', last: true },
], { viewportH: 1100 });

fs.writeFileSync('scripts/.docs-import-customers.csv', [
    'name,code,type,email,phone,alt_phone,tax_number,registration_number,address,city,state,postal_code,country,opening_balance,credit_limit,payment_terms,notes,is_active',
    'Bentiu Community Clinic,,business,admin@bentiu-clinic.ss,+211 913 456 001,,TIN-3302,REG-8802,Hospital Road,Bentiu,Unity,,South Sudan,0,5000,Net 30,NGO clinic partner,1',
    'Ajak Deng,,individual,,+211 913 456 002,,,,,Market Street,Wau,Western Bahr el Ghazal,,South Sudan,25.00,1000,,,1',
    'Bad Type,,dealer,,,,,,,,Juba,,,South Sudan,0,,,,1',
].join('\n'));
{
    const fi = await page.$('main input[type=file]');
    if (fi) await fi.uploadFile(path.resolve('scripts/.docs-import-customers.csv'));
    else console.log('  ! customer import file input missing');
}
await sleep(1000);
await clickText('main button', 'Preview');
await page.waitForFunction(() => (document.querySelector('main')?.innerText || '').includes('Preview Results'), { timeout: 30000 }).catch(() => {});
await sleep(1000); await hideFooter();
await shot(CU_DIR, 'cust-import-results', [
    { n: 1, kind: 'text', text: 'Preview Results' },
    { n: 2, kind: 'text', text: 'Errors' },
], { viewportH: 1400, scrollToTop: false });

// ═══════════════════ 6. RECYCLE BIN ═════════════════════════════════════
console.log('\n=== Recycle Bin ===');
const RB_DIR = 'resources/js/modules/admin/docs/recycle-bin';
await page.goto(`${BASE}/pos.trash`, { waitUntil: 'networkidle2', timeout: 60000 });
// wait for the type-tab strip to mount, then switch to Customers (seeded row)
await page.waitForFunction(() => [...document.querySelectorAll('main button')].some((b) => (b.textContent || '').trim().startsWith('Customers') && b.querySelector('svg')), { timeout: 30000 }).catch(() => console.log('  ! type tabs did not mount'));
await sleep(800);
await clickTypeTab('Customers');
await waitRows(); await sleep(800); await hideFooter();

await shot(RB_DIR, 'rb-page', [
    { n: 1, kind: 'sel', sel: 'main h1' },
    { n: 2, kind: 'kpi', text: 'Total Deleted' },
    { n: 3, kind: 'typetabs' },
    { n: 4, kind: 'toolbar' },
    { n: 5, kind: 'sel', sel: 'main table', up: 1 },
    { n: 6, kind: 'btn', text: 'Restore' },
    { n: 7, kind: 'btn', text: 'Delete' },
    { n: 8, kind: 'pagination' },
]);

// restore modal
await page.evaluate(() => {
    const b = [...document.querySelectorAll('main tbody tr td button')].find((x) => (x.textContent || '').trim().startsWith('Restore'));
    if (b) b.click();
});
await sleep(1200);
await shot(RB_DIR, 'rb-restore', [{ n: 1, kind: 'modalpanel' }]);
await closeModal();

// delete-permanently modal
await page.evaluate(() => {
    const b = [...document.querySelectorAll('main tbody tr td button')].find((x) => (x.textContent || '').trim() === 'Delete' || (x.textContent || '').trim().startsWith('Delete'));
    if (b) b.click();
});
await sleep(1200);
await shot(RB_DIR, 'rb-delete', [{ n: 1, kind: 'modalpanel' }]);
await closeModal();

// Expenses type tab — shows the Amount + Status columns (trashed via tinker)
await clickTypeTab('Expenses');
await sleep(1500);
await shot(RB_DIR, 'rb-expenses', [
    { n: 1, kind: 'typetabs' },
    { n: 2, kind: 'sel', sel: 'main table', up: 1 },
    { n: 3, kind: 'btn', text: 'Restore' },
    { n: 4, kind: 'btn', text: 'Delete' },
]);

await browser.close();
console.log('\nDone.');
