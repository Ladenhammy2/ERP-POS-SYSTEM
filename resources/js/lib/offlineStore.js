/**
 * Offline POS — catalog snapshot + local reads.
 *
 * While online the terminal mirrors everything it needs into IndexedDB;
 * while offline the api adapter serves the same response shapes from here.
 *
 * Snapshot data is a point-in-time copy — the server stays authoritative:
 * prices/taxes/stock shown offline are what they were at snapshot time and
 * are re-validated server-side when the outbox syncs.
 */

import axios from 'axios';
import { offlineDb, currentScope, deviceId, rememberScope } from './offlineDb';

/** Persist a fresh snapshot. Replaces the whole scoped product/customer set. */
export async function refreshCatalog({ branchId } = {}) {
    const params = branchId !== undefined && branchId !== null ? { branch_id: branchId } : {};
    const res = await axios.get('api/pos/offline-catalog', { params });
    const d = res.data.data;
    const scope = currentScope();
    const now = Date.now();

    await offlineDb.transaction('rw', [offlineDb.products, offlineDb.customers, offlineDb.meta, offlineDb.kv], async () => {
        await offlineDb.products.where('scope').equals(scope).delete();
        await offlineDb.customers.where('scope').equals(scope).delete();

        await offlineDb.products.bulkPut((d.products || []).map((p) => ({ ...p, scope })));
        await offlineDb.customers.bulkPut((d.customers || []).map((c) => ({ ...c, scope })));

        for (const key of ['tax_rates', 'payment_accounts', 'payment_method_defaults', 'register', 'loyalty']) {
            await offlineDb.meta.put({ key: `${scope}:${key}`, value: d[key], at: now });
        }
        await offlineDb.meta.put({ key: `${scope}:branch_id`, value: d.branch_id, at: now });
        await offlineDb.meta.put({ key: `${scope}:catalog_at`, value: d.generated_at, at: now });
        await rememberScope(scope);
    });

    return d;
}

/** Cache auxiliary payloads the terminal already fetched (branches,
 *  categories, company settings, user) so they survive offline. */
export async function cacheMeta(key, value) {
    await offlineDb.meta.put({ key: `${currentScope()}:${key}`, value, at: Date.now() });
}

export async function readMeta(key) {
    const row = await offlineDb.meta.get(`${currentScope()}:${key}`);
    return row?.value ?? null;
}

export async function catalogAge() {
    const row = await offlineDb.meta.get(`${currentScope()}:catalog_at`);
    return row?.value ?? null;
}

export async function hasSnapshot() {
    return (await offlineDb.products.where('scope').equals(currentScope()).limit(1).count()) > 0;
}

// ─── Local search (mirrors api/sales/search-products) ────────────────────────

export async function searchProductsLocal(search) {
    const q = String(search || '').trim().toLowerCase();
    if (!q) return [];
    const scope = currentScope();
    const rows = await offlineDb.products.where('scope').equals(scope).toArray();
    const matches = rows.filter((p) =>
        (p.name || '').toLowerCase().includes(q)
        || (p.sku || '').toLowerCase().includes(q)
        || (p.barcode || '').toLowerCase().includes(q));
    return matches.slice(0, 50);
}

export async function productByBarcode(code) {
    const c = String(code || '').trim();
    if (!c) return null;
    const scope = currentScope();
    return (await offlineDb.products.where('scope').equals(scope).toArray())
        .find((p) => p.barcode === c || p.sku === c) || null;
}

export async function getProductLocal(id) {
    const row = await offlineDb.products.get([currentScope(), Number(id)]);
    return row || null;
}

// ─── Grid mirror (mirrors api/products for the browse grid) ──────────────────

export async function productsPage({ page = 1, per_page = 200, category_id } = {}) {
    const scope = currentScope();
    let rows = await offlineDb.products.where('scope').equals(scope).toArray();
    rows = rows.filter((p) => p.is_active !== false && p.sellable_pos !== false);
    if (category_id) rows = rows.filter((p) => Number(p.category_id) === Number(category_id));
    const total = rows.length;
    const per = Number(per_page) || 200;
    const last = Math.max(1, Math.ceil(total / per));
    const p = Math.min(Math.max(1, Number(page) || 1), last);
    return {
        data: rows.slice((p - 1) * per, p * per),
        last_page: last,
        current_page: p,
        total,
    };
}

// ─── Customers ────────────────────────────────────────────────────────────────

export async function searchCustomersLocal(search) {
    const q = String(search || '').trim().toLowerCase();
    const scope = currentScope();
    const rows = await offlineDb.customers.where('scope').equals(scope).toArray();
    if (!q) return rows.slice(0, 50);
    return rows
        .filter((c) => (c.name || '').toLowerCase().includes(q)
            || (c.code || '').toLowerCase().includes(q)
            || (c.phone || '').toLowerCase().includes(q))
        .slice(0, 50);
}

export async function customerBalance(id) {
    const c = await offlineDb.customers.get([currentScope(), Number(id)]);
    return c ? { credit_balance: c.credit_balance, credit_limit: c.credit_limit, is_active: c.is_active, as_of: 'snapshot' } : null;
}

// ─── Loyalty snapshot (promotions, codes, program, tiers) ────────────────────
// Served by loyaltyExtras() on the catalog endpoint — NULL when the module
// is off, which every consumer treats as "loyalty disabled".

export async function readLoyalty() {
    return (await readMeta('loyalty')) || null;
}

/** Points/tier the snapshot knows for a customer — merges account fields
 *  the catalog stamped onto the customer row with a flat lookup. */
export async function customerLoyalty(id) {
    const c = await offlineDb.customers.get([currentScope(), Number(id)]);
    if (!c) return null;
    return {
        current_balance: parseInt(c.loyalty_points, 10) || 0,
        tier_id: c.tier_id ?? null,
        tier_name: c.tier_name ?? null,
        tier_multiplier: parseFloat(c.tier_multiplier) || 1.0,
        tier_color: c.tier_color ?? null,
        as_of: 'snapshot',
    };
}

/**
 * Local points drawdown — mirrors applyDrawdown for stock. Offline sales
 * deduct redeemed points from the cached customer row so this device
 * cannot redeem the same points twice between syncs; earned points are
 * NOT credited locally (server is authoritative at sync).
 */
export async function applyPointsDelta(customerId, delta) {
    if (!customerId || !delta) return;
    const scope = currentScope();
    const row = await offlineDb.customers.get([scope, Number(customerId)]);
    if (!row) return;
    const next = Math.max(0, (parseInt(row.loyalty_points, 10) || 0) + delta);
    await offlineDb.customers.put({ ...row, loyalty_points: next });
}

export async function restorePointsDelta(customerId, delta) {
    // Inverse of applyPointsDelta — the same delta with its sign flipped.
    await applyPointsDelta(customerId, -delta);
}

/**
 * Device-local consumption of single-use promo codes. An offline terminal
 * cannot know a code was spent on another till — that case is flagged by
 * the server sync audit — but it must not let the SAME till redeem twice.
 * Keyed per scope; value is a { code: outbox_seq } map.
 */
export async function usedCodes() {
    const row = await offlineDb.kv.get(`used_codes:${currentScope()}`);
    return row?.value || {};
}

export async function markCodesUsed(codes, seq) {
    if (!Array.isArray(codes) || !codes.length) return;
    const key = `used_codes:${currentScope()}`;
    const map = await usedCodes();
    for (const code of codes) {
        map[String(code).toUpperCase()] = seq;
    }
    await offlineDb.kv.put({ key, value: map });
}

export async function unmarkCodesUsed(codes) {
    if (!Array.isArray(codes) || !codes.length) return;
    const key = `used_codes:${currentScope()}`;
    const map = await usedCodes();
    let dirty = false;
    for (const code of codes) {
        const k = String(code).toUpperCase();
        if (k in map) { delete map[k]; dirty = true; }
    }
    if (dirty) await offlineDb.kv.put({ key, value: map });
}

/** Offline validation of a code against the snapshot — mirrors
 *  PromotionService::validatePromoCode for the shapes it can check. */
export async function validateCodeLocal(rawCode, customerId) {
    const code = String(rawCode || '').trim().toUpperCase();
    if (!code) return { valid: false, message: 'Enter a promotion code.' };

    const loyalty = await readLoyalty();
    const promos = loyalty?.promotions || [];
    const codes = loyalty?.promo_codes || [];

    const row = codes.find((c) => String(c.code).toUpperCase() === code);
    if (!row) return { valid: false, message: 'Invalid promotion code.' };

    const promo = promos.find((p) => Number(p.id) === Number(row.promotion_id));
    if (!promo) return { valid: false, message: 'This promotion is no longer active.' };

    if (row.expires_at && new Date() > new Date(row.expires_at)) {
        return { valid: false, message: 'This promotion code has expired.' };
    }
    if (promo.starts_at && new Date() < new Date(promo.starts_at)) {
        return { valid: false, message: 'This promotion has not started yet.' };
    }
    if (promo.ends_at && new Date() > new Date(promo.ends_at)) {
        return { valid: false, message: 'This promotion has ended.' };
    }

    const localUses = await usedCodes();
    const spent = (parseInt(row.redemptions_count, 10) || 0) + (localUses[code] ? 1 : 0);
    if (row.single_use && spent >= 1) {
        return { valid: false, message: 'This single-use code has already been redeemed.' };
    }
    if (row.max_redemptions != null && spent >= row.max_redemptions) {
        return { valid: false, message: 'This code has reached its maximum redemptions limit.' };
    }
    if (row.customer_id && Number(row.customer_id) !== Number(customerId)) {
        return { valid: false, message: 'This promotion code is not valid for this customer.' };
    }

    return {
        valid: true,
        code,
        promotion: {
            id: promo.id,
            name: promo.name,
            type: promo.type,
            conditions: promo.conditions_json,
            effects: promo.effects_json,
        },
    };
}

// ─── Local stock drawdown ────────────────────────────────────────────────────
// Offline sales decrement the local snapshot so this device doesn't oversell
// its own catalog between syncs. Reversed if the outbox item is voided.

export async function applyDrawdown(items) {
    const scope = currentScope();
    await offlineDb.transaction('rw', offlineDb.products, async () => {
        for (const item of items) {
            const row = await offlineDb.products.get([scope, Number(item.product_id)]);
            if (!row) continue;
            const qty = Number(item.quantity) || 0;
            let next = { ...row, available_qty: Math.max(0, (Number(row.available_qty) || 0) - qty) };
            if (Array.isArray(row.batches) && row.batches.length) {
                // Mirror FEFO: consume earliest-expiry batches first so the
                // local batch list keeps telling the truth.
                let remaining = qty;
                const batches = row.batches.map((b) => ({ ...b }));
                for (const b of batches) {
                    if (remaining <= 0) break;
                    const take = Math.min(Number(b.current_quantity) || 0, remaining);
                    b.current_quantity = (Number(b.current_quantity) || 0) - take;
                    remaining -= take;
                }
                next.batches = batches.filter((b) => b.current_quantity > 0);
            }
            await offlineDb.products.put(next);
        }
    });
}

export async function restoreDrawdown(items) {
    const scope = currentScope();
    await offlineDb.transaction('rw', offlineDb.products, async () => {
        for (const item of items) {
            const row = await offlineDb.products.get([scope, Number(item.product_id)]);
            if (!row) continue;
            const qty = Number(item.quantity) || 0;
            const next = { ...row, available_qty: (Number(row.available_qty) || 0) + qty };
            if (item.batch_id && Array.isArray(row.batches)) {
                next.batches = row.batches.map((b) =>
                    b.id === item.batch_id
                        ? { ...b, current_quantity: (Number(b.current_quantity) || 0) + qty }
                        : b);
            }
            await offlineDb.products.put(next);
        }
    });
}

// ─── Provisional references ──────────────────────────────────────────────────
// OFF-{device}-{counter} — clearly not a server INV number, never collides
// across terminals, never consumes the authoritative sequence.

export async function nextOfflineRef() {
    const id = await deviceId();
    const key = 'ref_counter';
    const row = await offlineDb.kv.get(key);
    const n = (row?.value || 0) + 1;
    await offlineDb.kv.put({ key, value: n });
    return `OFF-${id}-${String(n).padStart(4, '0')}`;
}

// ─── Offline unlock hash ─────────────────────────────────────────────────────
// The online unlock posts api/auth/verify-password; offline that endpoint
// is unreachable. On each successful ONLINE verify we store a keyed hash of
// the password for this user+device; offline the same check runs locally.
// Only the last verified password works — change it and the next online
// unlock re-seeds the hash. The hash is HMAC-like (SHA-256 of salt+pw) so
// reading IndexedDB doesn't reveal the password.

export async function seedUnlockHash(userId, password) {
    const salt = await deviceId();
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(`${salt}:${userId}:${password}`));
    const hex = Array.from(new Uint8Array(digest)).map((b) => b.toString(16).padStart(2, '0')).join('');
    await offlineDb.kv.put({ key: `unlock:${userId}`, value: hex });
}

export async function verifyOfflinePassword(userId, password) {
    const row = await offlineDb.kv.get(`unlock:${userId}`);
    if (!row?.value) return false;
    const salt = await deviceId();
    const digest = await crypto.subtle.digest('SHA-256', new TextEncoder().encode(`${salt}:${userId}:${password}`));
    const hex = Array.from(new Uint8Array(digest)).map((b) => b.toString(16).padStart(2, '0')).join('');
    return hex === row.value;
}

export async function hasOfflineUnlock(userId) {
    return !!(await offlineDb.kv.get(`unlock:${userId}`))?.value;
}
