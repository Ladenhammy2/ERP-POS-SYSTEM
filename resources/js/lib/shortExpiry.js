/**
 * Short-expiry detection for sell flows.
 *
 * Expired batches never reach the client — BatchExpiryPolicy::scopeSellable
 * filters them from api/sales/search-products and the backend hard-422s any
 * explicit pick. What the client CAN warn about is "short expiry": batches
 * expiring within SHORT_EXPIRY_DAYS — the same 30-day window the
 * api/pos/dashboard/expiry-alerts widget uses, so the warning agrees with
 * what staff see flagged on the dashboard.
 */

export const SHORT_EXPIRY_DAYS = 30;

const DAY_MS = 86_400_000;

/**
 * Collect the batches a sale will consume that expire within `warnDays`.
 * Explicit batch picks resolve that batch; "Auto (FEFO)" rows walk the
 * search-products payload — already ordered earliest-expiry first —
 * consuming stock until the row quantity is covered, matching how the
 * backend allocates. Returns one entry per touched short-expiry batch:
 * { product_name, batch_number, expiry_date, quantity, days_left }
 * (days_left <= 0 only if an expired batch somehow reached the payload —
 * flagged so the backend's 422 isn't a surprise).
 */
export function shortExpiryItems(rows, warnDays = SHORT_EXPIRY_DAYS) {
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const warnUntil = new Date(today.getTime() + warnDays * DAY_MS);

    const items = [];
    const flag = (row, batch, qty) => {
        if (!batch?.expiry_date) return;
        const expiry = new Date(batch.expiry_date + 'T00:00:00');
        if (expiry <= warnUntil) {
            items.push({
                product_name: row.product_name,
                batch_number: batch.batch_number,
                expiry_date: batch.expiry_date,
                quantity: qty,
                days_left: Math.round((expiry - today) / DAY_MS),
            });
        }
    };

    rows.forEach((row) => {
        if (!row.product_id) return;
        const batches = row.batches || [];

        if (row.batch_id) {
            flag(row, batches.find((b) => String(b.id) === String(row.batch_id)), row.quantity);
            return;
        }

        // Auto (FEFO)
        let remaining = parseFloat(row.quantity) || 0;
        for (const batch of batches) {
            if (remaining <= 0) break;
            const take = Math.min(remaining, parseFloat(batch.current_quantity) || 0);
            if (take <= 0) continue;
            flag(row, batch, take);
            remaining -= take;
        }
    });

    return items;
}

/**
 * Product-level short-expiry flag for browse surfaces (POS grid/search).
 * Batches arrive FEFO-ordered, so the first in-stock expiring batch is the
 * one a sale would draw — flagging it tells the cashier exactly what the
 * next unit's shelf life is. Returns { expiry_date, batch_number,
 * days_left } or null when the front batch is healthy (or untracked).
 */
export function shortExpiryFlag(product, warnDays = SHORT_EXPIRY_DAYS) {
    const first = (product.batches || []).find(
        (b) => b.expiry_date && (parseFloat(b.current_quantity) || 0) > 0
    );
    if (!first) return null;

    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const expiry = new Date(first.expiry_date + 'T00:00:00');
    if (expiry > new Date(today.getTime() + warnDays * DAY_MS)) return null;

    return {
        expiry_date: first.expiry_date,
        batch_number: first.batch_number,
        days_left: Math.round((expiry - today) / DAY_MS),
    };
}
