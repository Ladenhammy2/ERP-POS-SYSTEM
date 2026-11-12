/**
 * docs-screenshot-product-details.mjs — captures numbered-badge screenshots
 * of every Products sub-tab for the "Product Details" documentation topic.
 *
 *   node scripts/docs-screenshot-product-details.mjs
 *
 * Requires scripts/.docs-demo.json (run `php scripts/seed-docs-demo.php` and
 * `php scripts/seed-docs-form-refs.php`). Writes annotated PNGs to
 * resources/js/modules/admin/docs/product-details/.
 *
 * Badge numbers restart per page: list = 1–7, then the create/edit form,
 * then the delete dialog. The import tab is 1–9 on the page + 10–12 results.
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';
import { execSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const BASE = 'https://localhost/pay';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const OUT_DIR = 'resources/js/modules/admin/docs/product-details';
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
                    // smallest element whose trimmed text starts with s.text, then its .rounded-xl card
                    const t = [...scope.querySelectorAll('p, h3, h4, span, div')]
                        .filter((e) => (e.textContent || '').trim().startsWith(s.text))
                        .sort((a, b) => (a.textContent || '').length - (b.textContent || '').length)[0];
                    return t ? (t.closest('.rounded-xl') || t.parentElement) : null;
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
                    // scope to <main> — the sidebar has its own "Search menu…" input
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
                    // "Records per page" only renders once table settings resolve;
                    // "Showing X to Y" is always there — anchor on it instead.
                    const s = [...(document.querySelector('main') || scope).querySelectorAll('span')]
                        .find((e) => (e.textContent || '').trim().startsWith('Showing'));
                    if (!s) return null;
                    return s.closest('div.flex.flex-wrap') || s.parentElement;
                }
                case 'rowaction': {
                    const td = scope.querySelector('tbody tr td:last-child');
                    return td ? (td.querySelector('button') || td) : null;
                }
                case 'btn': {
                    const all = [...scope.querySelectorAll('button')].filter((e) => (e.textContent || '').trim().startsWith(s.text) && e.offsetParent);
                    return s.last ? (all[all.length - 1] || null) : (all[0] || null);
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

/**
 * shot(file, fields, opts) — annotate `fields`, clip to the union of their
 * rings. opts.viewportH temporarily enlarges the viewport so tall regions
 * (full list pages, long modals) fit; opts.scrollSel scrolls a container.
 */
const shot = async (file, fields, opts = {}) => {
    if (opts.viewportH) {
        await page.setViewport({ width: 1440, height: opts.viewportH, deviceScaleFactor: 1.5 });
        await sleep(500);
    }
    if (opts.scrollToTop) {
        await page.evaluate(() => (document.querySelector('main') || document.scrollingElement).scrollTo({ top: 0, behavior: 'instant' }));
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
    await page.screenshot({
        path: path.join(OUT_DIR, `${file}.png`),
        clip: {
            x: Math.max(0, rect.x - pad),
            y: Math.max(0, rect.y - pad),
            width: Math.min(rect.width + pad * 2, vw - Math.max(0, rect.x - pad)),
            height: Math.min(rect.height + pad * 2, vh - Math.max(0, rect.y - pad)),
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

// tbody tr also matches skeleton rows — wait for a real row action button
// AND for the async filter chips to resolve (no more "Loading…" text).
const waitRows = () => page.waitForFunction(() =>
    document.querySelectorAll('tbody tr td:last-child button').length > 0, { timeout: 30000 })
    .catch(() => console.log('  ! table rows did not load'));
const waitFilters = () => page.waitForFunction(() =>
    ![...(document.querySelector('main') || document).querySelectorAll('*')]
        .some((e) => e.children.length === 0 && (e.textContent || '').trim() === 'Loading…'),
    { timeout: 20000 }).catch(() => console.log('  ! filter chips still loading'));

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

const listFields = (addBtnText) => [
    { n: 1, file: 'list', kind: 'h2', text: '' },          // filled per page
    { n: 2, file: 'list', kind: 'btn', text: addBtnText },
    { n: 3, file: 'list', kind: 'filterstrip' },
    { n: 4, file: 'list', kind: 'toolbar' },
    { n: 5, file: 'list', kind: 'sel', sel: '.datatable-scroll' },
    { n: 6, file: 'list', kind: 'rowaction' },
    { n: 7, file: 'list', kind: 'pagination' },
];

const MODAL = '.fixed.inset-0.z-50'; // modal scope (within:)

/** Standard CRUD flow: list shot → Add modal shot → delete-dialog shot. */
const captureCrud = async (cfg) => {
    console.log(`\n=== ${cfg.file} — ${cfg.title} ===`);
    await page.goto(`${BASE}/pos.products.${cfg.tab}`, { waitUntil: 'networkidle2', timeout: 60000 });
    await page.waitForFunction((t) => document.body.innerText.includes(t), { timeout: 30000 }, cfg.waitText || cfg.title)
        .catch(() => console.log('  ! page text probe timed out'));
    await waitRows();
    await waitFilters();
    await page.evaluate(() => { const f = document.querySelector('footer'); if (f) f.style.display = 'none'; });
    await sleep(1200);

    // 1 — list
    const lf = listFields(cfg.addBtn);
    lf[0].text = cfg.title;
    await shot(`${cfg.file}-list`, lf, { viewportH: 1300, scrollToTop: true });

    // 2 — create/edit form modal
    if (await clickText('button', cfg.addBtn)) {
        await page.waitForSelector(MODAL, { timeout: 10000 }).catch(() => console.log('  ! modal did not open'));
        await sleep(900);
        if (cfg.beforeForm) await cfg.beforeForm();
        await shot(`${cfg.file}-form`, cfg.formFields, { viewportH: cfg.formViewportH || 1300 });
        await closeModal();
    } else {
        console.log(`  ! ${cfg.addBtn} button not found`);
    }

    // 3 — delete confirmation
    {
        const opened = await page.evaluate(() => {
            const b = document.querySelector('tbody tr td:last-child button');
            if (!b) return false;
            b.scrollIntoView({ block: 'center', behavior: 'instant' });
            b.click();
            return true;
        });
        if (opened) {
            await sleep(500);
            const del = await clickText('.fixed button, [class*="min-w"] button', 'Delete');
            if (del) {
                await sleep(700);
                await shot(`${cfg.file}-delete`, cfg.delFields);
            } else {
                console.log('  ! Delete menu item not found');
            }
            await closeModal();
        } else {
            console.log('  ! row action button not found');
        }
    }
};

// ═══════════════════ 1 · CATEGORIES ════════════════════════════════════
await captureCrud({
    file: 'cat', tab: 'category', title: 'Product Categories', addBtn: 'Add Category',
    formFields: [
        { n: 8,  kind: 'label', text: 'Name', within: MODAL },
        { n: 9,  kind: 'label', text: 'Code', within: MODAL },
        { n: 10, kind: 'label', text: 'Sort Order', within: MODAL },
        { n: 11, kind: 'label', text: 'Description', within: MODAL },
        { n: 12, kind: 'label', text: 'Parent Category', within: MODAL },
        { n: 13, kind: 'label', text: 'Icon', within: MODAL },
        { n: 14, kind: 'label', text: 'Color', within: MODAL },
        { n: 15, kind: 'sel', sel: '#cat_active', up: 1, within: MODAL },
        { n: 16, kind: 'footer', within: MODAL },
    ],
    delFields: [
        { n: 17, kind: 'msg', text: 'Are you sure', within: MODAL },
        { n: 18, kind: 'footer', within: MODAL },
    ],
});

// ═══════════════════ 2 · BRANDS ════════════════════════════════════════
await captureCrud({
    file: 'brand', tab: 'brand', title: 'Product Brands', addBtn: 'Add Brand',
    formFields: [
        { n: 8,  kind: 'label', text: 'Name', within: MODAL },
        { n: 9,  kind: 'label', text: 'Code', within: MODAL },
        { n: 10, kind: 'label', text: 'Sort Order', within: MODAL },
        { n: 11, kind: 'label', text: 'Description', within: MODAL },
        { n: 12, kind: 'label', text: 'Country', within: MODAL },
        { n: 13, kind: 'label', text: 'Website', within: MODAL },
        { n: 14, kind: 'label', text: 'Logo URL', within: MODAL },
        { n: 15, kind: 'sel', sel: '#brand_active', up: 1, within: MODAL },
        { n: 16, kind: 'footer', within: MODAL },
    ],
    delFields: [
        { n: 17, kind: 'msg', text: 'Are you sure', within: MODAL },
        { n: 18, kind: 'footer', within: MODAL },
    ],
});

// ═══════════════════ 3 · VARIATIONS ════════════════════════════════════
await captureCrud({
    file: 'var', tab: 'variation', title: 'Product Variations', addBtn: 'Create Attribute',
    waitText: 'Product Variations & Attributes',
    beforeForm: async () => {
        // switch to Swatches so the values matrix shows its Color column
        await page.evaluate(() => {
            const m = document.querySelector('.fixed.inset-0.z-50');
            const b = m && [...m.querySelectorAll('button')].find((x) => (x.textContent || '').includes('Color Swatches'));
            if (b) b.click();
        });
        await sleep(500);
    },
    formFields: [
        { n: 8,  kind: 'label', text: 'Attribute Title', within: MODAL },
        { n: 9,  kind: 'label', text: 'Public Label', within: MODAL },
        { n: 10, kind: 'label', text: 'POS Control Style', within: MODAL },
        { n: 11, kind: 'label', text: 'Sort Order', within: MODAL },
        { n: 12, kind: 'sel', sel: '#attr_active', up: 1, within: MODAL },
        { n: 13, kind: 'sel', sel: '.space-y-2 > div', within: MODAL },          // first value row
        { n: 14, kind: 'btn', text: 'Add Value', within: MODAL },
        { n: 15, kind: 'footer', within: MODAL },
    ],
    delFields: [
        { n: 16, kind: 'label', text: 'Type the attribute name', within: MODAL },
        { n: 17, kind: 'footer', within: MODAL },
    ],
});

// ═══════════════════ 4 · UNITS ═════════════════════════════════════════
await captureCrud({
    file: 'unit', tab: 'units', title: 'Product Units', addBtn: 'Add Unit',
    formFields: [
        { n: 8,  kind: 'label', text: 'Unit Name', within: MODAL },
        { n: 9,  kind: 'label', text: 'Short Name', within: MODAL },
        { n: 10, kind: 'label', text: 'Code', within: MODAL },
        { n: 11, kind: 'label', text: 'Description', within: MODAL },
        { n: 12, kind: 'label', text: 'Base Unit', within: MODAL },
        { n: 13, kind: 'label', text: 'Conversion Factor', within: MODAL },
        { n: 14, kind: 'label', text: 'Sort Order', within: MODAL },
        { n: 15, kind: 'sel', sel: '#unit_active', up: 1, within: MODAL },
        { n: 16, kind: 'footer', within: MODAL },
    ],
    delFields: [
        { n: 17, kind: 'msg', text: 'Are you sure', within: MODAL },
        { n: 18, kind: 'footer', within: MODAL },
    ],
});

// ═══════════════════ 5 · WARRANTIES ════════════════════════════════════
await captureCrud({
    file: 'war', tab: 'warranty', title: 'Warranty Profiles', addBtn: 'Create Policy',
    formViewportH: 1450,
    beforeForm: async () => {
        // select Fixed Price so the Price Amount field renders
        await page.evaluate(() => {
            const m = document.querySelector('.fixed.inset-0.z-50');
            const sel = m && [...m.querySelectorAll('select')].find((s) => [...s.options].some((o) => o.value === 'fixed'));
            if (!sel) return;
            const setter = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value').set;
            setter.call(sel, 'fixed');
            sel.dispatchEvent(new Event('change', { bubbles: true }));
        });
        await sleep(500);
    },
    formFields: [
        { n: 8,  kind: 'label', text: 'Policy Name', within: MODAL },
        { n: 9,  kind: 'label', text: 'Display Name', within: MODAL },
        { n: 10, kind: 'label', text: 'Warranty Type', within: MODAL },
        { n: 11, kind: 'label', text: 'Sort Order', within: MODAL },
        { n: 12, kind: 'sel', sel: '#warranty_active', up: 1, within: MODAL },
        { n: 13, kind: 'label', text: 'Duration Value', within: MODAL },
        { n: 14, kind: 'label', text: 'Duration Unit', within: MODAL },
        { n: 15, kind: 'label', text: 'Coverage Scope', within: MODAL },
        { n: 16, kind: 'label', text: 'Terms', within: MODAL },
        { n: 17, kind: 'label', text: 'Pricing Type', within: MODAL },
        { n: 18, kind: 'label', text: 'Price Amount', within: MODAL },
        { n: 19, kind: 'sel', sel: '#requires_serial', up: 1, within: MODAL },
        { n: 20, kind: 'footer', within: MODAL },
    ],
    delFields: [
        { n: 21, kind: 'msg', text: 'Are you sure', within: MODAL },
        { n: 22, kind: 'footer', within: MODAL },
    ],
});

// ═══════════════════ 6 · TAX RATES ═════════════════════════════════════
await captureCrud({
    file: 'tax', tab: 'tax', title: 'Tax Rates', addBtn: 'Create Tax Rate',
    beforeForm: async () => {
        // tick "tax group" so the component-rate picker renders
        await page.evaluate(() => {
            const cb = document.querySelector('.fixed.inset-0.z-50 #tax_is_group');
            if (cb && !cb.checked) cb.click();
        });
        await sleep(700);
    },
    formFields: [
        { n: 8,  kind: 'label', text: 'Name', within: MODAL },
        { n: 9,  kind: 'label', text: 'Rate (%)', within: MODAL },
        { n: 10, kind: 'sel', sel: '#tax_is_group', up: 1, within: MODAL },
        { n: 11, kind: 'label', text: 'Component Rates', within: MODAL },
        { n: 12, kind: 'sel', sel: '#tax_is_active', up: 1, within: MODAL },
        { n: 13, kind: 'footer', within: MODAL },
    ],
    delFields: [
        { n: 14, kind: 'msg', text: 'Are you sure', within: MODAL },
        { n: 15, kind: 'footer', within: MODAL },
    ],
});

// ═══════════════════ 7 · IMPORT PRODUCTS ═══════════════════════════════
console.log('\n=== import — Import Products ===');
{
    // craft a CSV: 2 valid rows (matching seeded lookups) + 1 failing row
    const csv = [
        'name,sku,barcode,type,category,brand,unit,description,cost_price,retail_profit_percent,selling_price,wholesale_profit_percent,wholesale_price,tax_class,tax_inclusive,track_stock,reorder_level,reorder_quantity,supplier,supplier_product_code,warranty_policy,sellable_pos,sellable_online,fast_key,age_restriction,is_active',
        'Vitamin C 1000mg (60 tabs),VTC-60,,physical,Wellness,PharmaCo Intl,Bottle,Immune support,4.50,20,5.40,10,4.95,standard,no,yes,10,40,PanAfrica Generics Ltd,VTC-60,,yes,yes,no,none,yes',
        'Cough Relief Syrup 150ml,CSY-150,,physical,Cold & Flu,MediLab Supplies,Bottle,Dry cough relief,2.80,20,3.36,10,3.08,standard,no,yes,8,30,Nile Health Wholesale,CSY-150,,yes,no,no,none,yes',
        'Amoxicillin 250mg (100 caps),AMX-250,,widget,,,,Duplicate SKU + invalid type,1.00,20,1.20,10,1.10,standard,no,yes,1,1,,,,yes,no,no,none,yes',
    ].join('\n');
    const csvPath = 'scripts/.docs-import-products.csv';
    fs.writeFileSync(csvPath, csv);

    await page.goto(`${BASE}/pos.products.import`, { waitUntil: 'networkidle2', timeout: 60000 });
    await page.waitForFunction(() => document.body.innerText.includes('Import Products'), { timeout: 30000 }).catch(() => {});
    await sleep(1500);
    await page.evaluate(() => { const f = document.querySelector('footer'); if (f) f.style.display = 'none'; });

    // upload so the file chip + Reset button render
    const input = await page.$('input[type=file]');
    if (input) await input.uploadFile(csvPath);
    await sleep(800);

    await shot('import-page', [
        { n: 1, kind: 'h2', text: 'Import Products' },
        { n: 2, kind: 'btn', text: 'Download Template' },
        { n: 3, kind: 'card', text: 'How to import' },
        { n: 4, kind: 'sel', sel: 'div.border-dashed' },
        { n: 5, kind: 'lbl', text: 'Skip rows with errors' },
        { n: 6, kind: 'lbl', text: 'File has a header row' },
        { n: 7, kind: 'btn', text: 'Preview' },
        { n: 8, kind: 'btn', text: 'Import Products', last: true },
        { n: 9, kind: 'btn', text: 'Reset' },
    ], { viewportH: 1250, scrollToTop: true });

    // run the REAL import (skip_errors stays on) — the Created Products
    // table only populates on an actual import; preview never fills it.
    await page.evaluate(() => {
        const btns = [...document.querySelectorAll('button')].filter((b) => (b.textContent || '').trim() === 'Import Products' && b.offsetParent);
        const submit = btns[btns.length - 1];
        if (submit) submit.click();
    });
    await page.waitForFunction(() => document.body.innerText.includes('Import Results'), { timeout: 60000 })
        .catch(() => console.log('  ! import results did not render'));
    await sleep(1500);

    await shot('import-results', [
        { n: 10, kind: 'h3', text: 'Import Results' },
        { n: 11, kind: 'sel', sel: '.grid.grid-cols-2' },
        { n: 12, kind: 'sel', sel: '.datatable-scroll', idx: 0 },
        { n: 13, kind: 'sel', sel: '.datatable-scroll', idx: 1 },
    ], { viewportH: 1750 });

    // clean up the created products so re-runs stay deterministic —
    // products soft-delete, so the API delete alone still leaves the
    // SKU/name occupying the unique index; force-delete via artisan.
    execSync(`php artisan tinker --execute="App\\Models\\POSbot\\Product::withTrashed()->whereIn('sku',['VTC-60','CSY-150'])->forceDelete();"`, { cwd: ROOT, stdio: 'pipe' });
    console.log('  cleanup: force-deleted docs fixture products');

    fs.unlinkSync(csvPath);
}

await browser.close();
console.log('DONE');
