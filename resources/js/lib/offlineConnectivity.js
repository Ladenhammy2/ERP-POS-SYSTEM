/**
 * Offline POS — connectivity heartbeat.
 *
 * navigator.onLine only detects link loss, not server reachability — a
 * dead API behind live Wi-Fi still reports "online". The real signal is a
 * cheap authenticated probe (api/ping): ONLINE only while probes succeed.
 *
 *  - probe every PROBE_MS while online, every RECOVER_MS while offline
 *    (faster recovery detection without hammering a dead server)
 *  - an immediate probe fires on the window 'online' event and on demand
 *  - state flips emit 'pos:connectivity' (detail.online) so React and the
 *    api adapter share one source of truth
 */

import axios from 'axios';

const PROBE_MS = 15000;
const RECOVER_MS = 5000;
const PROBE_TIMEOUT = 4000;

let online = navigator.onLine !== false;
let timer = null;
let probing = false;
let started = false;

function emit() {
    window.dispatchEvent(new CustomEvent('pos:connectivity', { detail: { online } }));
}

function setOnline(next) {
    if (online === next) return;
    online = next;
    emit();
    schedule(); // probe cadence differs per state
}

async function probe() {
    if (probing) return;
    probing = true;
    try {
        await axios.get('api/ping', { timeout: PROBE_TIMEOUT });
        setOnline(true);
    } catch (err) {
        // A 401/403 means the server IS reachable — the session is dead,
        // not the network. Only network/5xx failures mean offline.
        const status = err?.response?.status;
        if (status && status < 500) {
            setOnline(true);
        } else {
            setOnline(false);
        }
    } finally {
        probing = false;
    }
}

function schedule() {
    clearTimeout(timer);
    timer = setTimeout(async () => {
        await probe();
        schedule();
    }, online ? PROBE_MS : RECOVER_MS);
}

export function startConnectivity() {
    if (started) return;
    started = true;
    window.addEventListener('online', () => { probe(); });
    window.addEventListener('offline', () => { setOnline(false); });
    schedule();
    probe(); // immediate first probe — don't trust the initial guess
}

export function stopConnectivity() {
    started = false;
    clearTimeout(timer);
}

/** Synchronous read of the last probed state (for the api adapter). */
export function isOnline() {
    return online;
}

/** Force a probe; resolves to the resulting online flag. */
export async function probeNow() {
    await probe();
    return online;
}
