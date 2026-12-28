// Captures the boot launcher via CDP screencast (real compositor frames).
// Usage: node scripts/capture-launcher.mjs [outDir] [url] [seconds]
import { spawn } from 'node:child_process';
import { writeFileSync, mkdirSync } from 'node:fs';
import http from 'node:http';
import os from 'node:os';
import path from 'node:path';

const CHROME = 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe';
const OUT = process.argv[2] || 'C:\\Users\\USER\\launcher-frames\\cdp';
const TARGET = process.argv[3] || 'https://localhost/pay/';
const SECONDS = Number(process.argv[4] || 6);
const PORT = 9345;

mkdirSync(OUT, { recursive: true });

const chrome = spawn(CHROME, [
    '--headless=new',
    `--remote-debugging-port=${PORT}`,
    '--ignore-certificate-errors',
    '--disable-gpu',
    '--hide-scrollbars',
    '--window-size=1280,800',
    `--user-data-dir=${path.join(os.tmpdir(), 'cdp-launcher-' + Date.now())}`,
    'about:blank',
], { stdio: 'ignore' });

const getJson = (url) => new Promise((res, rej) => {
    http.get(url, (r) => { let d = ''; r.on('data', (c) => (d += c)); r.on('end', () => res(JSON.parse(d))); })
        .on('error', rej);
});

const targets = await (async () => {
    for (let i = 0; i < 60; i++) {
        try { return await getJson(`http://127.0.0.1:${PORT}/json/list`); }
        catch { await new Promise((r) => setTimeout(r, 250)); }
    }
    throw new Error('devtools endpoint never came up');
})();

const page = targets.find((t) => t.type === 'page');
const ws = new WebSocket(page.webSocketDebuggerUrl);
let seq = 0;
const pending = new Map();
const send = (method, params = {}) => new Promise((res) => {
    const id = ++seq;
    pending.set(id, (r) => {
        if (r === undefined) console.error(`CDP ${method}: no result (error response?)`);
        res(r);
    });
    ws.send(JSON.stringify({ id, method, params }));
});

const frames = [];
ws.onmessage = (e) => {
    const m = JSON.parse(e.data);
    if (m.id && pending.has(m.id)) { pending.get(m.id)(m.result); pending.delete(m.id); }
    else if (m.method === 'Page.screencastFrame') {
        frames.push({ data: m.params.data, ts: m.params.metadata?.timestamp ?? 0 });
        send('Page.screencastFrameAck', { sessionId: m.params.sessionId }).catch(() => {});
    }
};
await new Promise((r) => (ws.onopen = r));

const flags = process.argv.slice(5);
await send('Page.enable');
await send('Network.enable');
// flags: slow = 2s latency on every request; block = api/user fails;
// reduce-motion = prefers-reduced-motion: reduce
if (flags.includes('slow')) {
    await send('Network.emulateNetworkConditions', { offline: false, latency: 1500, downloadThroughput: 4000000, uploadThroughput: 1000000 });
}
if (flags.includes('block')) {
    await send('Network.setBlockedURLs', { urls: ['*api/user*'] });
}
if (flags.includes('reduce-motion')) {
    await send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-reduced-motion', value: 'reduce' }] });
}
if (flags.includes('native')) {
    // Pretend to be the Android shell — CapacitorCustomPlatform is the
    // core-supported hook: getPlatform() reads it, so isNativePlatform()
    // returns true through the real code path. Plugin calls fall back to
    // their web implementations automatically; the Plugins stubs cover
    // code paths that reach Capacitor.Plugins directly.
    await send('Page.addScriptToEvaluateOnNewDocument', {
        source: `window.CapacitorCustomPlatform = { name: 'android' };
window.Capacitor = window.Capacitor || {};
window.Capacitor.Plugins = Object.assign({
    Printer: { canPrint: async () => ({ value: false }) },
}, window.Capacitor.Plugins || {});`,
    });
}
await send('Page.navigate', { url: TARGET });
await send('Page.startScreencast', { format: 'png', maxWidth: 1280, maxHeight: 800, everyNthFrame: 2 });
await new Promise((r) => setTimeout(r, SECONDS * 1000));
await send('Page.stopScreencast').catch(() => {});

frames.forEach((f, i) => writeFileSync(path.join(OUT, `f${String(i).padStart(3, '0')}.png`), Buffer.from(f.data, 'base64')));
console.log(`captured ${frames.length} frames -> ${OUT}`);
// Fallback: grab one direct screenshot so a silent screencast still leaves evidence.
if (!frames.length) {
    const shot = await send('Page.captureScreenshot', { format: 'png' });
    if (shot?.data) {
        writeFileSync(path.join(OUT, 'direct.png'), Buffer.from(shot.data, 'base64'));
        console.log('direct screenshot -> direct.png');
    }
}
chrome.kill('SIGKILL');
setTimeout(() => process.exit(0), 500);
