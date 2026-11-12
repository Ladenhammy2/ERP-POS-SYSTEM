/**
 * Offline POS — IndexedDB schema (Dexie).
 *
 * One store per concern; every write is scoped by `scope` (company+branch+
 * user) so data from another tenant/location/session never leaks across a
 * company switch on the same device:
 *
 *  products    — sellable catalog snapshot (search-products shape)
 *  customers   — customer snapshot (balance/limit as-of snapshot time)
 *  meta        — config blobs: tax rates, payment accounts, register, …
 *  outbox      — append-only mutation queue, drained in order at sync
 *  holds       — offline held sales (never leaves this device)
 *  kv          — device id, ref counter, drawdowns, unlock hash
 */

import Dexie from 'dexie';

export const offlineDb = new Dexie('pos_offline');

offlineDb.version(1).stores({
    products: '[scope+id], scope, id, name, sku, barcode',
    customers: '[scope+id], scope, id, name, code',
    meta: 'key',
    outbox: '++seq, scope, status, type',
    holds: '[scope+id], scope, id',
    kv: 'key',
});

/** Tenant+location+actor key — scopes every snapshot row. */
export function currentScope() {
    const meta = window.__offlineScope;
    return meta || 'unknown';
}

export function setScope({ companyId, branchId, userId }) {
    window.__offlineScope = `c${companyId ?? 0}:b${branchId ?? 'all'}:u${userId ?? 0}`;
    return window.__offlineScope;
}

/** Read the scope embedded in the last catalog/meta snapshot. */
export async function storedScope() {
    const row = await offlineDb.kv.get('scope');
    return row?.value || null;
}

export async function rememberScope(scope) {
    await offlineDb.kv.put({ key: 'scope', value: scope });
}

let deviceIdPromise = null;

/**
 * Stable per-device id used in provisional refs (OFF-{device}-{n}).
 * Stored unencrypted — it identifies a terminal, not a person.
 */
export function deviceId() {
    if (!deviceIdPromise) {
        deviceIdPromise = (async () => {
            const row = await offlineDb.kv.get('device_id');
            if (row?.value) return row.value;
            const id = (crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random()}`).slice(0, 8);
            await offlineDb.kv.put({ key: 'device_id', value: id });
            return id;
        })();
    }
    return deviceIdPromise;
}
