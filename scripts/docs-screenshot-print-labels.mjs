/**
 * docs-screenshot-print-labels.mjs — numbered-field screenshots of the
 * Print Labels page (row Actions → Print Labels) for Documentation.
 *
 *   node scripts/docs-screenshot-print-labels.mjs
 *
 * Queues 3 products via the labels:queue sessionStorage handoff, fills
 * dates/qty for realism, captures both tabs (Print + Barcode Settings,
 * including the preset form). Writes PNGs to
 * resources/js/modules/admin/docs/print-labels/.
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';

const BASE = 'https://localhost/pay';
const OUT_DIR = 'resources/js/modules/admin/docs/print-labels';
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

console.log('→ open login page');
await page.goto(BASE, { waitUntil: 'networkidle2', timeout: 60000 });
await sleep(1500);
const hasEmailInput = await page.waitForSelector('input[type=email]', { timeout: 8000 }).then(() => true).catch(() => false);
if (hasEmailInput) {
    console.log('→ logging in as', M.user.email);
    await page.type('input[type=email]', M.user.email);
    await page.type('input[type=password]', M.user.password);
    await page.$eval('input[type=email]', (el) => el.closest('form').requestSubmit());
    await page.waitForFunction(() => !document.querySelector('input[type=email]'), { timeout: 30000 }).catch(() => {});
    await sleep(2500);
}
{
    const probe = await api('GET', `${BASE}/api/user`);
    if (probe.status !== 200) throw new Error('not authenticated');
    console.log('  session ok');
    const sw = await api('POST', `${BASE}/api/company/switch/${M.company_id}`);
    if (sw.status >= 400) throw new Error('company switch failed');
    const st = await api('GET', `${BASE}/labels/api/settings`);
    console.log('  label settings:', (st.json?.data || []).length, 'presets');
}

// ── open Print Labels with a 3-product queue ─────────────────────────
fs.mkdirSync(OUT_DIR, { recursive: true });
console.log('→ opening Print Labels via labels:queue handoff');
await page.evaluate(() => {
    sessionStorage.setItem('labels:queue', JSON.stringify({ product_ids: [5, 4, 9] }));
});
await page.goto(`${BASE}/pos.labels`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() =>
    [...document.querySelectorAll('tbody tr')].filter((tr) => tr.querySelector('input')).length >= 3,
    { timeout: 30000 }).catch(() => console.log('  ! queue rows did not reach 3'));
await sleep(2000);
// hide the app footer — it overlays the bottom of <main> at max scroll
await page.evaluate(() => { const f = document.querySelector('footer'); if (f) f.style.display = 'none'; });
// fill row 1 packing/expiry + row 2 qty via native setters
await page.evaluate(() => {
    const setVal = (el, v) => {
        const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;
        setter.call(el, v);
        el.dispatchEvent(new Event('input', { bubbles: true }));
    };
    const rows = [...document.querySelectorAll('tbody tr')].filter((tr) => tr.querySelector('input'));
    const dates = rows[0] ? [...rows[0].querySelectorAll('input[type=date]')] : [];
    if (dates[0]) setVal(dates[0], '2026-10-01');
    if (dates[1]) setVal(dates[1], '2027-09-30');
    const qty = rows[1]?.querySelector('input[type=number]');
    if (qty) setVal(qty, '4');
});
await sleep(600);

// ── numbered field specs ───────────────────────────────────────────────
const F = [
    // s1 — page header + tabs
    { n: 1, file: 's1', kind: 'h2',  text: 'Print Labels' },
    { n: 2, file: 's1', kind: 'tab', text: 'Print Labels' },
    { n: 3, file: 's1', kind: 'tab', text: 'Barcode Settings' },

    // s2 — Products section
    { n: 4,  file: 's2', kind: 'sel', sel: 'input[placeholder*="Search products"]', up: 1 },
    { n: 5,  file: 's2', kind: 'th',  text: 'Product' },
    { n: 6,  file: 's2', kind: 'th',  text: 'Barcode' },
    { n: 7,  file: 's2', kind: 'th',  text: 'No. of Labels' },
    { n: 8,  file: 's2', kind: 'th',  text: 'Packing Date' },
    { n: 9,  file: 's2', kind: 'th',  text: 'Expiry Date' },
    { n: 10, file: 's2', kind: 'sel', sel: 'tbody tr td button' },

    // s3 — Information to show in labels (8 checkboxes)
    { n: 11, file: 's3', kind: 'lbl', text: 'Product name' },
    { n: 12, file: 's3', kind: 'lbl', text: 'Product price' },
    { n: 13, file: 's3', kind: 'lbl', text: 'Business name' },
    { n: 14, file: 's3', kind: 'lbl', text: 'Barcode graphic' },
    { n: 15, file: 's3', kind: 'lbl', text: 'Barcode number' },
    { n: 16, file: 's3', kind: 'lbl', text: 'Brand' },
    { n: 17, file: 's3', kind: 'lbl', text: 'Packing date' },
    { n: 18, file: 's3', kind: 'lbl', text: 'Expiry date' },

    // s4 — Paper layout + actions
    { n: 19, file: 's4', kind: 'label', text: 'Barcode setting' },
    { n: 20, file: 's4', kind: 'label', text: 'Barcode type' },
    { n: 21, file: 's4', kind: 'btn',   text: 'Preview' },
    { n: 22, file: 's4', kind: 'btn',   text: 'Print (' },

    // s5 — preview section
    { n: 23, file: 's5', kind: 'sel', sel: 'iframe[title="label-preview"]' },

    // s6 — Barcode Settings list
    { n: 24, file: 's6', kind: 'btn', text: 'New Setting' },
    { n: 25, file: 's6', kind: 'sel', sel: 'table' },
    { n: 26, file: 's6', kind: 'btn', text: 'Actions' },

    // s7 — preset form
    { n: 27, file: 's7', kind: 'label', text: 'Setting name' },
    { n: 28, file: 's7', kind: 'label', text: 'Description' },
    { n: 29, file: 's7', kind: 'lbl',   text: 'Continuous feed / thermal roll' },
    { n: 30, file: 's7', kind: 'lbl',   text: 'Default preset' },
    { n: 31, file: 's7', kind: 'label', text: 'Barcode type' },
    { n: 32, file: 's7', kind: 'label', text: 'Sticker width' },
    { n: 33, file: 's7', kind: 'label', text: 'Sticker height' },
    { n: 34, file: 's7', kind: 'label', text: 'Paper width' },
    { n: 35, file: 's7', kind: 'label', text: 'Paper height' },
    { n: 36, file: 's7', kind: 'label', text: 'Stickers per row' },
    { n: 37, file: 's7', kind: 'label', text: 'Top margin' },
    { n: 38, file: 's7', kind: 'label', text: 'Left margin' },
    { n: 39, file: 's7', kind: 'label', text: 'Row gap' },
    { n: 40, file: 's7', kind: 'label', text: 'Column gap' },
    { n: 41, file: 's7', kind: 'btn',   text: 'Save' },
];

const fieldsetRect = (legendText) => `(() => {
    const leg = [...document.querySelectorAll('legend')].find((e) => (e.textContent || '').includes(${JSON.stringify(legendText)}));
    const el = leg && leg.closest('fieldset');
    if (!el) return null;
    const r = el.getBoundingClientRect();
    return { x: r.left, y: r.top, width: r.width, height: r.height };
})()`;

const CLIPS = {
    s1: () => page.evaluate(() => {
        const h2 = [...document.querySelectorAll('h2')].find((e) => (e.textContent || '').trim() === 'Print Labels');
        const head = h2 && h2.parentElement;
        const tab = [...document.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Barcode Settings');
        const nav = tab && tab.closest('nav') && tab.closest('nav').parentElement;
        if (!head || !nav) return null;
        const a = head.getBoundingClientRect(), b = nav.getBoundingClientRect();
        const x = Math.min(a.left, b.left), y = Math.min(a.top, b.top);
        return { x, y, width: Math.max(a.right, b.right) - x, height: Math.max(a.bottom, b.bottom) - y };
    }),
    s2: () => page.evaluate(fieldsetRect('Products')),
    s3: () => page.evaluate(fieldsetRect('Information to show in labels')),
    s4: () => page.evaluate(fieldsetRect('Paper layout')),
    s5: () => page.evaluate(fieldsetRect('Preview')),
    s6: () => page.evaluate(() => {
        const t = document.querySelector('table');
        const btn = [...document.querySelectorAll('button')].find((b) => (b.textContent || '').includes('New Setting'));
        const el = (t && (t.closest('div.rounded-xl') || t.parentElement));
        if (!el) return null;
        const a = el.getBoundingClientRect();
        const b = btn ? btn.getBoundingClientRect() : a;
        const x = Math.min(a.left, b.left), y = Math.min(a.top, b.top);
        return { x, y, width: Math.max(a.right, b.right) - x, height: Math.max(a.bottom, b.bottom) - y };
    }),
    s7: () => page.evaluate(() => {
        const h = [...document.querySelectorAll('h3')].find((e) => (e.textContent || '').includes('Barcode Setting'));
        const root = h && h.closest('div.space-y-6');
        if (!root) return null;
        const r = root.getBoundingClientRect();
        return { x: r.left, y: r.top, width: r.width, height: r.height };
    }),
};

const clearOverlays = () => page.evaluate(() =>
    document.querySelectorAll('.__docnum').forEach((e) => e.remove()));

const annotate = async (fields) => {
    const placed = await page.evaluate((specs) => {
        const byText = (scope, sel, text) => [...scope.querySelectorAll(sel)].find((e) => (e.textContent || '').trim().startsWith(text));
        const find = (s) => {
            const scope = (s.within && document.querySelector(s.within)) || document;
            switch (s.kind) {
                case 'sel': {
                    let el = scope.querySelector(s.sel);
                    for (let i = 0; el && i < (s.up || 0); i++) el = el.parentElement;
                    return el;
                }
                case 'h2': {
                    const h = byText(scope, 'h2', s.text);
                    return h ? h.parentElement : null;
                }
                case 'tab':
                    return [...scope.querySelectorAll('div.border-b nav button')].find((b) => (b.textContent || '').trim() === s.text) || null;
                case 'lbl': {
                    // a <label> that wraps a checkbox + its caption — ring the label itself
                    return [...scope.querySelectorAll('label')].find((e) => (e.textContent || '').trim().startsWith(s.text)) || null;
                }
                case 'label': {
                    const lab = byText(scope, 'label', s.text);
                    return lab ? lab.parentElement : null;
                }
                case 'th':
                    return byText(scope, 'th', s.text) || null;
                case 'btn':
                    return byText(scope, 'button', s.text) || null;
                default: return null;
            }
        };
        const out = [];
        for (const s of specs) {
            const el = find(s);
            if (!el) { out.push({ n: s.n, ok: false }); continue; }
            const r = el.getBoundingClientRect();
            if (r.width === 0 || r.height === 0) { out.push({ n: s.n, ok: false }); continue; }
            const dbg = `${el.tagName.toLowerCase()} "${(el.textContent || '').trim().slice(0, 30)}" @${Math.round(r.left)},${Math.round(r.top)} ${Math.round(r.width)}x${Math.round(r.height)}`;
            const ring = document.createElement('div');
            ring.className = '__docnum';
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
    for (const p of placed) console.log(p.ok ? `    ${p.n}: ${p.dbg}` : `  ! field ${p.n} not found`);
};

const scrollFor = async (clipFn) => {
    const rect = await clipFn();
    if (!rect) return null;
    await page.evaluate((r) => {
        const main = document.querySelector('main');
        const target = r.top + (main ? main.scrollTop : window.scrollY) - 90;
        (main || document.scrollingElement).scrollTo({ top: Math.max(0, target), behavior: 'instant' });
    }, rect);
    await sleep(400);
    return clipFn();
};

const shot = async (key) => {
    const rect = await scrollFor(CLIPS[key]);
    if (!rect) { console.log(`  ! ${key}: no rect`); return; }
    await annotate(F.filter((f) => f.file === key));
    await sleep(300);
    const pad = 34;
    const vw = page.viewport().width, vh = page.viewport().height;
    await page.screenshot({
        path: path.join(OUT_DIR, `${key}.png`),
        clip: {
            x: Math.max(0, rect.x - pad),
            y: Math.max(0, rect.y - pad),
            width: Math.min(rect.width + pad * 2, vw - Math.max(0, rect.x - pad)),
            height: Math.min(rect.height + pad * 2, vh - Math.max(0, rect.y - pad)),
        },
    });
    console.log(`  ${key}.png`);
    await clearOverlays();
};

for (const key of ['s1', 's2', 's3', 's4']) await shot(key);

// s5 — toggle Preview on, then capture the rendered preview section
await page.evaluate(() => {
    const b = [...document.querySelectorAll('button')].find((x) => (x.textContent || '').trim().startsWith('Preview'));
    if (b) b.click();
});
await page.waitForSelector('iframe[title="label-preview"]', { timeout: 10000 }).catch(() => console.log('  ! preview iframe missing'));
await sleep(1200);
// Preview sits at the page bottom and scroll position can reset on
// re-render — enlarge the viewport so the whole section is on screen
await page.setViewport({ width: 1440, height: 1500, deviceScaleFactor: 1.5 });
await sleep(400);
await shot('s5');
await page.setViewport({ width: 1440, height: 900, deviceScaleFactor: 1.5 });
await sleep(400);

// s6 — Barcode Settings tab
console.log('→ Barcode Settings tab');
await page.evaluate(() => {
    const t = [...document.querySelectorAll('div.border-b nav button')].find((b) => (b.textContent || '').trim() === 'Barcode Settings');
    if (t) t.click();
});
await page.waitForFunction(() => document.body.innerText.includes('Paper presets'), { timeout: 15000 }).catch(() => console.log('  ! settings list not found'));
await sleep(1500);
await shot('s6');

// s7 — New Setting form
await page.evaluate(() => {
    const b = [...document.querySelectorAll('button')].find((x) => (x.textContent || '').includes('New Setting'));
    if (b) b.click();
});
await page.waitForFunction(() => document.body.innerText.includes('New Barcode Setting'), { timeout: 15000 }).catch(() => console.log('  ! settings form not found'));
await sleep(1200);
await shot('s7');

await browser.close();
console.log('DONE');
