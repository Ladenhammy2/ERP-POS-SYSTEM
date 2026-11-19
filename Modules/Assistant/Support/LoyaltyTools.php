<?php

namespace Modules\Assistant\Support;

use App\Models\POSbot\Customer;
use Illuminate\Support\Facades\Validator;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Models\LpLoyaltyLedger;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpLoyaltyTier;
use Modules\LoyaltyPromotions\Models\LpOfflineAudit;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use Modules\LoyaltyPromotions\Models\LpSalePromotion;
use Modules\LoyaltyPromotions\Services\LoyaltyService;

/**
 * Loyalty & Promotions tools — read-only reporting over the
 * LoyaltyPromotions module. Gated on the module being enabled
 * for the session company plus loyalty.view / loyalty.manage.
 */
trait LoyaltyTools
{
    private const LOYALTY_TOOLS = [
        'list_promotions' => [
            'description' => 'Loyalty & Promotions module: list promotions — name, type, status, discount rule, schedule window and redemptions. Filter by status or type. Requires loyalty.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'enum' => ['all', 'ACTIVE', 'DRAFT', 'PAUSED', 'EXPIRED']],
                'type' => ['type' => 'string', 'enum' => ['all', 'PERCENTAGE_DISCOUNT', 'FIXED_DISCOUNT', 'BOGO', 'BUNDLE', 'CHEAPEST_FREE', 'TIER_DISCOUNT']],
                'search' => ['type' => 'string', 'description' => 'Name fragment'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 20'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_list_promotions',
        ],
        'get_customer_loyalty' => [
            'description' => 'Look up one customer\'s loyalty account: tier, points balance and cash value, lifetime spend and recent points ledger entries. Find the customer by name or phone fragment. Requires loyalty.view.',
            'parameters' => [
                'customer' => ['type' => 'string', 'required' => true, 'description' => 'Customer name or phone fragment'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_get_customer_loyalty',
        ],
        'loyalty_program_summary' => [
            'description' => 'Current loyalty program configuration: earn rate, point value, redemption limits, expiry, rounding and the tier ladder. Requires loyalty.view.',
            'parameters' => [],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_loyalty_program_summary',
        ],
        'loyalty_liability_report' => [
            'description' => 'Loyalty points liability report: outstanding points and their cash value, points earned/redeemed/expired all-time, total promotion discounts granted and flagged offline sync audits. Requires loyalty.view.',
            'parameters' => [],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_loyalty_liability_report',
        ],
        'get_loyalty_guide' => [
            'description' => 'Complete guide to the Loyalty & Promotions module: loyalty points earning/redemption, tiers, promotion types (percentage, fixed, BOGO, bundle, cheapest-free, tier discount), promo codes, offline behaviour, accounting and admin screens.',
            'parameters' => [],
            'permission' => null, 'module' => 'LoyaltyPromotions', 'handler' => 't_get_loyalty_guide',
        ],
    ];

    private function t_list_promotions(array $a): array
    {
        $v = Validator::make($a, [
            'status' => 'sometimes|in:all,ACTIVE,DRAFT,PAUSED,EXPIRED',
            'type' => 'sometimes|in:all,PERCENTAGE_DISCOUNT,FIXED_DISCOUNT,BOGO,BUNDLE,CHEAPEST_FREE,TIER_DISCOUNT',
            'search' => 'sometimes|string|max:200',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);
        if ($v->fails()) {
            return ['error' => $v->errors()->first()];
        }
        $d = $v->validated();

        $q = LpPromotion::query()->withCount('codes')->orderByDesc('priority');
        if (($d['status'] ?? 'all') !== 'all') {
            $q->where('status', $d['status']);
        }
        if (($d['type'] ?? 'all') !== 'all') {
            $q->where('type', $d['type']);
        }
        if (! empty($d['search'])) {
            $q->where('name', 'like', '%' . trim($d['search']) . '%');
        }
        $rows = $q->limit($this->limit($a))->get();

        if ($rows->isEmpty()) {
            return ['summary' => 'No promotions match that filter.'];
        }

        return [
            'summary' => "{$rows->count()} promotion(s).",
            'table' => self::tbl(
                [
                    $this->col('name', 'Name'),
                    $this->col('type', 'Type'),
                    $this->col('rule', 'Rule'),
                    $this->col('status', 'Status'),
                    $this->col('codes', 'Codes', 'number'),
                    $this->col('window', 'Window'),
                ],
                $rows->map(fn (LpPromotion $p) => [
                    'name' => $p->name . ($p->exclusive ? ' (exclusive)' : ''),
                    'type' => $p->type,
                    'rule' => $this->loyaltyPromoRule($p),
                    'status' => $p->status,
                    'codes' => (int) $p->codes_count,
                    'window' => ($p->starts_at ? $p->starts_at->format('Y-m-d') : '…') . ' → ' . ($p->ends_at ? $p->ends_at->format('Y-m-d') : '…'),
                ])->all()
            ),
        ];
    }

    private function loyaltyPromoRule(LpPromotion $p): string
    {
        $c = (array) ($p->conditions_json ?? []);
        $e = (array) ($p->effects_json ?? []);
        return match ($p->type) {
            'PERCENTAGE_DISCOUNT' => ($e['percent'] ?? 0) . '% off' . (isset($c['min_spend']) ? " over {$c['min_spend']}" : ''),
            'FIXED_DISCOUNT' => ($e['amount'] ?? 0) . ' off' . (! empty($e['per_unit']) ? ' per unit' : ''),
            'BOGO' => "Buy {$c['buy_quantity']}+ get {$e['get_quantity']} @ " . ($e['discount_percent'] ?? 100) . '% off',
            'BUNDLE' => "Bundle price {$e['bundle_price']} (" . count((array) ($c['bundle_product_ids'] ?? [])) . ' items)',
            'CHEAPEST_FREE' => "Cheapest {$e['free_count']} free (min {$c['min_quantity']} items)",
            'TIER_DISCOUNT' => ($e['percent'] ?? 0) . '% × tier multiplier',
            default => (string) $p->type,
        };
    }

    private function t_get_customer_loyalty(array $a): array
    {
        $v = Validator::make($a, ['customer' => 'required|string|max:200']);
        if ($v->fails()) {
            return ['error' => $v->errors()->first()];
        }
        $needle = trim($v->validated()['customer']);
        $customer = Customer::query()
            ->where(function ($q) use ($needle) {
                $q->where('name', 'like', "%{$needle}%")->orWhere('phone', 'like', "%{$needle}%");
            })
            ->orderBy('name')->first();
        if (! $customer) {
            return ['error' => "No customer matching '{$needle}'."];
        }

        $summary = app(LoyaltyService::class)->getCustomerSummary($customer->id);
        if (isset($summary['error'])) {
            return ['error' => $summary['error']];
        }

        $acc = $summary['account'];
        $tier = $acc['tier'] ? "{$acc['tier']['name']} (×{$acc['tier']['earn_multiplier']})" : 'none';
        $recent = collect($summary['recent_transactions'] ?? [])->take(8);

        return [
            'summary' => "{$customer->name}: {$acc['current_balance']} pts (≈ {$acc['cash_value']}), tier {$tier}, lifetime spend {$acc['lifetime_spent']}, lifetime points {$acc['lifetime_points']}.",
            'data' => [
                'customer_id' => $customer->id,
                'name' => $customer->name,
                'tier' => $acc['tier']['name'] ?? null,
                'balance' => $acc['current_balance'],
                'cash_value' => $acc['cash_value'],
                'lifetime_spent' => $acc['lifetime_spent'],
            ],
            'table' => $recent->isEmpty() ? null : self::tbl(
                [
                    $this->col('reason', 'Reason'),
                    $this->col('delta', 'Points', 'number'),
                    $this->col('when', 'When'),
                ],
                $recent->map(fn ($t) => [
                    'reason' => $t['reason'] . ($t['notes'] ? " — {$t['notes']}" : ''),
                    'delta' => (int) $t['delta'],
                    'when' => $t['created_at'] ? substr($t['created_at'], 0, 10) : '',
                ])->all()
            ),
        ];
    }

    private function t_loyalty_program_summary(array $a): array
    {
        $companyId = (int) session('current_company_id');
        $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();
        if (! $program) {
            return ['summary' => 'No loyalty program configured yet for this company.'];
        }
        $tiers = LpLoyaltyTier::withoutGlobalScopes()->where('company_id', $companyId)->orderBy('priority')->get();

        $out = [
            'summary' => "{$program->program_name}: " . ($program->is_active ? 'ACTIVE' : 'INACTIVE')
                . " — earns {$program->earn_rate} pts per unit spent, 1 pt = {$program->point_value}, "
                . "min redeem {$program->min_points_to_redeem} pts"
                . ($program->max_points_per_order ? ", max {$program->max_points_per_order}/order" : '')
                . ", discount cap {$program->max_discount_percentage}% of order"
                . ($program->expiry_months ? ", expires after {$program->expiry_months} months" : ', never expires')
                . ", rounding {$program->rounding_rule}.",
            'data' => $program->only([
                'is_active', 'program_name', 'earn_rate', 'point_value', 'min_points_to_redeem',
                'max_points_per_order', 'max_discount_percentage', 'offline_max_points',
                'expiry_months', 'rounding_rule',
            ]),
        ];
        if ($tiers->isNotEmpty()) {
            $out['table'] = self::tbl(
                [
                    $this->col('name', 'Tier'),
                    $this->col('threshold', 'Spend threshold', 'currency'),
                    $this->col('mult', 'Earn ×', 'number'),
                ],
                $tiers->map(fn ($t) => ['name' => $t->name, 'threshold' => (float) $t->threshold, 'mult' => (float) $t->earn_multiplier])->all()
            );
        }
        return $out;
    }

    private function t_loyalty_liability_report(array $a): array
    {
        $companyId = (int) session('current_company_id');
        $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();
        $pointValue = (float) ($program?->point_value ?? 0.01);

        $outstanding = (int) LpLoyaltyAccount::withoutGlobalScopes()->where('company_id', $companyId)->sum('current_balance');
        $earned = (int) LpLoyaltyLedger::withoutGlobalScopes()->where('company_id', $companyId)->where('delta', '>', 0)->sum('delta');
        $redeemed = abs((int) LpLoyaltyLedger::withoutGlobalScopes()->where('company_id', $companyId)->where('reason', 'REDEEM')->sum('delta'));
        $expired = abs((int) LpLoyaltyLedger::withoutGlobalScopes()->where('company_id', $companyId)->where('reason', 'EXPIRE')->sum('delta'));
        $promoDiscounts = (float) LpSalePromotion::withoutGlobalScopes()->where('company_id', $companyId)->sum('amount');
        $flagged = LpOfflineAudit::withoutGlobalScopes()->where('company_id', $companyId)->where('status', 'FLAGGED')->count();

        $liability = round($outstanding * $pointValue, 2);
        $rate = $earned > 0 ? round(($redeemed / $earned) * 100, 1) : 0;

        return [
            'summary' => "Liability: {$outstanding} outstanding pts ≈ {$liability} (1 pt = {$pointValue}). "
                . "All-time: {$earned} earned, {$redeemed} redeemed ({$rate}%), {$expired} expired. "
                . "Promotion discounts granted: " . round($promoDiscounts, 2) . ". Flagged sync audits: {$flagged}.",
            'data' => [
                'outstanding_points' => $outstanding,
                'financial_liability' => $liability,
                'point_value' => $pointValue,
                'earned' => $earned,
                'redeemed' => $redeemed,
                'expired' => $expired,
                'promo_discounts' => round($promoDiscounts, 2),
                'flagged_audits' => $flagged,
            ],
        ];
    }

    private function t_get_loyalty_guide(array $a): array
    {
        return [
            'summary' => 'Loyalty & Promotions guide (module: Loyalty & Promos in the sidebar).',
            'data' => [
                'overview' => 'Customers earn points on completed sales (earn_rate pts per currency unit × their tier multiplier). Points can be redeemed as a checkout discount once the balance reaches min_points_to_redeem; 1 point = point_value in the default currency.',
                'tiers' => 'Tiers ladder on lifetime spend (threshold). Higher tiers multiply earning. Seeded defaults: Bronze 0 / Silver 500 / Gold 2000 / Platinum 5000.',
                'promotion_types' => [
                    'PERCENTAGE_DISCOUNT — % off matching lines, or the whole order when min_spend is set',
                    'FIXED_DISCOUNT — flat amount off (per-unit or per-line/order)',
                    'BOGO — buy_quantity triggers get_quantity at discount_percent off (100 = free)',
                    'BUNDLE — all bundle_product_ids in cart reprice to bundle_price',
                    'CHEAPEST_FREE — cheapest free_count items free when ≥ min_quantity in scope',
                    'TIER_DISCOUNT — percent × customer tier multiplier',
                ],
                'stacking' => 'Promotions sort by priority desc; exclusive promotions block all others. A promotion with requires_code only applies when its promo code is entered at the till.',
                'promo_codes' => 'Single codes or bulk-generated batches; single_use, max_redemptions, expiry and customer restriction supported. CSV export on the Promo Codes tab.',
                'pos' => 'The POS terminal shows the customer tier badge, points balance and cash value; a promo-code box applies entered codes; the redeem-points button opens the redemption modal.',
                'offline' => 'Offline POS snapshots carry promotions + program settings; the terminal prices locally with the same rules. At sync the server re-prices everything and writes lp_offline_audits rows for discrepancies (total drift, stale promo versions, reused single-use codes, points overdrafts).',
                'accounting' => 'Loyalty point discounts post to the dedicated loyalty discount account — never mixed into ordinary sales discounts. Promotion discounts stay inside ordinary discount reporting.',
                'refunds' => 'Returns reverse earned points and restore redeemed points proportionally through the append-only ledger.',
                'admin' => 'Loyalty & Promos page tabs: Overview (KPIs), Promotions, Promo Codes, Program (settings), Tiers, Accounts (balances + ledger + manual adjust), Sync Audits (offline discrepancy review).',
            ],
        ];
    }
}
