/**
 * docs-screenshot-reports.mjs — numbered-field screenshots for all 17 POS
 * Reports tabs: two shots per tab (top: title/controls/filters/KPIs/charts;
 * bottom: breakdown pills + table + pagination) plus a shell shot of the
 * 17-tab strip. Profit & Loss gets a third shot for the statement card.
 *
 * Usage: node scripts/docs-screenshot-reports.mjs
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
const DIR = path.join(ROOT, 'resources/js/modules/admin/docs/reports');
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: true,
    defaultViewport: { width: 1440, height: 1500, deviceScaleFactor: 1.5 },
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
        const main = document.querySelector('main') || document;
        const find = (s) => {
            const titleEl = () =>
                [...main.querySelectorAll('h1')].find((e) => e.offsetParent)
                || [...main.querySelectorAll('h2')].find((e) => e.offsetParent && (e.textContent || '').trim() !== 'POS Reports');
            switch (s.kind) {
                case 'sel': {
                    let el = s.idx ? main.querySelectorAll(s.sel)[s.idx] : main.querySelector(s.sel);
                    for (let i = 0; el && i < (s.up || 0); i++) el = el.parentElement;
                    return el || null;
                }
                case 'pagetitle': {
                    const h = titleEl();
                    return h ? (h.closest('div.flex') || h.parentElement) : null;
                }
                case 'shellnav': {
                    const nav = main.querySelector('div.border-b nav');
                    return nav ? nav.closest('div.border-b') : null;
                }
                case 'h2': {
                    const h = [...main.querySelectorAll('h2')].find((e) => (e.textContent || '').trim().startsWith(s.text));
                    return h ? h.parentElement : null;
                }
                case 'hdrctrl': {
                    // strict sibling check: the header row's OTHER child that
                    // holds the date-range picker / group-by select
                    const h = titleEl();
                    if (!h) return null;
                    const flexRow = h.closest('div.flex');
                    if (!flexRow) return null;
                    const sib = [...flexRow.children].find((d) => d !== h.parentElement && !d.contains(h)
                        && d.querySelector('input, select, button'));
                    return sib || null;
                }
                case 'datebar': {
                    // P&L has no heading — the top rounded card holds the date picker
                    return [...main.querySelectorAll('main > div.rounded-xl, main div.rounded-xl')]
                        .find((el) => el.offsetParent && el.querySelector('button, input') && (el.textContent || '').includes('Select date range')) || null;
                }
                case 'filterstrip': {
                    const f = [...main.querySelectorAll('button, span, div, p')]
                        .filter((e) => { const t = (e.textContent || '').trim(); return t === 'Filters' || /^Filters\d?$/.test(t); })
                        .sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0];
                    if (!f) return null;
                    let node = f;
                    for (let i = 0; i < 6 && node; i++) {
                        if (node.className && /rounded|border/.test(String(node.className)) && node.querySelector('button, input, select')) return node;
                        node = node.parentElement;
                    }
                    return f.parentElement;
                }
                case 'kpigrid': {
                    const grids = [...main.querySelectorAll('div.grid')].filter((g) =>
                        !g.querySelector('h3') && g.querySelectorAll(':scope > div[class*="rounded-xl"]').length >= 3);
                    return grids[s.idx || 0] || null;
                }
                case 'chartgrid': {
                    const grids = [...main.querySelectorAll('div.grid')].filter((g) => g.querySelector('h3'));
                    return grids[s.idx || 0] || null;
                }
                case 'card': {
                    const t = [...main.querySelectorAll('h3, h4, p, span, div')]
                        .filter((e) => e.children.length <= 4 && (e.textContent || '').trim().startsWith(s.text))
                        .sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0];
                    return t ? (t.closest('.rounded-xl') || t.parentElement) : null;
                }
                case 'subpills': {
                    // breakdown pill nav inside the card (skip the outer 17-tab strip = first match)
                    const navs = [...main.querySelectorAll('div.border-b nav')];
                    return navs[1] ? navs[1].closest('div.border-b') : null;
                }
                case 'tablecard': {
                    const tables = [...main.querySelectorAll('table')].filter((t) => t.offsetParent);
                    const t = tables[s.idx || 0];
                    return t ? (t.closest('.rounded-xl') || t.closest('div.overflow-hidden') || t.parentElement) : null;
                }
                case 'pagination': {
                    // prefer the pagination inside the FIRST table's card (the one badged by tablecard)
                    const t0 = [...main.querySelectorAll('table')].find((t) => t.offsetParent);
                    const card = t0 && (t0.closest('.rounded-xl') || t0.closest('div.overflow-hidden'));
                    if (card) {
                        const s = [...card.querySelectorAll('span')].find((e) => (e.textContent || '').trim().startsWith('Showing'));
                        if (s) return s.closest('div.flex.flex-wrap') || s.parentElement;
                    }
                    const spans = [...main.querySelectorAll('span')].filter((e) => (e.textContent || '').trim().startsWith('Showing'));
                    const s = spans[spans.length - 1];
                    return s ? (s.closest('div.flex.flex-wrap') || s.parentElement) : null;
                }
                default: return null;
            }
        };
        const out = [];
        const taken = [];
        for (const s of specs) {
            const el = find(s);
            if (!el) { out.push({ n: s.n, ok: false }); continue; }
            const r = el.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) { out.push({ n: s.n, ok: false, dbg: 'zero-size ' + el.tagName }); continue; }
            const dbg = `${el.tagName.toLowerCase()} "${(el.textContent || '').trim().slice(0, 40)}" @${Math.round(r.top)}`;
            const ring = document.createElement('div');
            ring.className = '__docring';
            ring.style.cssText = `position:fixed;left:${r.left - 5}px;top:${r.top - 5}px;width:${r.width + 10}px;height:${r.height + 10}px;border:3px solid #f43f5e;border-radius:9px;pointer-events:none;z-index:2147483640;`;
            let bx = r.left - 16, by = r.top - 16;
            while (taken.some(([x, y]) => Math.abs(x - bx) < 30 && Math.abs(y - by) < 30)) bx += 34;
            taken.push([bx, by]);
            const badge = document.createElement('div');
            badge.className = '__docnum';
            badge.style.cssText = `position:fixed;left:${bx}px;top:${by}px;width:26px;height:26px;border-radius:50%;background:#f43f5e;color:#fff;font:700 14px/26px Arial;text-align:center;box-shadow:0 0 8px rgba(244,63,94,.7);pointer-events:none;z-index:2147483647;`;
            badge.textContent = String(s.n);
            document.body.appendChild(ring);
            document.body.appendChild(badge);
            out.push({ n: s.n, ok: true, dbg });
        }
        return out;
    }, fields);
    for (const p of placed) console.log(p.ok ? `    ${p.n}: ${p.dbg}` : `  ! field ${p.n} not found${p.dbg ? ' (' + p.dbg + ')' : ''}`);
};

const shot = async (file, fields) => {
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
    fs.mkdirSync(DIR, { recursive: true });
    await page.screenshot({
        path: path.join(DIR, `${file}.png`),
        clip: { x: Math.max(0, rect.x - pad), y: Math.max(0, rect.y - pad), width: clipW, height: clipH },
    });
    console.log(`  ${file}.png`);
    await clearOverlays();
};

const scrollTop = () => page.evaluate(() => (document.querySelector('main') || document.scrollingElement).scrollTo({ top: 0, behavior: 'instant' }));
const scrollToEl = (fn) => page.evaluate((src) => {
    const f = new Function('const main=document.querySelector("main")||document;' + src);
    const el = f();
    if (el) el.scrollIntoView({ block: 'start', behavior: 'instant' });
    return !!el;
}, fn);

// click the outer 17-tab strip's button by exact label
const clickReportTab = async (label) => {
    const ok = await page.evaluate((text) => {
        const nav = document.querySelector('main div.border-b nav');
        if (!nav) return false;
        const btn = [...nav.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === text);
        if (!btn) return false;
        btn.click();
        return true;
    }, label);
    return ok;
};

// wait for a tab's inner page to finish its first loads
const waitTab = () => page.waitForFunction(() => {
    const main = document.querySelector('main');
    if (!main || !(main.querySelector('h1') || main.querySelector('h2'))) return false;
    if (main.querySelector('.animate-pulse')) return false;
    return main.querySelector('tbody tr') || main.querySelector('div.grid');
}, { timeout: 40000 }).then(() => true).catch(() => false);

// shrink every table's page size to 5 so bottom shots fit pills+table+pagination
const shrinkPageSize = () => page.evaluate(() => {
    const selects = [...document.querySelectorAll('main select')]
        .filter((el) => (el.parentElement?.textContent || '').includes('Records per page') && el.value !== '5');
    const setter = Object.getOwnPropertyDescriptor(window.HTMLSelectElement.prototype, 'value').set;
    for (const s of selects) {
        setter.call(s, '5');
        s.dispatchEvent(new Event('change', { bubbles: true }));
    }
    return selects.length;
});

// pick an option inside a labelled AsyncSelect in the filter strip
const pickAsyncFilter = async (label, optionText) => {
    const input = await page.evaluateHandle((lbl) => {
        const main = document.querySelector('main');
        const lab = [...main.querySelectorAll('label, p, span, div')]
            .filter((e) => e.children.length <= 2 && (e.textContent || '').trim() === lbl)
            .sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0];
        if (!lab) return null;
        let node = lab;
        for (let i = 0; i < 5 && node; i++) {
            const inp = node.querySelector('input');
            if (inp) return inp;
            node = node.parentElement;
        }
        return null;
    }, label);
    let el = input.asElement();
    if (!el) {
        // the section-variant FilterDropdown may be collapsed — expand it
        await page.evaluate(() => {
            const btn = [...document.querySelectorAll('main button')]
                .find((b) => /^Filters\d?$/.test((b.textContent || '').trim()));
            if (btn) btn.click();
        });
        await sleep(500);
        el = (await page.evaluateHandle((lbl) => {
            const main = document.querySelector('main');
            const lab = [...main.querySelectorAll('label, p, span, div')]
                .filter((e) => e.children.length <= 2 && (e.textContent || '').trim() === lbl)[0];
            if (!lab) return null;
            let node = lab;
            for (let i = 0; i < 5 && node; i++) {
                const inp = node.querySelector('input');
                if (inp) return inp;
                node = node.parentElement;
            }
            return null;
        }, label)).asElement();
    }
    if (!el) { console.log(`  ! filter "${label}" input not found`); return false; }
    await el.focus();
    await sleep(600);
    return page.evaluate((txt) => {
        const item = [...document.querySelectorAll('main div.absolute button, main [class*="dropdown"] button, main li')]
            .find((e) => (e.textContent || '').trim() === txt && e.offsetParent);
        if (!item) return false;
        item.click();
        return true;
    }, optionText);
};

// ── navigate ────────────────────────────────────────────────────────────
await page.goto(`${BASE}/pos.reports`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() =>
    document.querySelector('main div.border-b nav button')
        && document.querySelector('main h1'),
    { timeout: 45000 }).catch(() => console.log('  ! reports page slow to mount'));
await sleep(3000);

// shell shot — the 17-tab strip
await shot('rep-shell', [
    { n: 1, kind: 'h2', text: 'POS Reports' },
    { n: 2, kind: 'shellnav' },
]);

// ── per-tab captures ────────────────────────────────────────────────────
const TABS = [
    ['rep-sales', 'Sales Report'],
    ['rep-purchases', 'Purchases Report'],
    ['rep-batch', 'Batch & Expiry'],
    ['rep-purchasepay', 'Purchase Payment'],
    ['rep-salepay', 'Sale Payment'],
    ['rep-customer', 'Customer'],
    ['rep-supplier', 'Supplier'],
    ['rep-adjustment', 'Adjustment Report'],
    ['rep-prodsale', 'Product Sale Report'],
    ['rep-trend', 'Trending Products'],
    ['rep-prodpurchase', 'Product Purchase Report'],
    ['rep-product', 'Product Report'],
    ['rep-stock', 'Stock Report'],
    ['rep-deadstock', 'Dead Stock'],
    ['rep-pl', 'Profit & Loss'],
    ['rep-tax', 'Tax Report'],
    ['rep-registry', 'Registry Report'],
];

for (const [file, label] of TABS) {
    console.log(`── ${label}`);
    if (!(await clickReportTab(label))) { console.log(`  ! tab "${label}" not found`); continue; }
    if (!(await waitTab())) console.log('  ! tab content slow — continuing anyway');
    await sleep(2200);

    // Dead Stock: demo data is all fresh — loosen the idle threshold so rows appear
    if (file === 'rep-deadstock') {
        await pickAsyncFilter('Dead After', '30 Days');
        await sleep(2500);
    }

    await scrollTop();
    await sleep(400);

    // TOP: detect which elements exist, then number sequentially
    const layout = await page.evaluate(() => {
        const main = document.querySelector('main');
        const vis = (el) => el && el.offsetParent !== null;
        const h = [...main.querySelectorAll('h1')].find(vis)
            || [...main.querySelectorAll('h2')].find((e) => vis(e) && (e.textContent || '').trim() !== 'POS Reports');
        const flexRow = h && h.closest('div.flex');
        const hasHdr = !!(flexRow && [...flexRow.children].some((d) => !d.contains(h) && d.querySelector('input, select, button')));
        const grids = [...main.querySelectorAll('div.grid')];
        const kpi = grids.filter((g) => !g.querySelector('h3') && g.querySelectorAll(':scope > div[class*="rounded-xl"]').length >= 3).length;
        const charts = grids.filter((g) => g.querySelector('h3')).length;
        const subpills = [...main.querySelectorAll('div.border-b nav')].length > 1;
        const tables = [...main.querySelectorAll('table')].filter(vis).length;
        const pagination = [...main.querySelectorAll('span')].some((e) => (e.textContent || '').trim().startsWith('Showing'));
        return { kpi, charts, subpills, tables, pagination, hasHdr };
    });

    let n = 0;
    const topFields = [];
    if (file === 'rep-pl') topFields.push({ n: ++n, kind: 'datebar' });
    else topFields.push({ n: ++n, kind: 'pagetitle' });
    if (layout.hasHdr) topFields.push({ n: ++n, kind: 'hdrctrl' });
    topFields.push({ n: ++n, kind: 'filterstrip' });
    topFields.push({ n: ++n, kind: 'kpigrid', idx: 0 });
    if (layout.kpi > 1) topFields.push({ n: ++n, kind: 'kpigrid', idx: 1 });
    if (layout.charts > 0) topFields.push({ n: ++n, kind: 'chartgrid', idx: 0 });
    await shot(`${file}-top`, topFields);

    // BOTTOM: shrink the last table to 5 rows so pills+table+pagination fit one shot
    if (layout.pagination) {
        await shrinkPageSize();
        await sleep(1600);
    }
    const scrolled = await scrollToEl(`return [...main.querySelectorAll('div.border-b nav')][1]?.closest('div.rounded-xl') || [...main.querySelectorAll('table')].find(t=>t.offsetParent)?.closest('.rounded-xl')`);
    await sleep(700);
    const botFields = [];
    if (layout.subpills) botFields.push({ n: ++n, kind: 'subpills' });
    if (layout.tables > 0) botFields.push({ n: ++n, kind: 'tablecard', idx: 0 });
    if (layout.pagination) botFields.push({ n: ++n, kind: 'pagination' });
    if (botFields.length) await shot(`${file}-bottom`, botFields);
}

// ── P&L extras: the statement card + breakdown/comparison tables ────────
console.log('── P&L statement');
await clickReportTab('Profit & Loss');
await waitTab();
await sleep(2000);
{
    await scrollToEl(`return [...main.querySelectorAll('h3')].find(h=>h.textContent.includes('Profit & Loss Statement'))?.closest('.rounded-xl')`);
    await sleep(600);
    const n0 = await page.evaluate(() => [...document.querySelectorAll('.__docnum')].length);
    await shot('rep-pl-statement', [
        { n: 1, kind: 'card', text: 'Profit & Loss Statement' },
        { n: 2, kind: 'card', text: 'P&L Trend' },
    ]);
    await scrollToEl(`return [...main.querySelectorAll('h3')].find(h=>h.textContent.includes('Expense Breakdown'))?.closest('.rounded-xl')`);
    await sleep(600);
    await shot('rep-pl-tables', [
        { n: 3, kind: 'card', text: 'Expense Breakdown by Category' },
        { n: 4, kind: 'card', text: 'Branch Comparison' },
        { n: 5, kind: 'card', text: 'Stock Valuation Detail' },
    ]);
}

await browser.close();
console.log('done.');
