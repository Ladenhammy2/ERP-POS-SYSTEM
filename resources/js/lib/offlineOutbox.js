/**
 * Offline POS — mutation outbox.
 *
 * Every offline write (sale, hold, register op) lands here FIRST and is
 * replayed to api/offline/sync in insertion order. client_request_id is the
 * dedupe key — a timeout/retry resubmits the same id and Idempotent on the
 * server returns the original row instead of double-posting.
 *
 * Statuses: PENDING → SYNCED | FAILED. FAILED rows keep the server reason
 * and surface in the review screen — they are never silently dropped.
 */

import axios from 'axios';
import { offlineDb, currentScope } from './offlineDb';
import { isOnline, probeNow } from './offlineConnectivity';
import { restoreDrawdown } from './offlineStore';

export const OUTBOX_EVENT = 'pos:outbox';

function emit() {
    window.dispatchEvent(new CustomEvent(OUTBOX_EVENT));
}

/** Append a mutation. `payload` is the exact body the real endpoint takes.
 *  `clientSnapshot` is what the device itself computed (grand total, points
 *  redeemed/earned, applied promo versions) — the server diffs it against
 *  the committed sale to write lp_offline_audits discrepancy rows. */
export async function enqueue(type, payload, { registerId = null, branchId = null, offlineRef = null, display = null, clientSnapshot = null } = {}) {
    const row = {
        scope: currentScope(),
        type,
        payload,
        register_id: registerId,
        branch_id: branchId,
        offline_ref: offlineRef,
        client_snapshot: clientSnapshot,
        client_request_id: payload?.client_request_id || crypto.randomUUID(),
        // Two clocks, two uses: the instant for occurred_at auditing, and
        // the cashier's local calendar date for sale_date — UTC substring
        // alone would put an 11pm sale on tomorrow's books near midnight.
        occurred_at: new Date().toISOString(),
        occurred_local_date: new Date().toLocaleDateString('en-CA'), // YYYY-MM-DD
        status: 'PENDING',
        error: null,
        result: null,
        // Local receipt/hold snapshot — cart lines, totals, tender — so the
        // sale can be reprinted and reviewed before the server copy exists.
        display: display || null,
        created_at: Date.now(),
        synced_at: null,
    };
    const seq = await offlineDb.outbox.add(row);
    emit();
    return { ...row, seq };
}

export async function pendingItems() {
    return offlineDb.outbox
        .where('scope').equals(currentScope())
        .filter((r) => r.status === 'PENDING')
        .sortBy('seq');
}

export async function failedItems() {
    return offlineDb.outbox
        .where('scope').equals(currentScope())
        .filter((r) => r.status === 'FAILED')
        .sortBy('seq');
}

export async function allItems(limit = 200) {
    const rows = await offlineDb.outbox
        .where('scope').equals(currentScope())
        .reverse()
        .sortBy('seq');
    return rows.slice(-limit).reverse();
}

export async function counts() {
    const rows = await offlineDb.outbox.where('scope').equals(currentScope()).toArray();
    return {
        pending: rows.filter((r) => r.status === 'PENDING').length,
        failed: rows.filter((r) => r.status === 'FAILED').length,
        synced: rows.filter((r) => r.status === 'SYNCED').length,
    };
}

export async function getItem(seq) {
    return offlineDb.outbox.get(seq);
}

/** Cashier voids an un-synced sale — restore its local stock drawdown,
 *  points drawdown, and single-use code marks. */
export async function voidItem(seq) {
    const row = await offlineDb.outbox.get(seq);
    if (!row || row.status === 'SYNCED') return false;
    if (row.type === 'sale' && row.payload?.items) {
        await restoreDrawdown(row.payload.items);
    }
    if (row.type === 'sale' && row.client_snapshot) {
        const { restorePointsDelta, unmarkCodesUsed } = await import('./offlineStore');
        if (row.client_snapshot.customer_id && row.client_snapshot.points_delta) {
            await restorePointsDelta(row.client_snapshot.customer_id, row.client_snapshot.points_delta);
        }
        if (row.client_snapshot.codes?.length) {
            await unmarkCodesUsed(row.client_snapshot.codes);
        }
    }
    await offlineDb.outbox.update(seq, { status: 'VOIDED', error: null });
    emit();
    return true;
}

/** Retry a FAILED item — puts it back in line at its original position. */
export async function retryItem(seq) {
    await offlineDb.outbox.update(seq, { status: 'PENDING', error: null });
    emit();
}

let draining = false;

/**
 * Drain pending items in order. Returns the per-item result list.
 * No-op while offline or while another drain is running.
 */
export async function drainOutbox() {
    if (draining) return null;
    if (!isOnline() && !(await probeNow())) return null;

    draining = true;
    try {
        const pending = await pendingItems();
        if (!pending.length) { emit(); return []; }

        const items = pending.slice(0, 200).map((r) => ({
            type: r.type,
            client_request_id: r.client_request_id,
            occurred_at: r.occurred_at,
            occurred_local_date: r.occurred_local_date,
            offline_ref: r.offline_ref,
            register_id: r.register_id,
            branch_id: r.branch_id,
            client_snapshot: r.client_snapshot || undefined,
            payload: r.payload,
        }));

        const res = await axios.post('api/offline/sync', { items });
        const results = res.data?.data?.results || [];

        for (const r of results) {
            const target = pending[r.index];
            if (!target) continue;
            if (r.status === 'SYNCED') {
                await offlineDb.outbox.update(target.seq, {
                    status: 'SYNCED',
                    error: null,
                    result: r,
                    synced_at: Date.now(),
                });
            } else {
                await offlineDb.outbox.update(target.seq, {
                    status: 'FAILED',
                    error: r.error || 'Rejected by the server.',
                    result: r,
                });
            }
        }
        emit();
        return results;
    } finally {
        draining = false;
    }
}

/**
 * The local receipt/hold snapshot attached to a sale outbox row — kept for
 * the review screen and offline reprints.
 */
export function saleDisplaySnapshot({ cart, totals, payment, customer, offlineRef, register, appliedPromos = [], loyalty = null }) {
    return {
        offline_ref: offlineRef,
        register_no: register?.register_no || null,
        customer_name: customer?.name || 'Walk-in Customer',
        lines: cart.map((r) => ({
            name: r.product_name,
            sku: r.product_sku,
            qty: parseFloat(r.quantity) || 0,
            price: parseFloat(r.unit_price) || 0,
            discount: parseFloat(r.discount_value) || 0,
            discount_type: r.discount_type,
            tax_rate: parseFloat(r.tax_rate) || 0,
            total: (parseFloat(r.quantity) || 0) * (parseFloat(r.unit_price) || 0),
            promos: (r.applied_promotions || []).map((p) => ({ name: p.name, amount: p.amount })),
        })),
        applied_promotions: (appliedPromos || []).map((p) => ({
            name: p.name, code: p.code || null, amount: parseFloat(p.amount) || 0,
        })),
        loyalty: loyalty ? {
            points_redeemed: parseInt(loyalty.points_redeemed, 10) || 0,
            points_earned: parseInt(loyalty.points_earned, 10) || 0,
            redemption_discount: parseFloat(loyalty.redemption_discount) || 0,
            new_balance: loyalty.new_balance ?? null,
        } : null,
        totals: {
            subtotal: totals?.subTotal ?? totals?.subtotal ?? 0,
            tax: totals?.taxTotal ?? totals?.tax ?? 0,
            discount: totals?.discountTotal ?? totals?.discount ?? 0,
            promo: totals?.promoTotal ?? totals?.promo ?? 0,
            points: totals?.pointsDiscount ?? totals?.points ?? 0,
            grand: totals?.grandTotal ?? totals?.grand ?? 0,
        },
        payment: payment ? { method: payment.method, amount: payment.amount } : null,
    };
}
