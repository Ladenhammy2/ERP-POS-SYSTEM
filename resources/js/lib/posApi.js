/**
 * Offline POS — api adapter for the terminal.
 *
 * Drop-in for axios inside PosTerminalPage: `posApi.get/post/delete` return
 * axios-shaped promises. ONLINE calls pass straight through — and GET
 * responses on the cacheable list are mirrored into IndexedDB so the same
 * endpoints answer offline. OFFLINE calls are routed to local handlers:
 * reads served from the snapshot, writes appended to the outbox.
 *
 * Anything not mapped (quotations, proformas, branch switching, customer
 * creation) rejects with OfflineBlocked — the page treats it like a 422
 * with a clear "requires network" message.
 */

import axios from 'axios';
import { isOnline } from './offlineConnectivity';
import {
    searchProductsLocal, productsPage, customerBalance, readMeta, cacheMeta,
    nextOfflineRef, applyDrawdown, verifyOfflinePassword,
    readLoyalty, validateCodeLocal, applyPointsDelta, markCodesUsed,
} from './offlineStore';
import { enqueue, saleDisplaySnapshot } from './offlineOutbox';
import { offlineDb, currentScope } from './offlineDb';

export class OfflineBlocked extends Error {
    constructor(message = 'This action needs a network connection.') {
        super(message);
        this.offline = true;
        this.response = { status: 503, data: { message } };
    }
}

// GET prefixes mirrored into IndexedDB while online — the whole res.data
// blob is cached so offline responses are byte-identical in shape.
const CACHEABLE_GETS = [
    'api/tax-rates/search',
    'api/branches/accessible',
    'api/branches/search',
    'api/product-categories/search',
    'api/pos-registers/active',
    'api/pos-registers',
    'accounting/api/payment-accounts/method-defaults',
    'accounting/api/payment-accounts',
    'accounting/api/accounts',
    'loyalty/api/pos/sync',
    'api/company/current',
    'api/user',
];

const ok = (data) => Promise.resolve({ data });

function cacheKey(url, config) {
    const params = config?.params ? JSON.stringify(config.params) : '';
    return `get:${url}:${params}`;
}

async function offlineGet(url, config = {}) {
    const params = config.params || {};

    if (url === 'api/sales/search-products') {
        return ok({ data: await searchProductsLocal(params.search || params.q || '') });
    }
    if (url === 'api/products') {
        const { data, last_page, current_page, total } = await productsPage(params);
        return ok({ data, last_page, current_page, total });
    }
    if (url === 'api/sales/next-invoice-no') {
        // Preview only — the counter moves when the sale actually enqueues.
        const { deviceId } = await import('./offlineDb');
        const id = await deviceId();
        const row = await offlineDb.kv.get('ref_counter');
        return ok({ data: { invoice_no: `OFF-${id}-${String((row?.value || 0) + 1).padStart(4, '0')}` } });
    }
    if (url === 'api/pos-holds') {
        const rows = await offlineDb.holds.where('scope').equals(currentScope()).reverse().sortBy('created_at');
        return ok({ data: rows });
    }
    if (url === 'api/pos-holds/count') {
        const count = await offlineDb.holds.where('scope').equals(currentScope()).count();
        return ok({ data: { count } });
    }
    let m = url.match(/^api\/pos-holds\/(\S+)$/);
    if (m) {
        const hold = await offlineDb.holds.get([currentScope(), m[1]]);
        return hold ? ok({ data: hold }) : Promise.reject({ response: { status: 404, data: { message: 'Held sale not found.' } } });
    }
    m = url.match(/^api\/customers\/(\d+)\/balance$/);
    if (m) {
        const bal = await customerBalance(m[1]);
        return bal
            ? ok({ data: { credit_balance: bal.credit_balance, credit_limit: bal.credit_limit, as_of: bal.as_of } })
            : ok({ data: { credit_balance: 0 } });
    }
    m = url.match(/^api\/customers\/(\d+)$/);
    if (m) {
        const c = await offlineDb.customers.get([currentScope(), Number(m[1])]);
        return c ? ok({ data: c }) : Promise.reject({ response: { status: 404, data: { message: 'Customer not found offline.' } } });
    }
    if (url === 'api/customers/search' || url === 'api/customers') {
        const { searchCustomersLocal } = await import('./offlineStore');
        return ok({ data: await searchCustomersLocal(params.search || params.q || '') });
    }
    if (url === 'loyalty/api/pos/sync') {
        // The catalog snapshot's loyalty slice — same shape the live
        // endpoint returns; null when the module is off.
        const loyalty = await readLoyalty();
        return ok({ data: loyalty || { program: null, tiers: [], promotions: [], promo_codes: [] } });
    }
    if (url === 'loyalty/api/pos/lookup-customer') {
        const { customerLoyalty } = await import('./offlineStore');
        const c = await offlineDb.customers.get([currentScope(), Number(params.customer_id)]);
        if (!c) return Promise.reject({ response: { status: 404, data: { message: 'Customer not found offline.' } } });
        const l = await customerLoyalty(c.id);
        const loyalty = await readLoyalty();
        const pointValue = parseFloat(loyalty?.program?.point_value) || 0.01;
        return ok({ data: {
            customer: { id: c.id, name: c.name, phone: c.phone, email: c.email },
            account: {
                current_balance: l?.current_balance ?? 0,
                cash_value: Math.round((l?.current_balance ?? 0) * pointValue * 100) / 100,
                tier: l?.tier_id ? { id: l.tier_id, name: l.tier_name, earn_multiplier: l.tier_multiplier, color: l.tier_color } : null,
            },
            recent_transactions: [],
            as_of: 'snapshot',
        } });
    }

    // Everything else: serve the last live response for this exact request.
    for (const prefix of CACHEABLE_GETS) {
        if (url === prefix || url.startsWith(prefix + '/')) {
            const cached = await readMeta(cacheKey(url, config));
            if (cached !== null) return ok(cached);
        }
    }
    const generic = await readMeta(cacheKey(url, config));
    if (generic !== null) return ok(generic);

    throw new OfflineBlocked('This data is not available offline yet.');
}

async function offlinePost(url, payload = {}, config = {}) {
    const ctx = config.offline || {};

    if (url === 'api/sales') {
        const ref = await nextOfflineRef();
        const snapshot = ctx.snapshot || null;
        const item = await enqueue('sale', payload, {
            registerId: ctx.registerId ?? null,
            branchId: ctx.branchId ?? null,
            offlineRef: ref,
            display: ctx.display || null,
            clientSnapshot: snapshot,
        });
        if (payload.status === 'COMPLETED' && Array.isArray(payload.items)) {
            await applyDrawdown(payload.items);
        }
        // Mirror the loyalty writes locally: deduct redeemed points so this
        // till cannot spend them twice, mark single-use codes consumed —
        // the server still re-validates everything at sync.
        if (payload.status === 'COMPLETED' && snapshot) {
            if (snapshot.customer_id && snapshot.points_delta) {
                await applyPointsDelta(snapshot.customer_id, snapshot.points_delta);
            }
            if (snapshot.codes?.length) {
                await markCodesUsed(snapshot.codes, item.seq);
            }
        }
        // Mirror the real response enough for the checkout flow: id for
        // receipt state, invoice_no for display, payments for change math.
        return ok({
            data: {
                id: item.offline_ref,
                invoice_no: ref,
                status: payload.status || 'COMPLETED',
                payments: payload.payment?.enabled
                    ? [{ method: payload.payment.method, amount: payload.payment.amount, change_given: ctx.changeGiven ?? 0 }]
                    : [],
                offline: true,
            },
        });
    }

    if (url === 'api/pos-holds') {
        const item = await enqueue('hold', payload, { branchId: ctx.branchId ?? null });
        const id = `HOLD-${Date.now()}`;
        const hold = {
            scope: currentScope(),
            id,
            outbox_seq: item.seq, // deleting the local hold voids its queued item
            cart_payload: payload.cart_payload,
            customer_id: payload.customer_id || null,
            grand_total: payload.grand_total || 0,
            item_count: payload.item_count || (payload.cart_payload?.items?.length ?? 0),
            notes: payload.notes || null,
            created_at: new Date().toISOString(),
        };
        await offlineDb.holds.put(hold);
        return ok({ data: hold });
    }

    if (url === 'api/pos-registers/open') {
        await enqueue('register_open', payload, { branchId: ctx.branchId ?? null });
        // Optimistic register so the terminal can operate; the real row is
        // created when the queue replays (server resolves it there too).
        const register = { id: null, register_no: 'OFFLINE', status: 'OPEN', opened_at: new Date().toISOString(), offline: true };
        await cacheMeta(cacheKey('api/pos-registers/active'), { data: register });
        return ok({ data: register, message: 'Register open queued — will post when back online.' });
    }

    let m = url.match(/^api\/pos-registers\/(\S+)\/close$/);
    if (m) {
        await enqueue('register_close', payload, {
            registerId: m[1] === 'null' ? null : Number(m[1]),
            branchId: ctx.branchId ?? null,
        });
        await cacheMeta(cacheKey('api/pos-registers/active'), { data: null });
        return ok({ message: 'Register close queued — will post when back online.' });
    }

    m = url.match(/^api\/pos-registers\/(\S+)\/movements$/);
    if (m) {
        await enqueue('register_movement', payload, {
            registerId: m[1] === 'null' ? null : Number(m[1]),
            branchId: ctx.branchId ?? null,
        });
        return ok({ message: 'Movement queued — will post when back online.', data: {} });
    }

    if (url === 'loyalty/api/pos/validate-code') {
        const res = await validateCodeLocal(payload.code, payload.customer_id);
        if (!res.valid) {
            return Promise.reject({ response: { status: 422, data: { message: res.message } } });
        }
        return ok({ data: res });
    }

    if (url === 'api/auth/verify-password') {
        const userId = ctx.userId;
        const { verifyOfflinePassword, hasOfflineUnlock } = await import('./offlineStore');
        if (!userId || !(await hasOfflineUnlock(userId))) {
            return Promise.reject({ response: { status: 422, data: {
                message: 'Offline unlock is not set up on this device — sign in online once first.',
            } } });
        }
        const okPw = await verifyOfflinePassword(userId, payload.password || '');
        return okPw
            ? ok({ data: { verified: true } })
            : Promise.reject({ response: { status: 422, data: { message: 'Incorrect password.' } } });
    }

    throw new OfflineBlocked();
}

async function offlineDelete(url) {
    const m = url.match(/^api\/pos-holds\/(\S+)$/);
    if (m) {
        const hold = await offlineDb.holds.get([currentScope(), m[1]]);
        await offlineDb.holds.delete([currentScope(), m[1]]);
        // The queued create must not replay a hold the cashier already
        // discarded — void it so the server never sees it.
        if (hold?.outbox_seq) {
            const { voidItem } = await import('./offlineOutbox');
            await voidItem(hold.outbox_seq).catch(() => {});
        }
        return ok({ message: 'Held sale removed.' });
    }
    throw new OfflineBlocked();
}

async function cacheIfListable(method, url, config, promise) {
    const res = await promise;
    if (method === 'get') {
        for (const prefix of CACHEABLE_GETS) {
            if (url === prefix || url.startsWith(prefix + '/')) {
                await cacheMeta(cacheKey(url, config), res.data);
                break;
            }
        }
    }
    return res;
}

export const posApi = {
    get(url, config) {
        return isOnline()
            ? cacheIfListable('get', url, config, axios.get(url, config))
            : offlineGet(url, config);
    },
    post(url, payload, config) {
        if (!isOnline()) return offlinePost(url, payload, config);
        const res = axios.post(url, payload, config);
        // A successful online unlock seeds the device-local hash used for
        // offline unlock — same password, same user, this device only.
        if (url === 'api/auth/verify-password' && config?.offline?.userId) {
            res.then(async (r) => {
                if (r?.status < 300) {
                    const { seedUnlockHash } = await import('./offlineStore');
                    seedUnlockHash(config.offline.userId, payload.password || '');
                }
            }).catch(() => {});
        }
        return res;
    },
    put(url, payload, config) {
        return isOnline() ? axios.put(url, payload, config) : Promise.reject(new OfflineBlocked());
    },
    delete(url, config) {
        return isOnline() ? axios.delete(url, config) : offlineDelete(url, config);
    },
    isOnline,
};

export { saleDisplaySnapshot };
export default posApi;
