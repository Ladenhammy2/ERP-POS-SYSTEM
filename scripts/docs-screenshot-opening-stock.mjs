/**
 * docs-screenshot-opening-stock.mjs — numbered-field screenshots of the
 * Opening Stock entry page (row Actions → Opening Stock) for Documentation.
 *
 *   node scripts/docs-screenshot-opening-stock.mjs
 *
 * Seeds one POSTED + one DRAFT entry for Amoxicillin (id 5) first so the
 * "Existing entries" chips and a populated 2-row items table are visible.
 * Writes PNGs to resources/js/modules/admin/docs/opening-stock/.
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';

const BASE = 'https://localhost/pay';
const OUT_DIR = 'resources/js/modules/admin/docs/opening-stock';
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
}

// ── seed one POSTED + one DRAFT entry for Amoxicillin (id 5) ──────────
// Idempotent: skip if a draft already exists for the product.
{
    const existing = await api('GET', `${BASE}/api/opening-stock?product_id=5`);
    const headers = existing.json?.data || [];
    if (!headers.some((h) => h.status === 'draft')) {
        const draft = await api('POST', `${BASE}/api/opening-stock`, {
            client_request_id: `docs-draft-${Date.now()}`,
            product_id: 5,
            branch_id: null,
            entry_date: '2026-11-10',
            notes: 'November stock take — count sheets attached',
            status: 'draft',
            items: [
                { batch_number: 'BATCH-AMX-001', mfg_date: '2026-01-15', expiry_date: '2027-06-30', quantity: 100, unit_cost: 8.00, notes: 'Shelf A1', receive_expired: false },
                { batch_number: 'BATCH-AMX-002', mfg_date: '2026-03-01', expiry_date: '2027-01-15', quantity: 50, unit_cost: 7.80, notes: 'Shelf A2', receive_expired: false },
            ],
        });
        console.log('  draft seeded:', draft.status);
    } else console.log('  draft already exists');
    if (!headers.some((h) => h.status === 'posted')) {
        const posted = await api('POST', `${BASE}/api/opening-stock`, {
            client_request_id: `docs-posted-${Date.now()}`,
            product_id: 5,
            branch_id: null,
            entry_date: '2026-10-01',
            notes: 'Opening balance import',
            status: 'posted',
            items: [
                { batch_number: 'BATCH-AMX-000', mfg_date: '2025-11-01', expiry_date: '2026-12-31', quantity: 200, unit_cost: 8.00, notes: 'Stock room', receive_expired: false },
            ],
        });
        console.log('  posted seeded:', posted.status);
    } else console.log('  posted already exists');
}

fs.mkdirSync(OUT_DIR, { recursive: true });
console.log('→ opening All Products, then row Actions → Opening Stock');
await page.goto(`${BASE}/pos.products.all`, { waitUntil: 'networkidle2', timeout: 60000 });
await page.waitForFunction(() =>
    [...document.querySelectorAll('button')].some((b) => (b.textContent || '').trim() === 'Actions'),
    { timeout: 60000 }).catch(() => {});
await sleep(2000);

// open the Amoxicillin row's Actions menu → Opening Stock (DOM clicks —
// coordinate clicks get intercepted by the sticky header)
const opened = await page.evaluate(() => {
    const row = [...document.querySelectorAll('tr')].find((tr) => (tr.textContent || '').includes('Amoxicillin'));
    const btn = row && [...row.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === 'Actions');
    if (!btn) return 'no row';
    btn.scrollIntoView({ block: 'center', behavior: 'instant' });
    btn.click();
    return 'clicked';
});
console.log('  actions clicked:', opened);
await sleep(800);
const itemClicked = await page.evaluate(() => {
    const item = [...document.querySelectorAll('button, a')].find((e) => (e.textContent || '').trim() === 'Opening Stock' && e.offsetParent);
    if (!item) return 'no item';
    item.click();
    return 'ok';
});
console.log('  open via actions:', itemClicked);
await page.waitForFunction(() => document.body.innerText.includes('Opening Stock Entry'), { timeout: 30000 });
await sleep(2500);

// ── numbered field specs ───────────────────────────────────────────────
const F = [
    // s1 — header meta card
    { n: 1,  file: 's1', kind: 'label', text: 'Reference #' },
    { n: 2,  file: 's1', kind: 'label', text: 'Product' },
    { n: 3,  file: 's1', kind: 'label', text: 'Branch / Location' },
    { n: 4,  file: 's1', kind: 'label', text: 'Entry Date' },
    { n: 5,  file: 's1', kind: 'text',  text: 'Existing entries:', self: true },

    // s2 — line items table (annotate column headers + row controls)
    { n: 6,  file: 's2', kind: 'th',    text: 'Item' },
    { n: 7,  file: 's2', kind: 'th',    text: 'Qty' },
    { n: 8,  file: 's2', kind: 'th',    text: 'Unit Cost' },
    { n: 9,  file: 's2', kind: 'th',    text: 'Batch / Lot #' },
    { n: 10, file: 's2', kind: 'th',    text: 'Mfg Date' },
    { n: 11, file: 's2', kind: 'th',    text: 'Exp Date' },
    { n: 12, file: 's2', kind: 'th',    text: 'Subtotal' },
    { n: 13, file: 's2', kind: 'th',    text: 'Notes' },
    { n: 14, file: 's2', kind: 'sel',   sel: 'tbody tr button' },
    { n: 15, file: 's2', kind: 'sel',   sel: 'tbody tr td button.text-red-400' },
    { n: 16, file: 's2', kind: 'btn',   text: 'Add Line Item' },

    // s3 — notes + summary
    { n: 17, file: 's3', kind: 'legend', text: 'General Notes' },
    { n: 18, file: 's3', kind: 'rowval', text: 'Total Line Items' },
    { n: 19, file: 's3', kind: 'rowval', text: 'Total Quantity' },
    { n: 20, file: 's3', kind: 'rowval', text: 'Grand Total Value' },

    // s4 — action buttons
    { n: 21, file: 's4', kind: 'btn',    text: 'Cancel' },
    { n: 22, file: 's4', kind: 'btn',    text: 'Create Draft Opening Stock' },
    { n: 23, file: 's4', kind: 'btn',    text: 'Create Opening Stock' },

    // s5 — expired-stock confirmation modal (scoped to the overlay)
    { n: 24, file: 's5', kind: 'text',   text: 'Expiry date', within: '.fixed.inset-0.z-50', self: true },
    { n: 25, file: 's5', kind: 'btn',    text: 'Cancel', within: '.fixed.inset-0.z-50' },
    { n: 26, file: 's5', kind: 'btn',    text: 'Receive as expired', within: '.fixed.inset-0.z-50' },
];

const CLIPS = {
    s1: () => page.evaluate(() => {
        const lab = [...document.querySelectorAll('label')].find((e) => (e.textContent || '').includes('Reference #'));
        const card = lab && lab.closest('div.rounded-xl, div[class*="rounded-xl"]');
        const r = (card || lab).getBoundingClientRect();
        return { x: r.left, y: r.top, width: r.width, height: r.height };
    }),
    s2: () => page.evaluate(() => {
        const t = document.querySelector('table') || document.querySelector('.datatable-scroll');
        const n = t ? t.closest('div.rounded-xl, div[class*="rounded"], div[class*="border"]') || t.parentElement : null;
        const btn = [...document.querySelectorAll('button')].find((b) => (b.textContent || '').includes('Add Line Item'));
        if (!n) return null;
        const r1 = n.getBoundingClientRect();
        const r2 = btn ? btn.getBoundingClientRect() : r1;
        const x = Math.min(r1.left, r2.left), y = Math.min(r1.top, r2.top);
        return { x, y, width: Math.max(r1.right, r2.right) - x, height: Math.max(r1.bottom, r2.bottom) - y };
    }),
    s3: () => page.evaluate(() => {
        const leg = [...document.querySelectorAll('legend')].find((e) => (e.textContent || '').includes('General Notes'));
        const fs1 = leg && leg.closest('fieldset');
        const grid = fs1 && fs1.closest('div.grid');
        const r = (grid || fs1).getBoundingClientRect();
        return { x: r.left, y: r.top, width: r.width, height: r.height };
    }),
    s4: () => page.evaluate(() => {
        const b = [...document.querySelectorAll('button')].find((x) => (x.textContent || '').includes('Create Opening Stock'));
        const row = b && b.closest('div.flex');
        const r = (row || b).getBoundingClientRect();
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
                    const el = scope.querySelector(s.sel);
                    return el ? (s.wrap ? (el.closest('div.flex') || el.parentElement) : el) : null;
                }
                case 'label': {
                    const lab = byText(scope, 'label', s.text);
                    return lab ? lab.parentElement : null;
                }
                case 'th':
                    return byText(scope, 'th', s.text) || null;
                case 'text': {
                    const el = byText(scope, 'span, div, p', s.text);
                    return el ? (s.self ? el : el.parentElement) : null;
                }
                case 'rowval': {
                    // summary row: exact-match the label <span>, ring its flex row
                    const sp = [...scope.querySelectorAll('span')].find((e) => (e.textContent || '').trim() === s.text);
                    return sp ? (sp.closest('div.flex') || sp.parentElement) : null;
                }
                case 'btn':
                    return byText(scope, 'button', s.text) || null;
                case 'legend': {
                    const leg = byText(scope, 'legend', s.text);
                    return leg ? leg.closest('fieldset') : null;
                }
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

const scrollFor = async (clipFn, anchorY = 90) => {
    const rect = await clipFn();
    if (!rect) return null;
    // position the region inside the scrollable <main>
    await page.evaluate(({ r, anchorY }) => {
        const main = document.querySelector('main');
        const target = r.top + (main ? main.scrollTop : window.scrollY) - anchorY;
        (main || document.scrollingElement).scrollTo({ top: Math.max(0, target), behavior: 'instant' });
    }, { r: rect, anchorY });
    await sleep(400);
    return clipFn(); // re-measure after scroll
};

for (const key of ['s1', 's2', 's3', 's4']) {
    // s4 is the page-bottom action row: at max scroll it sits under the
    // fixed footer bar — hide the footer so the buttons are exposed
    if (key === 's4') {
        await page.evaluate(() => { const f = document.querySelector('footer'); if (f) f.dataset.docHidden = '1', f.style.display = 'none'; });
    }
    const rect = await scrollFor(CLIPS[key]);
    if (!rect) { console.log(`  ! ${key}: no rect`); continue; }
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
    if (key === 's4') {
        await page.evaluate(() => { const f = document.querySelector('footer[data-doc-hidden]'); if (f) { f.style.display = ''; delete f.dataset.docHidden; } });
    }
}

// ── s5: expired-stock confirmation modal ──────────────────────────────
// Add a line, give it a past expiry via the DateChooser, then try to post.
console.log('→ triggering expired-stock modal');
await page.evaluate(() => {
    const b = [...document.querySelectorAll('button')].find((x) => (x.textContent || '').includes('Add Line Item'));
    if (b) { b.scrollIntoView({ block: 'center', behavior: 'instant' }); b.click(); }
});
await sleep(700);
// qty on the last row
await page.evaluate(() => {
    const inputs = [...document.querySelectorAll('input[placeholder="0"]')].filter((i) => i.type === 'number');
    const last = inputs[inputs.length - 1];
    if (last) {
        const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set;
        setter.call(last, '15');
        last.dispatchEvent(new Event('input', { bubbles: true }));
    }
});
await sleep(400);
// open the last row's Exp Date chooser (button shows "Required" when empty)
const chooserOpened = await page.evaluate(() => {
    const btns = [...document.querySelectorAll('button')].filter((b) => (b.textContent || '').trim() === 'Required' && b.offsetParent);
    const b = btns[btns.length - 1];
    if (!b) return false;
    b.scrollIntoView({ block: 'center', behavior: 'instant' });
    b.click();
    return true;
});
console.log('  date chooser opened:', chooserOpened);
await sleep(700);
// year view → pick last year → day 15 (an expired date)
const yearOpened = await page.evaluate(() => {
    const y = [...document.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === String(new Date().getFullYear()) && b.offsetParent);
    if (!y) return false;
    y.click();
    return true;
});
await sleep(500);
const yearPicked = await page.evaluate(() => {
    const y = [...document.querySelectorAll('button')].find((b) => (b.textContent || '').trim() === String(new Date().getFullYear() - 1) && b.offsetParent);
    if (!y) return false;
    y.click();
    return true;
});
console.log('  year grid:', yearOpened, '→ last year picked:', yearPicked);
await sleep(600);
// picking a year lands on the month grid — pick a month, then a day
const monthPicked = await page.evaluate(() => {
    const m = [...document.querySelectorAll('button')].find((b) => /^Oct/.test((b.textContent || '').trim()) && b.offsetParent);
    if (!m) return false;
    m.click();
    return true;
});
console.log('  month picked:', monthPicked);
await sleep(600);
const picked = await page.evaluate(() => {
    const days = [...document.querySelectorAll('button')].filter((b) => (b.textContent || '').trim() === '15' && b.offsetParent && !b.disabled);
    const b = days[days.length - 1];
    if (!b) return false;
    b.click();
    return true;
});
console.log('  past day picked:', picked);
await sleep(600);
// click Create Opening Stock → server 422 receiving_expired → modal
await page.evaluate(() => {
    const b = [...document.querySelectorAll('button')].find((x) => (x.textContent || '').includes('Create Opening Stock'));
    if (b) b.click();
});
await page.waitForFunction(() => document.body.innerText.includes('Receiving expired stock'), { timeout: 20000 }).catch(() => console.log('  ! modal did not appear'));
await sleep(700);
{
    const rect = await page.evaluate(() => {
        const t = [...document.querySelectorAll('h2, h3, div')].find((e) => (e.textContent || '').trim() === 'Receiving expired stock');
        if (!t) return null;
        let n = t;
        for (let i = 0; i < 10 && n; i++) {
            if (n.className && /rounded/.test(String(n.className)) && n.getBoundingClientRect().width > 300) {
                const r = n.getBoundingClientRect();
                return { x: r.left, y: r.top, width: r.width, height: r.height };
            }
            n = n.parentElement;
        }
        return null;
    });
    if (rect) {
        await annotate(F.filter((f) => f.file === 's5'));
        await sleep(300);
        const pad = 34;
        await page.screenshot({
            path: path.join(OUT_DIR, 's5-expired-modal.png'),
            clip: { x: Math.max(0, rect.x - pad), y: Math.max(0, rect.y - pad), width: rect.width + pad * 2, height: rect.height + pad * 2 },
        });
        console.log('  s5-expired-modal.png');
        await clearOverlays();
    } else console.log('  ! modal rect not found');
}

await browser.close();
console.log('DONE');
