/**
 * docs-screenshot.mjs — drives the demo company through real transactions
 * via the HTTP API, then captures annotated POS Dashboard screenshots.
 *
 *   node scripts/docs-screenshot.mjs            # seed transactions + shots
 *   node scripts/docs-screenshot.mjs --shots    # shots only (data exists)
 *
 * Requires scripts/.docs-demo.json (run `php scripts/seed-docs-demo.php`).
 * Writes annotated PNGs to resources/js/modules/admin/docs/pos/.
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';

const BASE = 'https://localhost/pay';
const OUT_DIR = 'resources/js/modules/admin/docs/pos';
const SHOTS_ONLY = process.argv.includes('--shots');
const CHROME = [
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
].find((p) => fs.existsSync(p));

const M = JSON.parse(fs.readFileSync('scripts/.docs-demo.json', 'utf8'));
const P = M.products; // sku -> {id,name,cost,price,reorder_level}
const S = M.supplier_ids;
const C = M.customer_ids;

// Local-date helpers — never toISOString (UTC shifts near midnight).
const day = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const D = (back) => { const d = new Date(); d.setDate(d.getDate() - back); return day(d); };
const F = (fwd) => { const d = new Date(); d.setDate(d.getDate() + fwd); return day(d); };

// ── transaction dataset ────────────────────────────────────────────────
// exp = days-until-expiry assigned to the GRN batch; pay full|half|none.
const POS = [
    { s: 0, date: D(26), pay: 'full', items: [{ sku: 'PCM-500', qty: 200, exp: 400 }, { sku: 'IBU-400', qty: 150, exp: 380 }] },
    { s: 1, date: D(22), pay: 'full', items: [{ sku: 'AMX-250', qty: 80, exp: 365 }, { sku: 'CS-100', qty: 60, exp: 6 }] },
    { s: 2, date: D(19), pay: 'half', items: [{ sku: 'VTC-1000', qty: 50, exp: 25 }, { sku: 'MVT-30', qty: 40, exp: 300 }] },
    { s: 3, date: D(15), pay: 'full', items: [{ sku: 'INS-100', qty: 30, exp: 13 }, { sku: 'ANT-500', qty: 25, exp: 400 }] },
    { s: 4, date: D(11), pay: 'none', items: [{ sku: 'ORS-50', qty: 10, exp: 200 }, { sku: 'FM-50', qty: 20, exp: 300 }] },
    { s: 0, date: D(7), pay: 'full', items: [{ sku: 'PCM-500', qty: 100, exp: 420 }, { sku: 'IBU-400', qty: 80, exp: 390 }] },
    { s: 1, date: D(3), pay: 'none', items: [{ sku: 'AMX-250', qty: 50, exp: 330 }], receive: 30 },
    { s: 2, date: D(0), pay: 'full', items: [{ sku: 'CS-100', qty: 40, exp: 60 }, { sku: 'ORS-50', qty: 30, exp: 210 }] },
];

const SALES = [
    { c: 0, date: D(25), items: [{ sku: 'PCM-500', q: 30 }, { sku: 'IBU-400', q: 20 }], pay: 'full' },
    { c: 1, date: D(24), items: [{ sku: 'AMX-250', q: 15 }, { sku: 'CS-100', q: 10 }], pay: 'full' },
    { c: 2, date: D(22), items: [{ sku: 'VTC-1000', q: 8 }, { sku: 'MVT-30', q: 6 }], pay: 'full' },
    { c: 3, date: D(21), items: [{ sku: 'INS-100', q: 6 }, { sku: 'ANT-500', q: 5 }], pay: 'half' },
    { c: 0, date: D(19), items: [{ sku: 'PCM-500', q: 40 }], pay: 'full' },
    { c: 4, date: D(17), items: [{ sku: 'ORS-50', q: 12 }, { sku: 'FM-50', q: 20 }], pay: 'full' },
    { c: 1, date: D(15), items: [{ sku: 'AMX-250', q: 20 }, { sku: 'ANT-500', q: 13 }], pay: 'none' },
    { c: 2, date: D(13), items: [{ sku: 'MVT-30', q: 10 }, { sku: 'VTC-1000', q: 6 }], pay: 'full' },
    { c: 0, date: D(11), items: [{ sku: 'PCM-500', q: 35 }, { sku: 'CS-100', q: 12 }], pay: 'full' },
    { c: 5, date: D(9), items: [{ sku: 'INS-100', q: 10 }], pay: 'full' },
    { c: 3, date: D(8), items: [{ sku: 'IBU-400', q: 25 }, { sku: 'PCM-500', q: 20 }], pay: 'half' },
    { c: 1, date: D(6), items: [{ sku: 'CS-100', q: 15 }, { sku: 'ORS-50', q: 15 }], pay: 'full' },
    { c: 0, date: D(4), items: [{ sku: 'AMX-250', q: 12 }, { sku: 'PCM-500', q: 25 }], pay: 'full' },
    { c: null, date: D(2), items: [{ sku: 'INS-100', q: 8 }, { sku: 'MVT-30', q: 2 }], pay: 'full' },
    { c: 6, date: D(2), items: [{ sku: 'MVT-30', q: 5 }, { sku: 'VTC-1000', q: 4 }], pay: 'none' },
    // Today — fills the "Today's Overview" cards.
    { c: 0, date: D(0), items: [{ sku: 'PCM-500', q: 20 }, { sku: 'IBU-400', q: 10 }], pay: 'full' },
    { c: 1, date: D(0), items: [{ sku: 'AMX-250', q: 8 }, { sku: 'CS-100', q: 6 }], pay: 'full' },
    { c: null, date: D(0), items: [{ sku: 'PCM-500', q: 2 }, { sku: 'VTC-1000', q: 1 }], pay: 'full' },
    { c: 2, date: D(0), items: [{ sku: 'INS-100', q: 2 }, { sku: 'ANT-500', q: 3 }], pay: 'half' },
];

// ── screenshot plan: heading text -> enclosing card/section ────────────
const SHOTS = [
    { file: '01-filters', text: 'Filters', exact: false, scope: 'card' },
    { file: '02-today-kpis', text: "Today's Overview", exact: false, scope: 'section' },
    { file: '03-sales-kpis', text: 'Sales', exact: true, scope: 'section' },
    { file: '04-purchases-kpis', text: 'Purchases', exact: true, scope: 'section' },
    { file: '05-sales-trend', text: "This Month's Sales", exact: false, scope: 'card' },
    { file: '06-top-customers', text: 'Top 5 Customers', exact: false, scope: 'card' },
    { file: '07-top-suppliers', text: 'Top 5 Suppliers', exact: false, scope: 'card' },
    { file: '08-recent-sales', text: 'Recent Sales', exact: false, scope: 'card' },
    { file: '09-recent-purchases', text: 'Recent Purchases', exact: false, scope: 'card' },
    { file: '10-reorder-alerts', text: 'Stock Reorder Alerts', exact: false, scope: 'card' },
    { file: '11-expiry-alerts', text: 'Expiry Alerts', exact: false, scope: 'card' },
];

const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

const browser = await puppeteer.launch({
    executablePath: CHROME,
    headless: true,
    defaultViewport: { width: 1440, height: 900, deviceScaleFactor: 1.5 },
    args: ['--force-device-scale-factor=1'],
    acceptInsecureCerts: true, // self-signed XAMPP cert on localhost
});
const page = await browser.newPage();
await page.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'light' }]);
// Force light theme + collapse the sidebar so the content column is wide.
await page.evaluateOnNewDocument(() => {
    localStorage.setItem('theme', 'light');
    localStorage.setItem('sidebar-collapsed', '1');
});

console.log('→ open login page');
await page.goto(BASE, { waitUntil: 'networkidle2', timeout: 60000 });
await sleep(1500);

const api = (method, url, body) => page.evaluate(async ({ method, url, body }) => {
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '');
    const res = await fetch(url, {
        method,
        headers: {
            'Content-Type': 'application/json',
            'X-XSRF-TOKEN': xsrf,
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    let json = null;
    try { json = await res.json(); } catch { /* non-json */ }
    return { status: res.status, json };
}, { method, url, body });

// ── log in through the real form (or reuse a live session) ────────────
const hasEmailInput = await page.waitForSelector('input[type=email]', { timeout: 8000 }).then(() => true).catch(() => false);
if (hasEmailInput) {
    console.log('→ logging in as', M.user.email);
    // log the api/login response directly so failures are visible
    page.on('response', (res) => {
        if (res.url().includes('/api/login')) {
            res.text().then((t) => console.log(`  api/login -> ${res.status()}: ${t.slice(0, 250)}`)).catch(() => {});
        }
    });
    await page.type('input[type=email]', M.user.email);
    await page.type('input[type=password]', M.user.password);
    await page.$eval('input[type=email]', (el) => el.closest('form').requestSubmit());
    await page.waitForFunction(
        () => !document.querySelector('input[type=email]'),
        { timeout: 30000 },
    ).catch(() => console.log('  ! login wait timed out — continuing anyway'));
    await sleep(2500);
    await page.screenshot({ path: 'scripts/.after-login.png' });
} else {
    console.log('→ already inside the app (session alive)');
}
// sanity: the session must reach the API
{
    const probe = await api('GET', `${BASE}/api/user`);
    if (probe.status !== 200) {
        console.log('  ! api/user probe failed:', probe.status, JSON.stringify(probe.json).slice(0, 200));
        throw new Error('not authenticated');
    }
    console.log('  session ok for', probe.json?.data?.email || probe.json?.email || '(user)');
}

// Always land on the demo company — the dashboard data lives there.
console.log('→ switching to demo company', M.company_id);
{
    const sw = await api('POST', `${BASE}/api/company/switch/${M.company_id}`);
    if (sw.status >= 400) throw new Error(`company switch failed: ${sw.status} ${JSON.stringify(sw.json)}`);
}

if (!SHOTS_ONLY) {
    // ── purchase orders → GRNs (with batches) → payments ───────────────
    let r;
    let batchSeq = 1;
    for (const [i, po] of POS.entries()) {
        r = await api('POST', `${BASE}/api/purchase-orders`, {
            supplier_id: S[po.s],
            order_date: po.date,
            status: 'ORDERED',
            items: po.items.map((it) => ({
                product_id: P[it.sku].id,
                ordered_qty: it.qty,
                unit_cost: P[it.sku].cost,
                discount_type: 'NONE',
                discount_value: 0,
                tax_rate: 0,
            })),
        });
        if (r.status !== 201 && r.status !== 200) {
            console.log(`  ! PO ${i + 1} failed (${r.status})`, JSON.stringify(r.json).slice(0, 300));
            continue;
        }
        const poId = r.json.data.id;
        const items = r.json.data.items || [];
        const total = po.items.reduce((sum, it) => sum + it.qty * P[it.sku].cost, 0);

        // Receive via GRN — creates batches + stock.
        const grnItems = items.map((it) => {
            const def = po.items.find((x) => P[x.sku].id === it.product_id);
            return {
                po_item_id: it.id,
                product_id: it.product_id,
                receiving_now: po.receive ?? it.ordered_qty,
                gross_unit_cost: def ? P[def.sku].cost : it.unit_cost,
                discount_type: 'NONE',
                discount_value: 0,
                batch_no: `B-${day(new Date()).replaceAll('-', '')}-${String(batchSeq++).padStart(3, '0')}`,
                expiry_date: F(def?.exp ?? 365),
            };
        });
        const receivedTotal = grnItems.reduce((sum, it) => sum + it.receiving_now * it.gross_unit_cost, 0);
        const payAmt = po.pay === 'full' ? receivedTotal : po.pay === 'half' ? receivedTotal / 2 : 0;
        r = await api('POST', `${BASE}/api/grns`, {
            purchase_order_id: poId,
            supplier_id: S[po.s],
            received_date: po.date,
            items: grnItems,
            payment: payAmt > 0
                ? { enabled: true, method: 'BANK_TRANSFER', amount: payAmt, date: po.date }
                : { enabled: false },
        });
        console.log(`  PO #${poId} ${r.status === 201 || r.status === 200 ? 'received' : 'GRN FAILED ' + r.status} ${r.status >= 400 ? JSON.stringify(r.json).slice(0, 250) : ''}`);
        await sleep(120);
    }

    // ── sales ──────────────────────────────────────────────────────────
    for (const [i, sale] of SALES.entries()) {
        const total = sale.items.reduce((sum, it) => sum + it.q * P[it.sku].price, 0);
        const payment = sale.pay === 'none'
            ? { enabled: false }
            : { enabled: true, method: 'BANK_TRANSFER', amount: sale.pay === 'full' ? total : total / 2, date: sale.date };
        r = await api('POST', `${BASE}/api/sales`, {
            customer_id: sale.c === null ? null : C[sale.c],
            sale_date: sale.date,
            price_type: 'retail',
            status: 'COMPLETED',
            items: sale.items.map((it) => ({
                product_id: P[it.sku].id,
                quantity: it.q,
                unit_price: P[it.sku].price,
                discount_type: 'NONE',
                discount_value: 0,
                tax_rate: 0,
            })),
            payment,
        });
        console.log(`  sale ${i + 1}/${SALES.length} ${r.status === 201 || r.status === 200 ? 'ok' : 'FAILED ' + r.status} ${r.status >= 400 ? JSON.stringify(r.json).slice(0, 250) : ''}`);
        await sleep(120);
    }
}

// ── screenshot pass ────────────────────────────────────────────────────
fs.mkdirSync(OUT_DIR, { recursive: true });
console.log('→ opening POS Dashboard');
await page.goto(`${BASE}/pos.home`, { waitUntil: 'networkidle2', timeout: 60000 });

// Wait until every widget has rendered real content — not just the shell:
//   • KPI cards: "Today's Sales" label only exists after stats resolve
//   • tables: an INV- invoice number means Recent Sales rows arrived
//   • filter strip: "Loading…" placeholders are gone
for (const probe of [
    () => document.body.innerText.includes("Today's Sales"),
    () => /INV-\d/.test(document.body.innerText),
    () => /PO-\d/.test(document.body.innerText),
    () => !document.body.innerText.includes('Loading…'),
]) {
    await page.waitForFunction(probe, { timeout: 60000 }).catch(() => console.log('  ! wait probe timed out'));
}
await sleep(3500); // apexchart draw animations

// whole-page context shot
await page.screenshot({ path: path.join(OUT_DIR, '00-full.png'), fullPage: true });
console.log('  00-full.png');

const findSection = ({ text, exact, scope }) => page.evaluateHandle(({ text, exact, scope }) => {
    const visible = (el) => el.offsetParent !== null;
    const match = (el) => {
        const t = (el.textContent || '').replace(/\s+/g, ' ').trim();
        return exact ? t === text : t.startsWith(text);
    };
    // Prefer real headings — a loose span/button whose text merely starts
    // with the label can sit in an ancestor far wider than the target card.
    const headings = [...document.querySelectorAll('h2, h3')].filter((el) => visible(el) && match(el));
    const hit = headings[0]
        || [...document.querySelectorAll('button, span')].find((el) => visible(el) && match(el));
    if (!hit) return null;
    return scope === 'card' ? hit.closest('.rounded-xl') : hit.parentElement;
}, { text, exact, scope });

for (const shot of SHOTS) {
    const el = await findSection(shot);
    if (!el || !(await el.asElement())) {
        console.log(`  ! ${shot.file}: section "${shot.text}" not found`);
        continue;
    }
    // Elements taller than the viewport would clip their own header at
    // 'center' — anchor tall cards to the top so the title stays visible.
    await page.evaluate((node) => {
        const h = node.getBoundingClientRect().height;
        node.scrollIntoView({ block: h > window.innerHeight * 0.75 ? 'start' : 'center', behavior: 'instant' });
        if (h > window.innerHeight * 0.75) window.scrollBy(0, -8);
    }, el);
    await sleep(250);
    const box = await el.boundingBox();
    if (!box) {
        console.log(`  ! ${shot.file}: no bounding box`);
        continue;
    }
    if (box.width > 1100) console.log(`  ? ${shot.file}: wide box ${Math.round(box.width)}x${Math.round(box.height)} — check the highlight`);
    await page.evaluate((b) => {
        document.getElementById('__docs_hl')?.remove();
        const pad = 8;
        const o = document.createElement('div');
        o.id = '__docs_hl';
        o.style.cssText = `position:fixed;left:${b.x - pad}px;top:${b.y - pad}px;width:${b.width + pad * 2}px;height:${b.height + pad * 2}px;border:4px solid #f43f5e;border-radius:14px;box-shadow:0 0 0 5px rgba(244,63,94,.20),0 0 26px rgba(244,63,94,.45);pointer-events:none;z-index:2147483647;`;
        document.body.appendChild(o);
    }, box);
    await sleep(120);
    await page.screenshot({ path: path.join(OUT_DIR, `${shot.file}.png`) });
    await page.evaluate(() => document.getElementById('__docs_hl')?.remove());
    console.log(`  ${shot.file}.png`);
}

await browser.close();
console.log('DONE');
