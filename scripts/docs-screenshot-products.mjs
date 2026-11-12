/**
 * docs-screenshot-products.mjs — captures annotated screenshots of the
 * All Products listing page for the Documentation guide.
 *
 *   node scripts/docs-screenshot-products.mjs
 *
 * Requires scripts/.docs-demo.json (run `php scripts/seed-docs-demo.php`).
 * Writes annotated PNGs to resources/js/modules/admin/docs/products/.
 */
import puppeteer from 'puppeteer-core';
import fs from 'node:fs';
import path from 'node:path';

const BASE = 'https://localhost/pay';
const OUT_DIR = 'resources/js/modules/admin/docs/products';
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
    acceptInsecureCerts: true, // self-signed XAMPP cert on localhost
});
const page = await browser.newPage();
await page.emulateMediaFeatures([{ name: 'prefers-color-scheme', value: 'light' }]);
await page.evaluateOnNewDocument(() => {
    localStorage.setItem('theme', 'light');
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

// ── log in through the real form ───────────────────────────────────────
const hasEmailInput = await page.waitForSelector('input[type=email]', { timeout: 8000 }).then(() => true).catch(() => false);
if (hasEmailInput) {
    console.log('→ logging in as', M.user.email);
    await page.type('input[type=email]', M.user.email);
    await page.type('input[type=password]', M.user.password);
    await page.$eval('input[type=email]', (el) => el.closest('form').requestSubmit());
    await page.waitForFunction(
        () => !document.querySelector('input[type=email]'),
        { timeout: 30000 },
    ).catch(() => console.log('  ! login wait timed out — continuing anyway'));
    await sleep(2500);
} else {
    console.log('→ already inside the app (session alive)');
}
{
    const probe = await api('GET', `${BASE}/api/user`);
    if (probe.status !== 200) {
        console.log('  ! api/user probe failed:', probe.status, JSON.stringify(probe.json).slice(0, 200));
        throw new Error('not authenticated');
    }
    console.log('  session ok');
}

// Always land on the demo company — the product data lives there.
console.log('→ switching to demo company', M.company_id);
{
    const sw = await api('POST', `${BASE}/api/company/switch/${M.company_id}`);
    if (sw.status >= 400) throw new Error(`company switch failed: ${sw.status} ${JSON.stringify(sw.json)}`);
}

fs.mkdirSync(OUT_DIR, { recursive: true });
console.log('→ opening All Products page');
await page.goto(`${BASE}/pos.products.all`, { waitUntil: 'networkidle2', timeout: 60000 });

// Wait for a loaded table — real product names + the Actions column.
for (const probe of [
    () => document.body.innerText.includes('All Products'),
    () => [...document.querySelectorAll('button')].some((b) => (b.textContent || '').trim() === 'Actions'),
    () => document.body.innerText.includes('Records per page') || document.body.innerText.includes('Showing'),
]) {
    await page.waitForFunction(probe, { timeout: 60000 }).catch(() => console.log('  ! wait probe timed out'));
}
await sleep(2500);

// Make sure the table's filter section is expanded (fields visible).
await page.evaluate(() => {
    const hdrs = [...document.querySelectorAll('h3, h2, button, span, div')];
    const f = hdrs.find((el) => (el.textContent || '').trim() === 'Filters');
    if (!f) return;
    const sec = f.closest('div');
    const hasFields = sec && [...sec.querySelectorAll('button, input, select')].some((el) => {
        const r = el.getBoundingClientRect();
        return r.height > 20 && r.y > f.getBoundingClientRect().bottom;
    });
    if (!hasFields) (f.closest('button') || f).click();
});
await sleep(500);

// whole-page context shot
await page.screenshot({ path: path.join(OUT_DIR, '00-full.png'), fullPage: true });
console.log('  00-full.png');

// ── helpers ────────────────────────────────────────────────────────────
const highlight = async (el, file) => {
    await page.evaluate((node) => {
        const h = node.getBoundingClientRect().height;
        node.scrollIntoView({ block: h > window.innerHeight * 0.75 ? 'start' : 'center', behavior: 'instant' });
        if (h > window.innerHeight * 0.75) window.scrollBy(0, -8);
    }, el);
    await sleep(250);
    const box = await el.boundingBox();
    if (!box) { console.log(`  ! ${file}: no bounding box`); return false; }
    await page.evaluate((b) => {
        document.getElementById('__docs_hl')?.remove();
        const pad = 8;
        const o = document.createElement('div');
        o.id = '__docs_hl';
        o.style.cssText = `position:fixed;left:${b.x - pad}px;top:${b.y - pad}px;width:${b.width + pad * 2}px;height:${b.height + pad * 2}px;border:4px solid #f43f5e;border-radius:14px;box-shadow:0 0 0 5px rgba(244,63,94,.20),0 0 26px rgba(244,63,94,.45);pointer-events:none;z-index:2147483647;`;
        document.body.appendChild(o);
    }, box);
    await sleep(120);
    await page.screenshot({ path: path.join(OUT_DIR, `${file}.png`) });
    await page.evaluate(() => document.getElementById('__docs_hl')?.remove());
    console.log(`  ${file}.png`);
    return true;
};

const evalHandle = (fn, arg) => page.evaluateHandle(fn, arg);

// 01 — page header: "Products" title + subtitle + Add Product button
{
    const el = await evalHandle(() => {
        const h = [...document.querySelectorAll('h2')].find((e) => (e.textContent || '').trim() === 'Products');
        return h ? h.parentElement.parentElement : null; // flex row: title block + Add Product button
    });
    if (!(await el.asElement())) console.log('  ! 01-header: not found');
    else await highlight(el, '01-header');
}

// 02 — tabs strip (the <nav> holding the tab buttons)
{
    const el = await evalHandle(() => {
        const btn = [...document.querySelectorAll('button')].find((e) => (e.textContent || '').trim() === 'All Products');
        return btn ? btn.closest('nav')?.parentElement : null;
    });
    if (!(await el.asElement())) console.log('  ! 02-tabs: not found');
    else await highlight(el, '02-tabs');
}

// 03 — the All Products inner header (title + its Add Product button)
{
    const el = await evalHandle(() => {
        const h = [...document.querySelectorAll('h2')].find((e) => (e.textContent || '').trim() === 'All Products');
        return h ? h.parentElement.parentElement : null; // header div inside AllProductsPage
    });
    if (!(await el.asElement())) console.log('  ! 03-inner-header: not found');
    else await highlight(el, '03-inner-header');
}

// 04 — Filters section inside the products table card (Type + Status)
{
    const el = await evalHandle(() => {
        const cand = [...document.querySelectorAll('h3, h2, button, span, div')];
        const f = cand.find((el) => (el.textContent || '').replace(/\s+/g, ' ').trim() === 'Filters');
        if (!f) return null;
        // FilterDropdown section variant — walk up to the bordered section box
        let node = f;
        for (let i = 0; i < 6 && node; i++) {
            if (node.className && /rounded|border/.test(String(node.className)) && node.querySelector('button, input, select')) return node;
            node = node.parentElement;
        }
        return f.parentElement;
    });
    if (!(await el.asElement())) console.log('  ! 04-filters: not found');
    else await highlight(el, '04-filters');
}

// 05 — toolbar row (search + All Locations + Columns + export icons)
{
    const el = await evalHandle(() => {
        const search = document.querySelector('input[placeholder*="Search products"], input[placeholder*="SKU"]');
        if (!search) return null;
        let node = search;
        for (let i = 0; i < 8 && node; i++) {
            const r = node.getBoundingClientRect();
            if (node.querySelectorAll('button').length >= 4 && r.width > 600) return node;
            node = node.parentElement;
        }
        return search.parentElement;
    });
    if (!(await el.asElement())) console.log('  ! 05-toolbar: not found');
    else await highlight(el, '05-toolbar');
}

// 06 — the table body (headers + rows region)
{
    const el = await evalHandle(() => document.querySelector('.datatable-scroll'));
    if (!(await el.asElement())) console.log('  ! 06-table: not found');
    else await highlight(el, '06-table');
}

// 07 — row Actions dropdown, open on the first row
{
    const clicked = await page.evaluate(() => {
        const b = [...document.querySelectorAll('button')].find((e) => (e.textContent || '').trim() === 'Actions' && e.offsetParent);
        if (!b) return false;
        b.scrollIntoView({ block: 'center', behavior: 'instant' });
        b.click();
        return true;
    });
    if (!clicked) {
        console.log('  ! 07-actions: no Actions button');
    } else {
        await sleep(400);
        const menu = await evalHandle(() => {
            const m = [...document.querySelectorAll('div')].filter((d) =>
                d.className && /min-w-\[11rem\]/.test(String(d.className)) && d.querySelector('button'));
            return m[m.length - 1] || null;
        });
        if (!(await menu.asElement())) console.log('  ! 07-actions: menu not found');
        else await highlight(menu, '07-actions-menu');
        await page.keyboard.press('Escape');
        await sleep(200);
    }
}

// 08 — Columns visibility dropdown, opened
{
    const btn = await page.evaluateHandle(() => {
        return [...document.querySelectorAll('button')].find((b) => (b.textContent || '').trim().startsWith('Columns')) || null;
    });
    if (!(await btn.asElement())) {
        console.log('  ! 08-columns: button not found');
    } else {
        await page.evaluate((b) => b.scrollIntoView({ block: 'center', behavior: 'instant' }), btn);
        await sleep(200);
        await btn.click();
        await sleep(400);
        const menu = await evalHandle(() => {
            const m = [...document.querySelectorAll('div')].filter((d) =>
                d.className && /fixed/.test(String(d.className)) && (d.textContent || '').includes('Toggle columns'));
            return m[0] || null;
        });
        if (!(await menu.asElement())) console.log('  ! 08-columns: menu not found');
        else await highlight(menu, '08-columns-menu');
        // close the dropdown — the Columns button toggles it
        await btn.click();
        await sleep(300);
    }
}

// 09 — pagination bar (Records per page + Showing + page buttons)
{
    const el = await evalHandle(() => {
        const s = [...document.querySelectorAll('span, div')].find((e) =>
            (e.textContent || '').trim() === 'Records per page');
        if (!s) return null;
        let node = s;
        for (let i = 0; i < 8 && node; i++) {
            if ((node.textContent || '').includes('Showing') && node.getBoundingClientRect().width > 500) return node;
            node = node.parentElement;
        }
        return s.parentElement;
    });
    if (!(await el.asElement())) console.log('  ! 09-pagination: not found');
    else await highlight(el, '09-pagination');
}

// 10 — delete confirmation modal (opened via the first row's Actions → Delete)
{
    const clicked = await page.evaluate(() => {
        const b = [...document.querySelectorAll('button')].find((e) => (e.textContent || '').trim() === 'Actions' && e.offsetParent);
        if (!b) return false;
        b.scrollIntoView({ block: 'center', behavior: 'instant' });
        b.click();
        return true;
    });
    if (clicked) {
        await sleep(400);
        const del = await page.evaluateHandle(() =>
            [...document.querySelectorAll('div button, div a')].find((e) => (e.textContent || '').trim() === 'Delete' && e.offsetParent) || null);
        if (await del.asElement()) {
            await page.evaluate((el) => el.click(), del);
            await sleep(600);
            const modal = await evalHandle(() => {
                const t = [...document.querySelectorAll('h2, h3, p')].find((e) => (e.textContent || '').trim() === 'Delete Product');
                if (!t) return null;
                let n = t;
                for (let i = 0; i < 8 && n; i++) {
                    if (n.className && /rounded/.test(String(n.className)) && n.getBoundingClientRect().width > 300) return n;
                    n = n.parentElement;
                }
                return t.parentElement;
            });
            if (!(await modal.asElement())) console.log('  ! 10-delete: modal not found');
            else await highlight(modal, '10-delete-modal');
            // cancel out
            const cancel = await page.evaluateHandle(() =>
                [...document.querySelectorAll('button')].find((e) => (e.textContent || '').trim() === 'Cancel') || null);
            if (await cancel.asElement()) await cancel.click();
        } else {
            console.log('  ! 10-delete: Delete menu item not found');
        }
    }
}

await browser.close();
console.log('DONE');
