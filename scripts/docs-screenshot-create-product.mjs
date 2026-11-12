/**
 * docs-screenshot-create-product.mjs — captures numbered-field screenshots of
 * the Create Product form (/pos.products.create) for the Documentation guide.
 *
 * Each FormSection gets one clipped screenshot; every field inside is circled
 * with a numbered badge (global numbering 1..36) so the docs can reference
 * "field N" directly.
 *
 *   node scripts/docs-screenshot-create-product.mjs
 *
 * Requires scripts/.docs-demo.json and `php scripts/seed-docs-form-refs.php`.
 * Writes PNGs to resources/js/modules/admin/docs/create-product/.
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';

const BASE = 'https://localhost/pay';
const OUT_DIR = 'resources/js/modules/admin/docs/create-product';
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
    return { status: res.status };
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
}

fs.mkdirSync(OUT_DIR, { recursive: true });
console.log('→ opening Create Product form');
await page.goto(`${BASE}/pos.products.create`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() =>
    document.body.innerText.includes('Basic Product Information')
    && document.body.innerText.includes('Create Product')
    && !document.body.innerText.includes('Loading'),
    { timeout: 60000 }).catch(() => console.log('  ! form wait timed out'));
await sleep(2500);

// Enable variants + pick two attributes so the variant matrix renders.
await page.evaluate(() => document.getElementById('has_variants')?.click());
await sleep(600);
const chipsClicked = await page.evaluate(() => {
    const chips = [...document.querySelectorAll('button')].filter((b) =>
        /\(\d+\)$/.test((b.textContent || '').trim()) && (b.className || '').includes('rounded-lg'));
    chips.slice(0, 2).forEach((c) => c.click());
    return chips.length;
});
console.log('  attribute chips found:', chipsClicked);
await sleep(1200);
await page.waitForFunction(() =>
    [...document.querySelectorAll('td, p')].some((e) => /variant\(s\) generated/.test(e.textContent || '')),
    { timeout: 15000 }).catch(() => console.log('  ! variant matrix did not render'));

// ── field specs: global numbering across the whole form ───────────────
// kind 'label': find a label/heading element whose text starts with `text`,
//               box = its enclosing field div (label.parentElement).
// kind 'sel':   direct CSS selector; box = element (or .parentElement for
//               checkbox rows when `wrap` is set).
const F = [
    { n: 1,  file: 's1', kind: 'label', text: 'Product Name' },
    { n: 2,  file: 's1', kind: 'label', text: 'SKU' },
    { n: 3,  file: 's1', kind: 'sel', sel: 'input[placeholder*="8901234"]' },
    { n: 4,  file: 's1', kind: 'sel', sel: 'select[title="Barcode symbology"]' },
    { n: 5,  file: 's1', kind: 'label', text: 'Product Type' },
    { n: 6,  file: 's1', kind: 'label', text: 'Category' },
    { n: 7,  file: 's1', kind: 'label', text: 'Brand / Manufacturer' },
    { n: 8,  file: 's1', kind: 'label', text: 'Description / Notes' },
    { n: 9,  file: 's1', kind: 'label', text: 'Product Image' },

    { n: 10, file: 's2', kind: 'label', text: 'Cost Price' },
    { n: 11, file: 's2', kind: 'label', text: 'Tax Class' },
    { n: 12, file: 's2', kind: 'label', text: 'Default Tax Rate' },
    { n: 13, file: 's2', kind: 'label', text: 'Tax Type' },
    { n: 14, file: 's2', kind: 'label', text: 'Retail Profit %' },
    { n: 15, file: 's2', kind: 'label', text: 'Selling Price' },
    { n: 16, file: 's2', kind: 'label', text: 'Wholesale Profit %' },
    { n: 17, file: 's2', kind: 'label', text: 'Wholesale Price' },

    { n: 18, file: 's3', kind: 'sel', sel: '#track_stock', wrap: true },
    { n: 19, file: 's3', kind: 'label', text: 'Reorder Level' },
    { n: 20, file: 's3', kind: 'label', text: 'Reorder Quantity' },
    { n: 21, file: 's3', kind: 'label', text: 'Unit of Measure' },
    { n: 22, file: 's3', kind: 'sel', sel: '#lot_batch', wrap: true },
    { n: 23, file: 's3', kind: 'sel', sel: '#expiry_track', wrap: true },
    { n: 24, file: 's3', kind: 'sel', sel: '#serial_track', wrap: true },

    { n: 25, file: 's4', kind: 'sel', sel: '#has_variants', wrap: true },
    { n: 26, file: 's4', kind: 'label', text: 'Select Attributes for Variant Matrix' },
    { n: 27, file: 's4', kind: 'sel', sel: 'table' },

    { n: 28, file: 's5', kind: 'sel', sel: '#sellable_pos', wrap: true },
    { n: 29, file: 's5', kind: 'sel', sel: '#sellable_online', wrap: true },
    { n: 30, file: 's5', kind: 'sel', sel: '#fast_key', wrap: true },
    { n: 31, file: 's5', kind: 'label', text: 'Age / Regulatory Restriction' },

    { n: 32, file: 's6', kind: 'label', text: 'Primary Supplier' },
    { n: 33, file: 's6', kind: 'label', text: 'Supplier Product Code' },
    { n: 34, file: 's6', kind: 'label', text: 'Warranty Policy' },

    { n: 35, file: 's7', kind: 'sel', sel: '#prod_active', wrap: true },
    { n: 36, file: 's7', kind: 'sel', sel: 'button[type="submit"]', wrap: true },
];

// Section clip anchors: title text → enclosing card; s7 uses the form tail.
const SECTIONS = {
    s1: '1. Basic Product Information',
    s2: '2. Pricing & Tax Structure',
    s3: '3. Inventory & Stock Tracking',
    s4: '4. Product Variants & Modifiers',
    s5: '5. POS & Channel Settings',
    s6: '6. Supplier & Procurement',
};

const clearOverlays = () => page.evaluate(() =>
    document.querySelectorAll('.__docnum').forEach((e) => e.remove()));

// The app scrolls inside <main class="overflow-y-auto"> — window.scrollY is
// always 0, so everything must be measured/shot in viewport coordinates.
const sectionEl = async (key) => {
    if (key === 's7') {
        return page.evaluateHandle(() => {
            const active = document.getElementById('prod_active');
            const submit = [...document.querySelectorAll('button')].find((b) => (b.textContent || '').includes('Create Product'));
            if (!active || !submit) return null;
            return submit.closest('div') || submit.closest('form');
        });
    }
    const title = SECTIONS[key];
    return page.evaluateHandle((t) => {
        const h = [...document.querySelectorAll('legend')].find((e) => (e.textContent || '').trim() === t)
            || [...document.querySelectorAll('h3, h2')].find((e) => (e.textContent || '').trim() === t);
        return h ? (h.closest('fieldset') || h.closest('div[class*="rounded"]') || h) : null;
    }, title);
};

const annotate = async (fields) => {
    const placed = await page.evaluate((specs) => {
        const find = (s) => {
            if (s.kind === 'sel') {
                const el = document.querySelector(s.sel);
                return el ? (s.wrap ? (el.closest('div.flex') || el.parentElement) : el) : null;
            }
            const cands = [...document.querySelectorAll('label, h4, h3, div > span, p')];
            const lab = cands.find((e) => (e.textContent || '').trim().startsWith(s.text));
            if (!lab) return null;
            let n = lab.parentElement;
            for (let i = 0; i < 4 && n; i++) {
                if (n.querySelector('input, select, textarea, table') || n.children.length > 1) return n;
                n = n.parentElement;
            }
            return lab.parentElement;
        };
        const out = [];
        for (const s of specs) {
            const el = find(s);
            if (!el) { out.push({ n: s.n, ok: false }); continue; }
            const r = el.getBoundingClientRect();
            const x = r.left, y = r.top;
            const ring = document.createElement('div');
            ring.className = '__docnum';
            ring.style.cssText = `position:fixed;left:${x - 5}px;top:${y - 5}px;width:${r.width + 10}px;height:${r.height + 10}px;border:3px solid #f43f5e;border-radius:9px;pointer-events:none;z-index:2147483640;`;
            const badge = document.createElement('div');
            badge.className = '__docnum';
            badge.style.cssText = `position:fixed;left:${x - 16}px;top:${y - 16}px;width:26px;height:26px;border-radius:50%;background:#f43f5e;color:#fff;font:700 14px/26px Arial;text-align:center;box-shadow:0 0 8px rgba(244,63,94,.7);pointer-events:none;z-index:2147483647;`;
            badge.textContent = String(s.n);
            document.body.appendChild(ring);
            document.body.appendChild(badge);
            out.push({ n: s.n, ok: true });
        }
        return out;
    }, fields);
    for (const p of placed) if (!p.ok) console.log(`  ! field ${p.n} not found`);
};

const shots = ['s1', 's2', 's3', 's4', 's5', 's6', 's7'];
for (const key of shots) {
    let rect;
    if (key === 's7') {
        // footer tail: union of the Active row and the Cancel/Create row
        rect = await page.evaluate(() => {
            const active = document.getElementById('prod_active');
            const submit = [...document.querySelectorAll('button')].find((b) => (b.textContent || '').includes('Create Product'));
            if (!active || !submit) return null;
            submit.scrollIntoView({ block: 'end', behavior: 'instant' });
            const a = active.closest('div').getBoundingClientRect();
            const b = submit.closest('div').getBoundingClientRect();
            const x = Math.min(a.left, b.left), y = Math.min(a.top, b.top);
            return { x, y, width: Math.max(a.right, b.right) - x, height: Math.max(a.bottom, b.bottom) - y };
        });
    } else {
        const el = await sectionEl(key);
        if (!(await el.asElement())) { console.log(`  ! ${key}: section not found`); continue; }
        await page.evaluate((n) => n.scrollIntoView({ block: 'start', behavior: 'instant' }), el);
        await sleep(300);
        const box = await el.boundingBox();
        rect = box && { x: box.x, y: box.y, width: box.width, height: box.height };
    }
    if (!rect) { console.log(`  ! ${key}: no rect`); continue; }
    await sleep(300);
    await annotate(F.filter((f) => f.file === key));
    await sleep(300);
    const pad = 34;
    await page.screenshot({
        path: path.join(OUT_DIR, `${key}.png`),
        clip: {
            x: Math.max(0, rect.x - pad),
            y: Math.max(0, rect.y - pad),
            width: Math.min(rect.width + pad * 2, 1440 - Math.max(0, rect.x - pad)),
            height: Math.min(rect.height + pad * 2, 900 - Math.max(0, rect.y - pad)),
        },
    });
    console.log(`  ${key}.png`);
    await clearOverlays();
}

await browser.close();
console.log('DONE');
