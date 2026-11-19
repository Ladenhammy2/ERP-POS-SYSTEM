/**
 * Pure calculation engine for Cart Pricing, Promotions & Customer Loyalty (Client-Side).
 *
 * Exact behavioral mirror of Modules/LoyaltyPromotions/Services/PricingEngine.php.
 * Deterministic, offline-compatible, no network or database calls.
 */

export function price({
    cart = [],
    customer = null,
    now = null,
    activePromotions = [],
    enteredCodes = [],
    pointsToRedeem = 0,
    loyaltyProgram = {},
    precision = 2,
    branchId = null,
    channel = 'pos',
}) {
    const nowDate = now ? new Date(now) : new Date();
    const codes = (enteredCodes || []).map((c) => String(c).trim().toUpperCase());
    const scale = Math.pow(10, precision);

    // 1. Prepare lines
    let grossSubtotal = 0;
    let manualDiscountTotal = 0;

    const lines = cart.map((row, index) => {
        const qty = Math.max(0, parseFloat(row.quantity) || 0);
        const unitPrice = Math.max(0, parseFloat(row.unit_price) || 0);
        const costPrice = row.cost_price !== undefined && row.cost_price !== null ? Math.max(0, parseFloat(row.cost_price) || 0) : null;
        const grossBase = roundTo(qty * unitPrice, 4);

        const manualDiscType = String(row.manual_discount_type || 'NONE').toUpperCase();
        const manualDiscVal = Math.max(0, parseFloat(row.manual_discount_value) || 0);
        let manualDiscAmt = 0;

        if (manualDiscType === 'PERCENTAGE') {
            manualDiscAmt = Math.min(grossBase, roundTo(grossBase * (manualDiscVal / 100), 4));
        } else if (manualDiscType === 'FIXED') {
            manualDiscAmt = Math.min(grossBase, roundTo(manualDiscVal, 4));
        }

        grossSubtotal += grossBase;
        manualDiscountTotal += manualDiscAmt;

        return {
            id: row.id || index + 1,
            product_id: parseInt(row.product_id, 10) || 0,
            category_id: row.category_id ? parseInt(row.category_id, 10) : null,
            sku: String(row.sku || ''),
            quantity: qty,
            unit_price: unitPrice,
            cost_price: costPrice,
            tax_rate: Math.max(0, parseFloat(row.tax_rate) || 0),
            tax_type: String(row.tax_type || 'exclusive').toLowerCase(),
            gross_base: grossBase,
            manual_discount_amount: manualDiscAmt,
            line_promo_discount: 0,
            allocated_order_discount: 0,
            allocated_loyalty_discount: 0,
            total_discount: manualDiscAmt,
            net_base: 0,
            tax_amount: 0,
            line_total: 0,
            applied_promotions: [],
            available_units: qty,
        };
    });

    const appliedPromotions = [];

    // 2. Filter eligible promotions
    const eligible = filterEligiblePromotions(activePromotions, customer, nowDate, codes, branchId, channel);
    eligible.sort((a, b) => (b.priority || 0) - (a.priority || 0) || (a.id || 0) - (b.id || 0));

    let exclusiveApplied = false;
    const stackGroupApplied = {};

    // 3. Phase 1: Line-Level Promotions
    for (const promo of eligible) {
        if (exclusiveApplied) break;
        if (!['PERCENTAGE_DISCOUNT', 'FIXED_DISCOUNT', 'TIER_DISCOUNT'].includes(promo.type)) continue;
        if (isOrderLevel(promo)) continue;

        const group = promo.stack_group || null;
        let lineDiscountSum = 0;
        const candidateLineDiscounts = {};

        lines.forEach((line, idx) => {
            if (line.quantity <= 0) return;
            if (!lineMatchesConditions(line, promo.conditions_json || {}, true)) return;

            const availableBase = Math.max(0, line.gross_base - line.manual_discount_amount - line.line_promo_discount);
            if (availableBase <= 0.0001) return;

            let disc = calculateLineDiscount(line, promo, customer);
            disc = Math.min(disc, availableBase);

            if (line.cost_price !== null && line.cost_price > 0) {
                const minFloor = line.cost_price * line.quantity;
                const maxAllowableDisc = Math.max(0, line.gross_base - minFloor);
                disc = Math.min(disc, maxAllowableDisc);
            }

            if (disc > 0.0001) {
                candidateLineDiscounts[idx] = disc;
                lineDiscountSum += disc;
            }
        });

        if (lineDiscountSum > 0.0001) {
            if (group && stackGroupApplied[group] !== undefined) {
                continue;
            }

            Object.entries(candidateLineDiscounts).forEach(([idxStr, disc]) => {
                const idx = parseInt(idxStr, 10);
                lines[idx].line_promo_discount += disc;
                lines[idx].applied_promotions.push({
                    promotion_id: promo.id,
                    name: promo.name,
                    amount: roundTo(disc, precision),
                    type: promo.type,
                });
            });

            if (group) stackGroupApplied[group] = lineDiscountSum;
            if (promo.exclusive) exclusiveApplied = true;

            appliedPromotions.push({
                promotion_id: promo.id,
                name: promo.name,
                code: findMatchingCode(promo, codes),
                amount: roundTo(lineDiscountSum, precision),
                phase: 1,
                type: promo.type,
            });
        }
    }

    // 4. Phase 2: Basket-Level Promotions (BOGO, Bundles, Cheapest Free)
    for (const promo of eligible) {
        if (exclusiveApplied) break;
        if (!['BOGO', 'BUNDLE', 'CHEAPEST_FREE'].includes(promo.type)) continue;

        const group = promo.stack_group || null;
        if (group && stackGroupApplied[group] !== undefined) continue;

        const p2Result = evaluateBasketPromo(lines, promo, precision);

        if (p2Result.discountTotal > 0.0001) {
            if (group) stackGroupApplied[group] = p2Result.discountTotal;
            if (promo.exclusive) exclusiveApplied = true;

            appliedPromotions.push({
                promotion_id: promo.id,
                name: promo.name,
                code: findMatchingCode(promo, codes),
                amount: roundTo(p2Result.discountTotal, precision),
                phase: 2,
                type: promo.type,
            });
        }
    }

    // Subtotal after Phase 1 and 2
    let postP2Subtotal = 0;
    lines.forEach((line) => {
        postP2Subtotal += Math.max(0, line.gross_base - line.manual_discount_amount - line.line_promo_discount);
    });

    // 5. Phase 3: Order-Level Promotions
    let orderPromoDiscount = 0;
    for (const promo of eligible) {
        if (exclusiveApplied) break;
        if (!isOrderLevel(promo)) continue;

        const group = promo.stack_group || null;
        if (group && stackGroupApplied[group] !== undefined) continue;

        const cond = promo.conditions_json || {};
        const minSpend = parseFloat(cond.min_spend) || 0;
        if (postP2Subtotal < minSpend - 0.0001) continue;

        const eff = promo.effects_json || {};
        let disc = 0;
        if (promo.type === 'PERCENTAGE_DISCOUNT' || eff.percent !== undefined) {
            disc = roundTo(postP2Subtotal * ((parseFloat(eff.percent) || 0) / 100), 4);
        } else if (promo.type === 'FIXED_DISCOUNT' || eff.amount !== undefined) {
            disc = parseFloat(eff.amount) || 0;
        }

        const maxCap = eff.max_discount !== undefined && eff.max_discount !== null ? parseFloat(eff.max_discount) : null;
        if (maxCap !== null && maxCap > 0) {
            disc = Math.min(disc, maxCap);
        }
        disc = Math.min(disc, Math.max(0, postP2Subtotal - orderPromoDiscount));

        if (disc > 0.0001) {
            orderPromoDiscount += disc;
            if (group) stackGroupApplied[group] = disc;
            if (promo.exclusive) exclusiveApplied = true;

            appliedPromotions.push({
                promotion_id: promo.id,
                name: promo.name,
                code: findMatchingCode(promo, codes),
                amount: roundTo(disc, precision),
                phase: 3,
                type: promo.type,
            });
        }
    }

    const postP3Subtotal = Math.max(0, postP2Subtotal - orderPromoDiscount);

    // 6. Phase 4: Loyalty Points Redemption
    let pointsRedeemed = 0;
    let loyaltyDiscount = 0;
    const loyaltyActive = Boolean(loyaltyProgram?.is_active);
    const pointValue = parseFloat(loyaltyProgram?.point_value) || 0.01;
    const earnRate = parseFloat(loyaltyProgram?.earn_rate) || 1.0;
    const minRedeem = parseInt(loyaltyProgram?.min_points_to_redeem, 10) || 0;
    const maxPointsOrder = loyaltyProgram?.max_points_per_order ? parseInt(loyaltyProgram.max_points_per_order, 10) : null;
    const maxDiscPct = loyaltyProgram?.max_discount_percentage !== undefined ? parseFloat(loyaltyProgram.max_discount_percentage) : 100.0;
    const roundingRule = String(loyaltyProgram?.rounding_rule || 'ROUND').toUpperCase();

    if (loyaltyActive && customer && pointsToRedeem > 0 && pointValue > 0 && postP3Subtotal > 0.0001) {
        const custBalance = parseInt(customer.current_balance, 10) || 0;
        let availablePoints = Math.min(pointsToRedeem, custBalance);

        if (availablePoints >= minRedeem) {
            if (maxPointsOrder !== null && maxPointsOrder > 0) {
                availablePoints = Math.min(availablePoints, maxPointsOrder);
            }

            const cashEquivalent = availablePoints * pointValue;
            const maxAllowableByPct = postP3Subtotal * (maxDiscPct / 100);
            const actualCashDisc = Math.min(cashEquivalent, postP3Subtotal, maxAllowableByPct);

            if (actualCashDisc > 0.0001) {
                loyaltyDiscount = roundTo(actualCashDisc, precision);
                pointsRedeemed = Math.ceil(roundTo(loyaltyDiscount / pointValue, 6));
            }
        }
    }

    // 7. Proportional Allocation of Order & Loyalty Discounts across lines
    const totalOrderLevelDisc = orderPromoDiscount + loyaltyDiscount;
    if (totalOrderLevelDisc > 0.0001 && postP2Subtotal > 0.0001) {
        allocateOrderDiscount(lines, orderPromoDiscount, loyaltyDiscount, postP2Subtotal, precision);
    }

    // 8. Line Net & Tax Calculation
    let promoDiscountTotal = 0;
    let netSubtotal = 0;
    let taxTotal = 0;
    let grandTotal = 0;

    lines.forEach((line) => {
        const totalLineDisc = line.manual_discount_amount
            + line.line_promo_discount
            + line.allocated_order_discount
            + line.allocated_loyalty_discount;

        const taxableBase = Math.max(0, line.gross_base - totalLineDisc);
        const taxRate = line.tax_rate;
        const taxType = line.tax_type;

        let netBase, taxAmt, lineTot;
        if (taxType === 'inclusive' && taxRate > 0) {
            netBase = taxableBase / (1 + taxRate / 100);
            taxAmt = taxableBase - netBase;
            lineTot = taxableBase;
        } else {
            netBase = taxableBase;
            taxAmt = taxableBase * (taxRate / 100);
            lineTot = netBase + taxAmt;
        }

        line.total_discount = roundTo(totalLineDisc, precision);
        line.net_base = roundTo(netBase, 4);
        line.tax_amount = roundTo(taxAmt, 4);
        line.line_total = roundTo(lineTot, precision);

        promoDiscountTotal += (line.line_promo_discount + line.allocated_order_discount);
        netSubtotal += netBase;
        taxTotal += taxAmt;
        grandTotal += lineTot;
    });

    // 9. Customer Points Earning
    let pointsToEarn = 0;
    const tierMultiplier = parseFloat(customer?.tier_multiplier) || 1.0;
    if (loyaltyActive && earnRate > 0 && netSubtotal > 0) {
        const rawEarn = netSubtotal * earnRate * tierMultiplier;
        if (roundingRule === 'FLOOR') {
            pointsToEarn = Math.floor(rawEarn);
        } else if (roundingRule === 'CEIL') {
            pointsToEarn = Math.ceil(rawEarn);
        } else {
            pointsToEarn = Math.round(rawEarn);
        }
    }

    return {
        lines: lines.map((l) => {
            const copy = { ...l };
            delete copy.available_units;
            copy.gross_base = roundTo(copy.gross_base, precision);
            copy.manual_discount_amount = roundTo(copy.manual_discount_amount, precision);
            copy.line_promo_discount = roundTo(copy.line_promo_discount, precision);
            copy.allocated_order_discount = roundTo(copy.allocated_order_discount, precision);
            copy.allocated_loyalty_discount = roundTo(copy.allocated_loyalty_discount, precision);
            copy.tax_amount = roundTo(copy.tax_amount, precision);
            copy.net_base = roundTo(copy.net_base, precision);
            return copy;
        }),
        applied_promotions: appliedPromotions,
        loyalty: {
            points_redeemed: pointsRedeemed,
            redemption_discount: roundTo(loyaltyDiscount, precision),
            qualifying_spend: roundTo(netSubtotal, precision),
            tier_multiplier: tierMultiplier,
            points_to_earn: pointsToEarn,
        },
        totals: {
            gross_subtotal: roundTo(grossSubtotal, precision),
            manual_discount_total: roundTo(manualDiscountTotal, precision),
            promo_discount_total: roundTo(promoDiscountTotal, precision),
            loyalty_discount_total: roundTo(loyaltyDiscount, precision),
            total_discounts: roundTo(manualDiscountTotal + promoDiscountTotal + loyaltyDiscount, precision),
            net_subtotal: roundTo(netSubtotal, precision),
            tax_total: roundTo(taxTotal, precision),
            grand_total: roundTo(grandTotal, precision),
        },
    };
}

function roundTo(val, precision) {
    const factor = Math.pow(10, precision);
    return Math.round((val + Number.EPSILON) * factor) / factor;
}

function filterEligiblePromotions(promos, customer, now, enteredCodes, branchId, channel) {
    return promos.filter((promo) => {
        if ((promo.status || 'ACTIVE') !== 'ACTIVE') return false;

        if (promo.starts_at && now < new Date(promo.starts_at)) return false;
        if (promo.ends_at && now > new Date(promo.ends_at)) return false;

        if (promo.schedule_json && typeof promo.schedule_json === 'object') {
            const sched = promo.schedule_json;
            if (Array.isArray(sched.days) && sched.days.length > 0) {
                // JS getDay(): 0=Sun, 1=Mon .. 6=Sat -> convert to ISO: Mon=1..Sun=7
                const dayIso = now.getDay() === 0 ? 7 : now.getDay();
                if (!sched.days.includes(dayIso)) return false;
            }
            if (Array.isArray(sched.hours) && sched.hours.length > 0) {
                const curH = String(now.getHours()).padStart(2, '0') + ':' + String(now.getMinutes()).padStart(2, '0');
                const inHours = sched.hours.some((h) => curH >= (h.start || '00:00') && curH <= (h.end || '23:59'));
                if (!inHours) return false;
            }
        }

        if (promo.scope_json && typeof promo.scope_json === 'object') {
            const scope = promo.scope_json;
            if (Array.isArray(scope.branch_ids) && scope.branch_ids.length > 0 && branchId !== null) {
                if (!scope.branch_ids.includes(branchId)) return false;
            }
            if (Array.isArray(scope.channels) && scope.channels.length > 0) {
                if (!scope.channels.includes(channel)) return false;
            }
        }

        if (promo.max_redemptions !== undefined && promo.max_redemptions !== null) {
            if ((promo.redemptions_count || 0) >= promo.max_redemptions) return false;
        }

        if (promo.min_tier_id) {
            const custTierId = customer?.tier_id;
            if (!custTierId || custTierId < promo.min_tier_id) return false;
        }

        if (promo.requires_code) {
            const match = findMatchingCode(promo, enteredCodes);
            if (!match) return false;
        }

        return true;
    });
}

function findMatchingCode(promo, enteredCodes) {
    const codes = promo.codes || [];
    for (const c of codes) {
        const codeStr = typeof c === 'object' ? (c.code || '') : String(c);
        if (enteredCodes.includes(codeStr.trim().toUpperCase())) {
            return codeStr.trim().toUpperCase();
        }
    }
    return null;
}

function isOrderLevel(promo) {
    const cond = promo.conditions_json || {};
    return cond.min_spend !== undefined || promo.scope === 'order' || (!cond.product_ids?.length && !cond.category_ids?.length && cond.min_spend !== undefined);
}

function lineMatchesConditions(line, conditions, isLineLevel = false) {
    if (Array.isArray(conditions.product_ids) && conditions.product_ids.length > 0) {
        if (!conditions.product_ids.includes(line.product_id)) return false;
    }
    if (Array.isArray(conditions.category_ids) && conditions.category_ids.length > 0 && line.category_id) {
        if (!conditions.category_ids.includes(line.category_id)) return false;
    }
    if (isLineLevel && conditions.min_quantity !== undefined && conditions.min_quantity > 0) {
        if (line.quantity < conditions.min_quantity - 0.0001) return false;
    }
    return true;
}

function calculateLineDiscount(line, promo, customer) {
    const eff = promo.effects_json || {};
    const qty = line.quantity;
    const unitPrice = line.unit_price;
    const gross = qty * unitPrice;

    if (promo.type === 'PERCENTAGE_DISCOUNT' || eff.percent !== undefined) {
        return gross * ((parseFloat(eff.percent) || 0) / 100);
    }
    if (promo.type === 'FIXED_DISCOUNT' || eff.amount !== undefined) {
        const amt = parseFloat(eff.amount) || 0;
        return eff.per_unit ? Math.min(gross, amt * qty) : Math.min(gross, amt);
    }
    if (promo.type === 'TIER_DISCOUNT') {
        const mult = parseFloat(customer?.tier_multiplier) || 1.0;
        const base = parseFloat(eff.percent) || 5;
        return gross * ((base * mult) / 100);
    }
    return 0;
}

function evaluateBasketPromo(lines, promo, precision) {
    const type = promo.type;
    const cond = promo.conditions_json || {};
    const eff = promo.effects_json || {};
    let discountTotal = 0;

    if (type === 'BOGO') {
        const buyQty = Math.max(1, parseInt(cond.buy_quantity, 10) || 1);
        const getQty = Math.max(1, parseInt(eff.get_quantity, 10) || 1);
        const discountPct = eff.discount_percent !== undefined ? parseFloat(eff.discount_percent) : 100;

        const indices = [];
        lines.forEach((line, i) => {
            if (line.available_units > 0 && lineMatchesConditions(line, cond)) {
                indices.push(i);
            }
        });

        while (true) {
            const availTrigger = indices.reduce((sum, i) => sum + lines[i].available_units, 0);
            if (availTrigger < buyQty) break;

            let needed = buyQty;
            for (const ti of indices) {
                if (needed <= 0) break;
                const take = Math.min(lines[ti].available_units, needed);
                lines[ti].available_units -= take;
                needed -= take;
            }

            let neededTarget = getQty;
            for (const ti of indices) {
                if (neededTarget <= 0) break;
                if (lines[ti].available_units <= 0) continue;

                const take = Math.min(lines[ti].available_units, neededTarget);
                lines[ti].available_units -= take;
                neededTarget -= take;

                const disc = roundTo(take * lines[ti].unit_price * (discountPct / 100), 4);
                lines[ti].line_promo_discount += disc;
                lines[ti].applied_promotions.push({
                    promotion_id: promo.id,
                    name: promo.name,
                    amount: roundTo(disc, precision),
                    type: 'BOGO',
                });
                discountTotal += disc;
            }

            if (neededTarget === getQty) break;
        }
    } else if (type === 'CHEAPEST_FREE') {
        const minQty = Math.max(2, parseInt(cond.min_quantity, 10) || 2);
        const freeCount = Math.max(1, parseInt(eff.free_count, 10) || 1);

        const unitList = [];
        lines.forEach((line, i) => {
            if (line.available_units > 0 && lineMatchesConditions(line, cond)) {
                for (let u = 0; u < Math.floor(line.available_units); u++) {
                    unitList.push({ line_idx: i, unit_price: line.unit_price });
                }
            }
        });

        if (unitList.length >= minQty) {
            unitList.sort((a, b) => a.unit_price - b.unit_price);
            for (let f = 0; f < Math.min(freeCount, unitList.length); f++) {
                const freeUnit = unitList[f];
                const i = freeUnit.line_idx;
                const disc = freeUnit.unit_price;

                lines[i].available_units = Math.max(0, lines[i].available_units - 1);
                lines[i].line_promo_discount += disc;
                lines[i].applied_promotions.push({
                    promotion_id: promo.id,
                    name: promo.name,
                    amount: roundTo(disc, precision),
                    type: 'CHEAPEST_FREE',
                });
                discountTotal += disc;
            }
        }
    } else if (type === 'BUNDLE') {
        const bundleProducts = Array.isArray(cond.bundle_product_ids) ? cond.bundle_product_ids : [];
        const bundlePrice = parseFloat(eff.bundle_price) || 0;

        if (bundleProducts.length > 0) {
            let allPresent = true;
            const bundleLines = [];
            let bundleRegularTotal = 0;

            for (const pid of bundleProducts) {
                let found = false;
                for (let i = 0; i < lines.length; i++) {
                    if (lines[i].product_id === pid && lines[i].available_units >= 1) {
                        bundleLines.push(i);
                        bundleRegularTotal += lines[i].unit_price;
                        found = true;
                        break;
                    }
                }
                if (!found) {
                    allPresent = false;
                    break;
                }
            }

            if (allPresent && bundleRegularTotal > bundlePrice) {
                const saving = bundleRegularTotal - bundlePrice;
                bundleLines.forEach((bi) => {
                    lines[bi].available_units = Math.max(0, lines[bi].available_units - 1);
                    const share = roundTo(saving * (lines[bi].unit_price / bundleRegularTotal), 4);
                    lines[bi].line_promo_discount += share;
                    lines[bi].applied_promotions.push({
                        promotion_id: promo.id,
                        name: promo.name,
                        amount: roundTo(share, precision),
                        type: 'BUNDLE',
                    });
                });
                discountTotal += saving;
            }
        }
    }

    return { lines, discountTotal };
}

function allocateOrderDiscount(lines, orderDiscount, loyaltyDiscount, subtotalBase, precision) {
    const scale = Math.pow(10, precision);

    const shares = lines.map((line) => {
        const lineNet = Math.max(0, line.gross_base - line.manual_discount_amount - line.line_promo_discount);
        const weight = subtotalBase > 0 ? lineNet / subtotalBase : 0;

        const rawOrder = orderDiscount * weight;
        const rawLoyalty = loyaltyDiscount * weight;

        const baseOrder = Math.floor(rawOrder * scale) / scale;
        const baseLoyalty = Math.floor(rawLoyalty * scale) / scale;

        return {
            line_net: lineNet,
            base_order: baseOrder,
            remainder_order: rawOrder - baseOrder,
            base_loyalty: baseLoyalty,
            remainder_loyalty: rawLoyalty - baseLoyalty,
        };
    });

    let allocatedOrderSum = shares.reduce((s, sh) => s + sh.base_order, 0);
    let allocatedLoyaltySum = shares.reduce((s, sh) => s + sh.base_loyalty, 0);

    let orderPennies = Math.round((orderDiscount - allocatedOrderSum) * scale);
    if (orderPennies > 0) {
        const sorted = [...shares.keys()].sort((a, b) => shares[b].remainder_order - shares[a].remainder_order || shares[b].line_net - shares[a].line_net);
        for (const idx of sorted) {
            if (orderPennies <= 0) break;
            shares[idx].base_order += 1 / scale;
            orderPennies--;
        }
    }

    let loyaltyPennies = Math.round((loyaltyDiscount - allocatedLoyaltySum) * scale);
    if (loyaltyPennies > 0) {
        const sorted = [...shares.keys()].sort((a, b) => shares[b].remainder_loyalty - shares[a].remainder_loyalty || shares[b].line_net - shares[a].line_net);
        for (const idx of sorted) {
            if (loyaltyPennies <= 0) break;
            shares[idx].base_loyalty += 1 / scale;
            loyaltyPennies--;
        }
    }

    lines.forEach((line, i) => {
        line.allocated_order_discount = shares[i]?.base_order || 0;
        line.allocated_loyalty_discount = shares[i]?.base_loyalty || 0;
    });
}
