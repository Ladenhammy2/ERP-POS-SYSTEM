<?php

namespace Modules\Assistant\Support;

use App\Models\POSbot\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Models\LpLoyaltyLedger;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpLoyaltyTier;
use Modules\LoyaltyPromotions\Models\LpOfflineAudit;
use Modules\LoyaltyPromotions\Models\LpPromoCode;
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
                'status' => ['type' => 'string', 'enum' => ['all', 'active', 'draft', 'paused', 'expired']],
                'type' => ['type' => 'string', 'enum' => ['all', 'percentage discount', 'fixed discount', 'buy-one-get-one', 'bundle', 'cheapest item free', 'tiered discount']],
                'search' => ['type' => 'string', 'description' => 'Name fragment'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 20'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_list_promotions',
        ],
        'get_promotion' => [
            'description' => 'Loyalty & Promotions module: the full card for one promotion — the rule in plain English, status, date window and day/hour schedule, which branches/channels it applies to, usage caps, tier gate, its promo codes and who created it. Find the promotion by name. Requires loyalty.view.',
            'parameters' => [
                'promotion' => ['type' => 'string', 'required' => true, 'description' => 'Promotion name (or part of it)'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_get_promotion',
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
            'description' => 'Complete guide to the Loyalty & Promotions module: loyalty points earning/redemption, tiers, promotion types (percentage, fixed, buy-one-get-one, bundle, cheapest-free, tier discount), promo codes, offline behaviour, accounting and admin screens.',
            'parameters' => [],
            'permission' => null, 'module' => 'LoyaltyPromotions', 'handler' => 't_get_loyalty_guide',
        ],
        'list_loyalty_accounts' => [
            'description' => 'Loyalty & Promotions module: list every customer loyalty account — points balance, cash-equivalent tier, lifetime points and lifetime spend. Filter by tier name or search the customer. Requires loyalty.view.',
            'parameters' => [
                'search' => ['type' => 'string', 'description' => 'Customer name/phone/code fragment'],
                'tier' => ['type' => 'string', 'description' => 'Tier name, e.g. Gold'],
                'sort' => ['type' => 'string', 'enum' => ['current_balance', 'lifetime_points', 'lifetime_spent'], 'description' => 'Sort column, default current_balance'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 20'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_list_loyalty_accounts',
        ],
        'list_promo_codes' => [
            'description' => 'Loyalty & Promotions module: list promo codes — code, promotion, single-use flag, redemption count/cap, expiry, active flag and any customer restriction. Filter by promotion name or code fragment. Requires loyalty.view.',
            'parameters' => [
                'promotion' => ['type' => 'string', 'description' => 'Promotion name or id'],
                'search' => ['type' => 'string', 'description' => 'Code fragment'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 20'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_list_promo_codes',
        ],
        'simulate_promotion' => [
            'description' => 'Loyalty & Promotions module: dry-run a promotion definition against recent sales — projected discount, affected orders, top discounted products. Nothing is saved. Same friendly params as create_promotion. Requires loyalty.view.',
            'parameters' => [
                'type' => ['type' => 'string', 'required' => true, 'enum' => ['percentage discount', 'fixed discount', 'buy-one-get-one', 'bundle', 'cheapest item free', 'tiered discount']],
                'name' => ['type' => 'string', 'description' => 'Label for the simulation'],
                'discount_percent' => ['type' => 'number', 'description' => '% off (PERCENTAGE/TIER_DISCOUNT)'],
                'discount_amount' => ['type' => 'number', 'description' => 'Flat amount off (FIXED_DISCOUNT)'],
                'per_unit' => ['type' => 'boolean', 'description' => 'FIXED_DISCOUNT applies per unit instead of per line/order'],
                'min_spend' => ['type' => 'number', 'description' => 'Minimum order subtotal to qualify'],
                'min_quantity' => ['type' => 'number', 'description' => 'Minimum matching line quantity'],
                'buy_quantity' => ['type' => 'integer', 'description' => 'BOGO trigger quantity'],
                'get_quantity' => ['type' => 'integer', 'description' => 'BOGO discounted quantity'],
                'get_discount_percent' => ['type' => 'number', 'description' => 'BOGO get-item discount % (100 = free)'],
                'bundle_price' => ['type' => 'number', 'description' => 'BUNDLE combined price'],
                'free_count' => ['type' => 'integer', 'description' => 'CHEAPEST_FREE count of cheapest items free'],
                'products' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Product refs (SKU or name) the rule applies to'],
                'categories' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Category names the rule applies to'],
                'lookback_days' => ['type' => 'integer', 'description' => 'Days of history to simulate over, default 30, max 90'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_simulate_promotion',
        ],
        'loyalty_sync_audits' => [
            'description' => 'Loyalty & Promotions module: the offline-sync audit list — sales a till sold offline that the server priced differently on sync (total drifted, single-use code reused, points overdraft, stale promotion version, redemption mismatch). Each row shows the invoice, what happened in plain English, the device and the date. Filter by state: all, flagged, reviewed, resolved. Requires loyalty.view.',
            'parameters' => [
                'status' => ['type' => 'string', 'enum' => ['all', 'flagged', 'reviewed', 'resolved'], 'description' => 'Default all — flagged = still awaiting review'],
                'limit' => ['type' => 'integer', 'description' => 'Max rows, default 20'],
                'page' => ['type' => 'integer', 'description' => 'Page number, default 1'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_loyalty_sync_audits',
        ],
        'resolve_loyalty_audit' => [
            'description' => 'Loyalty & Promotions module: mark an offline-sync audit as reviewed or resolved after a human has looked at it — give the sale invoice or offline reference, plus an optional note. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'audit' => ['type' => 'string', 'required' => true, 'description' => 'Sale invoice number or offline reference — or "first"/"second" to pick from the flagged list'],
                'status' => ['type' => 'string', 'enum' => ['reviewed', 'resolved'], 'required' => true, 'description' => 'reviewed = seen, keep watching; resolved = sorted, close it'],
                'note' => ['type' => 'string', 'description' => 'Optional note recorded with the resolution, max 500 chars'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_resolve_loyalty_audit',
        ],
        'validate_promo_code' => [
            'description' => 'Loyalty & Promotions module: check whether a promo code would work at the till right now — runs the same validation the POS runs (active window, expiry, redemption cap, single-use already spent, customer restriction). Give the code and optionally the customer. Requires loyalty.view.',
            'parameters' => [
                'code' => ['type' => 'string', 'required' => true, 'description' => 'The promo code, e.g. SAVE10'],
                'customer' => ['type' => 'string', 'description' => 'Customer name/code — needed to check customer-locked codes'],
            ],
            'permission' => 'loyalty.view', 'module' => 'LoyaltyPromotions', 'handler' => 't_validate_promo_code',
        ],
        'adjust_loyalty_points' => [
            'description' => 'Loyalty & Promotions module: manually add or subtract loyalty points on a customer account (signup bonus, goodwill credit, correction). Previews first, then needs confirm_token. Points is signed: positive adds, negative removes. Requires loyalty.adjust or loyalty.manage.',
            'parameters' => [
                'customer' => ['type' => 'string', 'required' => true, 'description' => 'Customer name/code/phone'],
                'points' => ['type' => 'integer', 'required' => true, 'description' => 'Signed amount — +100 adds, -50 removes'],
                'reason' => ['type' => 'string', 'required' => true, 'description' => 'Why — recorded on the ledger (min 3 chars)'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => ['loyalty.adjust', 'loyalty.manage'], 'module' => 'LoyaltyPromotions', 'handler' => 't_adjust_loyalty_points',
        ],
        'create_promotion' => [
            'description' => 'Loyalty & Promotions module: create a promotion. Types: percentage discount (discount_percent), fixed discount (discount_amount, optional per_unit), buy-one-get-one (buy_quantity/get_quantity/get_discount_percent), bundle (bundle_price + products), cheapest item free (free_count + min_quantity), tiered discount (discount_percent x tier multiplier, optional min_tier). Optional: min_spend, min_quantity, products/categories scoping, branches/channels scope, schedule_days/schedule_hours, dates, priority, stack_group, exclusive, requires_code, redemption caps. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'type' => ['type' => 'string', 'required' => true, 'enum' => ['percentage discount', 'fixed discount', 'buy-one-get-one', 'bundle', 'cheapest item free', 'tiered discount']],
                'status' => ['type' => 'string', 'enum' => ['draft', 'active', 'paused'], 'description' => 'Default ACTIVE'],
                'discount_percent' => ['type' => 'number'],
                'discount_amount' => ['type' => 'number'],
                'per_unit' => ['type' => 'boolean'],
                'min_spend' => ['type' => 'number'],
                'min_quantity' => ['type' => 'number'],
                'buy_quantity' => ['type' => 'integer'],
                'get_quantity' => ['type' => 'integer'],
                'get_discount_percent' => ['type' => 'number'],
                'bundle_price' => ['type' => 'number'],
                'free_count' => ['type' => 'integer'],
                'products' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Product refs (SKU/name) the rule targets'],
                'categories' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Category names the rule targets'],
                'branches' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Branch names/codes — empty means all branches'],
                'channels' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Channels e.g. POS, SALES'],
                'schedule_days' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Day names or ISO numbers 1-7 (mon..sun)'],
                'schedule_hours' => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Windows [{start:"09:00",end:"17:00"}]'],
                'starts_at' => ['type' => 'string', 'description' => 'Start date YYYY-MM-DD'],
                'ends_at' => ['type' => 'string', 'description' => 'End date YYYY-MM-DD'],
                'priority' => ['type' => 'integer'],
                'stack_group' => ['type' => 'string', 'description' => 'Promos in one group: only the best applies'],
                'exclusive' => ['type' => 'boolean', 'description' => 'Blocks every other promotion'],
                'requires_code' => ['type' => 'boolean', 'description' => 'Only applies when a promo code is entered'],
                'min_tier' => ['type' => 'string', 'description' => 'Minimum loyalty tier name, e.g. Gold'],
                'max_redemptions' => ['type' => 'integer'],
                'max_per_customer' => ['type' => 'integer'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_create_promotion',
        ],
        'update_promotion' => [
            'description' => 'Loyalty & Promotions module: edit a promotion — any create_promotion field, merged onto the existing definition (omitted fields keep their values). Identify it by name or id. Bumps the rule version. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'promotion' => ['type' => 'string', 'required' => true, 'description' => 'Promotion name or id'],
                'name' => ['type' => 'string'],
                'type' => ['type' => 'string', 'enum' => ['percentage discount', 'fixed discount', 'buy-one-get-one', 'bundle', 'cheapest item free', 'tiered discount']],
                'status' => ['type' => 'string', 'enum' => ['draft', 'active', 'paused', 'expired']],
                'discount_percent' => ['type' => 'number'],
                'discount_amount' => ['type' => 'number'],
                'per_unit' => ['type' => 'boolean'],
                'min_spend' => ['type' => 'number'],
                'min_quantity' => ['type' => 'number'],
                'buy_quantity' => ['type' => 'integer'],
                'get_quantity' => ['type' => 'integer'],
                'get_discount_percent' => ['type' => 'number'],
                'bundle_price' => ['type' => 'number'],
                'free_count' => ['type' => 'integer'],
                'products' => ['type' => 'array', 'items' => ['type' => 'string']],
                'categories' => ['type' => 'array', 'items' => ['type' => 'string']],
                'branches' => ['type' => 'array', 'items' => ['type' => 'string']],
                'channels' => ['type' => 'array', 'items' => ['type' => 'string']],
                'schedule_days' => ['type' => 'array', 'items' => ['type' => 'string']],
                'schedule_hours' => ['type' => 'array', 'items' => ['type' => 'object']],
                'starts_at' => ['type' => 'string'],
                'ends_at' => ['type' => 'string'],
                'priority' => ['type' => 'integer'],
                'stack_group' => ['type' => 'string'],
                'exclusive' => ['type' => 'boolean'],
                'requires_code' => ['type' => 'boolean'],
                'min_tier' => ['type' => 'string'],
                'max_redemptions' => ['type' => 'integer'],
                'max_per_customer' => ['type' => 'integer'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_update_promotion',
        ],
        'delete_promotion' => [
            'description' => 'Loyalty & Promotions module: delete a promotion (soft-delete — stops applying immediately). Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'promotion' => ['type' => 'string', 'required' => true, 'description' => 'Promotion name or id'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_delete_promotion',
        ],
        'create_promo_code' => [
            'description' => 'Loyalty & Promotions module: create promo codes on a promotion — a single named code, or a bulk batch (bulk:true with count/prefix/length). Optional single_use, customer restriction, max_redemptions, expiry. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'promotion' => ['type' => 'string', 'required' => true, 'description' => 'Promotion name or id'],
                'code' => ['type' => 'string', 'description' => 'The code text (single create) — stored uppercase'],
                'single_use' => ['type' => 'boolean', 'description' => 'Redeemable once ever'],
                'customer' => ['type' => 'string', 'description' => 'Restrict to one customer (name/code/phone)'],
                'max_redemptions' => ['type' => 'integer'],
                'expires_at' => ['type' => 'string', 'description' => 'Expiry date YYYY-MM-DD'],
                'bulk' => ['type' => 'boolean', 'description' => 'Generate a batch instead of one code'],
                'count' => ['type' => 'integer', 'description' => 'Bulk count, max 1000'],
                'prefix' => ['type' => 'string', 'description' => 'Bulk prefix, max 8 chars'],
                'length' => ['type' => 'integer', 'description' => 'Bulk code length 4-16'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_create_promo_code',
        ],
        'update_promo_code' => [
            'description' => 'Loyalty & Promotions module: edit a promo code — activate/deactivate, expiry, max redemptions. Identify it by its code text. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'code' => ['type' => 'string', 'required' => true, 'description' => 'The promo code text'],
                'is_active' => ['type' => 'boolean'],
                'expires_at' => ['type' => 'string', 'description' => 'Expiry date YYYY-MM-DD'],
                'max_redemptions' => ['type' => 'integer'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_update_promo_code',
        ],
        'delete_promo_code' => [
            'description' => 'Loyalty & Promotions module: delete a promo code. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'code' => ['type' => 'string', 'required' => true, 'description' => 'The promo code text'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_delete_promo_code',
        ],
        'update_loyalty_program' => [
            'description' => 'Loyalty & Promotions module: update loyalty program settings — is_active, program_name, earn_rate, point_value, min_points_to_redeem, max_points_per_order, max_discount_percentage, offline_max_points, expiry_months, rounding_rule (round down | round to nearest | round up). Omitted fields keep current values. Affects how every future sale earns/redeems. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'is_active' => ['type' => 'boolean'],
                'program_name' => ['type' => 'string'],
                'earn_rate' => ['type' => 'number', 'description' => 'Points earned per currency unit spent'],
                'point_value' => ['type' => 'number', 'description' => 'Cash value of 1 point'],
                'min_points_to_redeem' => ['type' => 'integer'],
                'max_points_per_order' => ['type' => 'integer'],
                'max_discount_percentage' => ['type' => 'number', 'description' => 'Cap on points-discount % of an order, 1-100'],
                'offline_max_points' => ['type' => 'integer', 'description' => 'Max points redeemable on an offline sale'],
                'expiry_months' => ['type' => 'integer', 'description' => 'Months until points expire'],
                'rounding_rule' => ['type' => 'string', 'enum' => ['round down', 'round to nearest', 'round up']],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_update_loyalty_program',
        ],
        'create_loyalty_tier' => [
            'description' => 'Loyalty & Promotions module: create a loyalty tier — name, spend threshold, earn multiplier (0.1-10), optional color, priority. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'threshold' => ['type' => 'number', 'required' => true, 'description' => 'Lifetime spend to reach this tier'],
                'earn_multiplier' => ['type' => 'number', 'required' => true, 'description' => 'Points multiplier 0.1-10'],
                'color' => ['type' => 'string', 'description' => 'Hex color, default #6366f1'],
                'priority' => ['type' => 'integer', 'required' => true, 'description' => 'Ladder position — higher = better tier'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_create_loyalty_tier',
        ],
        'update_loyalty_tier' => [
            'description' => 'Loyalty & Promotions module: edit a loyalty tier by name — name, threshold, earn_multiplier, color, priority. Merged edit. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'tier' => ['type' => 'string', 'required' => true, 'description' => 'Tier name'],
                'name' => ['type' => 'string'],
                'threshold' => ['type' => 'number'],
                'earn_multiplier' => ['type' => 'number'],
                'color' => ['type' => 'string'],
                'priority' => ['type' => 'integer'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_update_loyalty_tier',
        ],
        'delete_loyalty_tier' => [
            'description' => 'Loyalty & Promotions module: delete a loyalty tier by name. Accounts on it keep their points; tier badges recalc on next activity. Previews first, then needs confirm_token. Requires loyalty.manage.',
            'parameters' => [
                'tier' => ['type' => 'string', 'required' => true, 'description' => 'Tier name'],
                'confirm_token' => ['type' => 'string', 'description' => 'Token from the preview step'],
            ],
            'permission' => 'loyalty.manage', 'module' => 'LoyaltyPromotions', 'handler' => 't_delete_loyalty_tier',
        ],
    ];

    private function t_list_promotions(array $a): array
    {
        foreach (['status', 'type'] as $k) {
            if (isset($a[$k]) && trim((string) $a[$k]) !== '') {
                $a[$k] = $this->posCode($a[$k]);
            }
        }
        $v = Validator::make($a, [
            'status' => 'sometimes|in:all,ALL,ACTIVE,DRAFT,PAUSED,EXPIRED',
            'type' => 'sometimes|in:all,ALL,PERCENTAGE_DISCOUNT,FIXED_DISCOUNT,BOGO,BUNDLE,CHEAPEST_FREE,TIER_DISCOUNT',
            'search' => 'sometimes|string|max:200',
            'limit' => 'sometimes|integer|min:1|max:100',
        ]);
        if ($v->fails()) {
            return ['error' => $v->errors()->first()];
        }
        $d = $v->validated();

        $q = LpPromotion::query()->withCount('codes')->orderByDesc('priority');
        if (mb_strtolower($d['status'] ?? 'all') !== 'all') {
            $q->where('status', $d['status']);
        }
        if (mb_strtolower($d['type'] ?? 'all') !== 'all') {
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
                    'type' => $this->posLabel($p->type),
                    'rule' => $this->loyaltyPromoRule($p),
                    'status' => $this->posLabel($p->status),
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
            default => $this->posLabel($p->type),
        };
    }

    private function t_get_promotion(array $a): array
    {
        $promo = $this->resolvePromotion(trim((string) ($a['promotion'] ?? '')));
        if (! $promo instanceof LpPromotion) {
            return $this->docResolutionMiss($promo, 'promotion', $a['promotion'] ?? '');
        }

        $res = app(\Modules\LoyaltyPromotions\Http\Controllers\PromotionController::class)->show($promo);
        $p = $res->getData(true)['data'] ?? [];
        $c = (array) ($p['conditions_json'] ?? []);
        $e = (array) ($p['effects_json'] ?? []);

        $fields = [
            'type' => $this->posLabel($p['type'] ?? ''),
            'status' => $this->posLabel($p['status'] ?? ''),
            'rule' => $this->loyaltyPromoRuleText($p['type'] ?? '', $c, $e),
            'window' => ($p['starts_at'] ? substr($p['starts_at'], 0, 10) : 'no start') . ' → ' . ($p['ends_at'] ? substr($p['ends_at'], 0, 10) : 'no end'),
            'schedule' => $this->loyaltyScheduleText($p['schedule_json'] ?? null),
            'applies to' => $this->loyaltyScopeText($p['scope_json'] ?? null),
            'usage' => $this->loyaltyCapsText($p),
            'tier gate' => $p['min_tier']['name'] ?? 'everyone',
            'flags' => implode('; ', array_filter([
                ! empty($p['exclusive']) ? 'exclusive — blocks other promos stacking' : null,
                ! empty($p['requires_code']) ? 'needs a code at the till' : null,
                ! empty($p['stack_group']) ? "shares the '{$p['stack_group']}' stack group" : null,
            ])),
            'priority' => (int) ($p['priority'] ?? 0),
            'created by' => $p['creator']['name'] ?? '—',
        ];
        $fields = array_filter($fields, fn ($v) => $v !== '' && $v !== null);

        $codes = collect($p['codes'] ?? []);
        $codesTbl = $codes->isEmpty() ? null : self::tbl(
            [$this->col('code', 'Code'), $this->col('state', 'State'), $this->col('used', 'Used'),
                $this->col('locked to', 'Locked to'), $this->col('expires', 'Expires', 'date')],
            $codes->take(10)->map(fn ($x) => [
                'code' => $x['code'] ?? '',
                'state' => ! ($x['is_active'] ?? true) ? 'disabled'
                    : (! empty($x['expires_at']) && \Carbon\Carbon::parse($x['expires_at'])->isPast() ? 'expired'
                    : 'live'),
                'used' => (int) ($x['redemptions_count'] ?? 0)
                    . ($x['max_redemptions'] !== null ? ' / ' . (int) $x['max_redemptions'] : (! empty($x['single_use']) ? ' (one-time)' : '')),
                'locked to' => ! empty($x['customer_id'])
                    ? (\App\Models\POSbot\Customer::find($x['customer_id'])?->name ?? 'a customer')
                    : 'anyone',
                'expires' => $x['expires_at'] ?? null,
            ])->all()
        );

        $name = $p['name'] ?? 'the promotion';
        return [
            'summary' => "Promotion \"{$name}\" — {$fields['type']}, {$fields['status']}: {$fields['rule']}.",
            'data' => $fields + ['promotion' => $name],
            'table' => $codesTbl,
        ];
    }

    /** Render the day/hour schedule in English. */
    private function loyaltyScheduleText($sched): string
    {
        if (! is_array($sched) || empty($sched)) {
            return 'any time';
        }
        $bits = [];
        if (! empty($sched['days']) && is_array($sched['days'])) {
            $names = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];
            $days = collect($sched['days'])->map(fn ($d) => $names[(int) $d] ?? null)->filter()->all();
            if ($days) {
                $bits[] = count($days) === 7 ? 'every day' : implode(', ', $days);
            }
        }
        if (! empty($sched['hours']) && is_array($sched['hours'])) {
            $windows = collect($sched['hours'])->map(fn ($h) => ($h['start'] ?? '00:00') . '–' . ($h['end'] ?? '23:59'))->all();
            if ($windows) {
                $bits[] = implode(' and ', $windows);
            }
        }
        return $bits ? implode(' · ', $bits) : 'any time';
    }

    /** Render the branch/channel scope in English. */
    private function loyaltyScopeText($scope): string
    {
        if (! is_array($scope) || empty($scope)) {
            return 'all branches, all channels';
        }
        $bits = [];
        if (! empty($scope['branch_ids']) && is_array($scope['branch_ids'])) {
            $names = \App\Models\Branch::whereIn('id', $scope['branch_ids'])->pluck('name')->all();
            if ($names) {
                $bits[] = 'only at ' . implode(', ', $names);
            }
        }
        if (! empty($scope['channels']) && is_array($scope['channels'])) {
            $bits[] = 'on ' . $this->posLabelList(array_map('strtoupper', $scope['channels']));
        }
        return $bits ? implode(' · ', $bits) : 'all branches, all channels';
    }

    /** Render the usage caps in English. */
    private function loyaltyCapsText(array $p): string
    {
        $bits = [];
        if (($p['max_redemptions'] ?? null) !== null) {
            $bits[] = (int) ($p['redemptions_count'] ?? 0) . ' of ' . (int) $p['max_redemptions'] . ' total redemptions used';
        }
        if (($p['max_per_customer'] ?? null) !== null) {
            $bits[] = 'max ' . (int) $p['max_per_customer'] . ' per customer';
        }
        return $bits ? implode(' · ', $bits) : 'no caps';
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
                    'reason' => $this->posLabel($t['reason']) . ($t['notes'] ? " — {$t['notes']}" : ''),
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
            'summary' => "{$program->program_name}: " . ($program->is_active ? 'active' : 'inactive')
                . " — earns {$program->earn_rate} pts per unit spent, 1 pt = {$program->point_value}, "
                . "min redeem {$program->min_points_to_redeem} pts"
                . ($program->max_points_per_order ? ", max {$program->max_points_per_order}/order" : '')
                . ", discount cap {$program->max_discount_percentage}% of order"
                . ($program->expiry_months ? ", expires after {$program->expiry_months} months" : ', never expires')
                . ", rounding {$this->posLabel($program->rounding_rule)}.",
            'data' => $this->posLabelFields($program->only([
                'is_active', 'program_name', 'earn_rate', 'point_value', 'min_points_to_redeem',
                'max_points_per_order', 'max_discount_percentage', 'offline_max_points',
                'expiry_months', 'rounding_rule',
            ]), ['rounding_rule']),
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
        // Net of clawbacks/restorals — same math as the Loyalty & Promos
        // overview card: a voided/returned sale must not leave its earn or
        // redeem on the totals.
        $net = LpLoyaltyLedger::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->selectRaw("
                SUM(CASE
                    WHEN reason IN ('EARN','VOID_EARN','REFUND_EARN_REVERSAL') THEN delta
                    WHEN reason = 'MANUAL_ADJUSTMENT' AND delta > 0 THEN delta
                    ELSE 0 END) as net_earned,
                SUM(CASE
                    WHEN reason IN ('REDEEM','VOID_REDEEM','REFUND_REDEEM_RESTORAL') THEN delta
                    ELSE 0 END) as net_redeemed
            ")->first();
        $earned = max(0, (int) $net->net_earned);
        $redeemed = abs((int) $net->net_redeemed);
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
                'overview' => 'Customers earn points on completed sales (a set number of points per currency unit spent, times their tier multiplier). Points can be redeemed as a checkout discount once the balance reaches the program minimum; each point is worth a fixed cash value in the default currency.',
                'tiers' => 'Tiers ladder on lifetime spend (threshold). Higher tiers multiply earning. Seeded defaults: Bronze 0 / Silver 500 / Gold 2000 / Platinum 5000.',
                'promotion_types' => [
                    'Percentage discount — % off matching lines, or the whole order when min_spend is set',
                    'Fixed discount — flat amount off (per-unit or per-line/order)',
                    'Buy-one-get-one — buy N items to get M more at a set discount (100% off = free)',
                    'Bundle — all listed products in the cart reprice to one bundle price',
                    'Cheapest item free — the cheapest N items are free once a minimum quantity is in scope',
                    'Tiered discount — percent times the customer tier multiplier',
                ],
                'stacking' => 'Promotions sort by priority desc; exclusive promotions block all others. A promotion that requires a code only applies when its promo code is entered at the till.',
                'promo_codes' => 'Single codes or bulk-generated batches; single-use, redemption caps, expiry and customer restriction supported. CSV export on the Promo Codes tab.',
                'pos' => 'The POS terminal shows the customer tier badge, points balance and cash value; a promo-code box applies entered codes; the redeem-points button opens the redemption modal.',
                'offline' => 'Offline POS snapshots carry promotions + program settings; the terminal prices locally with the same rules. At sync the server re-prices everything and writes sync-audit entries for discrepancies (total drift, stale promo versions, reused single-use codes, points overdrafts).',
                'accounting' => 'Loyalty point discounts post to the dedicated loyalty discount account — never mixed into ordinary sales discounts. Promotion discounts stay inside ordinary discount reporting.',
                'posting' => 'Points post to the ledger only when a sale becomes completed — a draft carries the stamped earn/redeem figures but posts nothing until it is completed (via Complete or a completed update), then the posted values equal the stamped ones.',
                'reversal' => 'Reverting a completed sale to draft, converting it to a quotation/proforma, or permanently deleting it reverses the full loyalty effect: earned points are clawed back (earned points reversed), redeemed points are restored (redeemed points restored), tier is re-evaluated. Soft-delete (recycle bin) keeps the points because the sale is restorable; the clawback fires on permanent delete. Re-completing after a revert reposts the points exactly once. Returns claw back earned / restore redeemed proportionally through refund ledger entries.',
                'reports' => 'The Overview KPIs are NET of reversals — voided sales drop out of Points Earned/Redeemed automatically. loyalty_liability_report returns the same net figures.',
                'admin' => 'Loyalty & Promos page tabs: Overview (KPIs), Promotions, Promo Codes, Program (settings), Tiers, Accounts (balances + ledger + manual adjust), Sync Audits (offline discrepancy review). All of it is covered by assistant tools — reads: list_promotions, get_promotion, list_loyalty_accounts, get_customer_loyalty, list_promo_codes, loyalty_program_summary, loyalty_liability_report, simulate_promotion, loyalty_sync_audits, validate_promo_code; writes (each previews first and needs a confirm_token): resolve_loyalty_audit, adjust_loyalty_points, create/update/delete_promotion, create/update/delete_promo_code, update_loyalty_program, create/update/delete_loyalty_tier.',
            ],
        ];
    }

    // =====================================================================
    // Reads (replayed through the real controllers)
    // =====================================================================

    private function t_list_loyalty_accounts(array $a): array
    {
        $params = array_filter([
            'search' => trim((string) ($a['search'] ?? '')) !== '' ? trim((string) $a['search']) : null,
            'sort' => in_array($a['sort'] ?? '', ['current_balance', 'lifetime_points', 'lifetime_spent'], true) ? $a['sort'] : null,
            'per_page' => $this->limit($a),
        ], fn ($v) => $v !== null);

        if (! empty($a['tier'])) {
            $tier = $this->resolveTier((string) $a['tier']);
            if (! $tier instanceof LpLoyaltyTier) {
                return ['summary' => "No loyalty tier matching '{$a['tier']}'."];
            }
            $params['tier_id'] = $tier->id;
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyAccountController::class)
            ->index(Request::create('', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = $res->getData(true)['data'] ?? [];
        if (empty($rows)) {
            return ['summary' => 'No loyalty accounts found.'];
        }
        return [
            'summary' => count($rows) . ' loyalty account(s).',
            'table' => self::tbl(
                [$this->col('customer', 'Customer'), $this->col('tier', 'Tier'),
                    $this->col('balance', 'Points', 'number'), $this->col('lifetime', 'Lifetime pts', 'number'),
                    $this->col('spent', 'Lifetime spend', 'currency')],
                array_map(fn ($r) => [
                    'customer' => $r['customer']['name'] ?? '—',
                    'tier' => $r['tier']['name'] ?? '—',
                    'balance' => (int) ($r['current_balance'] ?? 0),
                    'lifetime' => (int) ($r['lifetime_points'] ?? 0),
                    'spent' => (float) ($r['lifetime_spent'] ?? 0),
                ], $rows)
            ),
        ];
    }

    private function t_list_promo_codes(array $a): array
    {
        $params = array_filter([
            'search' => trim((string) ($a['search'] ?? '')) !== '' ? trim((string) $a['search']) : null,
            'per_page' => $this->limit($a),
        ], fn ($v) => $v !== null);

        if (! empty($a['promotion'])) {
            $promo = $this->resolvePromotion((string) $a['promotion']);
            if (! $promo instanceof LpPromotion) {
                return $this->docResolutionMiss($promo, 'promotion', $a['promotion']);
            }
            $params['promotion_id'] = $promo->id;
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\PromoCodeController::class)
            ->index(Request::create('', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $rows = $res->getData(true)['data'] ?? [];
        if (empty($rows)) {
            return ['summary' => 'No promo codes found.'];
        }
        return [
            'summary' => count($rows) . ' promo code(s).',
            'table' => self::tbl(
                [$this->col('code', 'Code'), $this->col('use', 'Use'), $this->col('used', 'Redeemed', 'number'),
                    $this->col('cap', 'Cap'), $this->col('expires', 'Expires', 'date'),
                    $this->col('active', 'Active'), $this->col('customer', 'Customer')],
                array_map(fn ($r) => [
                    'code' => $r['code'],
                    'use' => ! empty($r['single_use']) ? 'single' : 'multi',
                    'used' => (int) ($r['redemptions_count'] ?? 0),
                    'cap' => $r['max_redemptions'] ?? '∞',
                    'expires' => $r['expires_at'] ?? null,
                    'active' => ! empty($r['is_active']) ? 'yes' : 'no',
                    'customer' => $r['customer']['name'] ?? '',
                ], $rows)
            ),
        ];
    }

    private function t_simulate_promotion(array $a): array
    {
        $type = $this->posCode($a['type'] ?? '');
        $json = $this->loyaltyPromoJson($a, $type);
        if (isset($json['error'])) {
            return ['summary' => $json['error']];
        }
        $payload = array_filter([
            'name' => trim((string) ($a['name'] ?? '')) !== '' ? trim((string) $a['name']) : null,
            'type' => $type,
            'conditions_json' => $json['conditions'],
            'effects_json' => $json['effects'],
            'days' => isset($a['lookback_days']) ? (int) $a['lookback_days'] : null,
        ], fn ($v) => $v !== null);

        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\PromotionController::class)
            ->simulate(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => 'Simulation result (nothing was saved).', 'data' => $res->getData(true)['data'] ?? []];
    }

    private function t_loyalty_sync_audits(array $a): array
    {
        $status = mb_strtolower(trim((string) ($a['status'] ?? 'all')));
        if (! in_array($status, ['all', 'flagged', 'reviewed', 'resolved'], true)) {
            return ['summary' => "Unknown audit state '{$a['status']}' — use all, flagged, reviewed or resolved."];
        }
        $params = array_filter([
            'status' => $status === 'all' ? null : strtoupper($status),
            'per_page' => $this->limit($a),
            'page' => max(1, (int) ($a['page'] ?? 1)),
        ], fn ($v) => $v !== null);

        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyReportController::class)
            ->audits(Request::create('', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $paged = $res->getData(true);
        $rows = $paged['data'] ?? [];
        $total = (int) ($paged['total'] ?? count($rows));

        if (empty($rows)) {
            return ['summary' => $status === 'all'
                ? 'No offline-sync audits recorded — every till sale synced clean.'
                : "No {$status} sync audits."];
        }

        $flagged = collect($rows)->where('status', 'FLAGGED')->count();
        $byType = collect($rows)->countBy('type')->map(fn ($n, $t) => "{$n} " . $this->loyaltyAuditLabel($t))->implode(', ');

        return [
            'summary' => "{$total} sync audit(s)"
                . ($flagged ? " — {$flagged} on this page still flagged for review" : '')
                . ". {$byType}.",
            'table' => self::tbl(
                [$this->col('date', 'Date', 'date'), $this->col('sale', 'Sale'),
                    $this->col('flag', 'Flag'), $this->col('detail', 'What happened'),
                    $this->col('device', 'Device'), $this->col('state', 'State')],
                collect($rows)->map(fn ($r) => [
                    'date' => $r['created_at'] ?? null,
                    'sale' => $r['sale']['invoice_no'] ?? ($r['offline_ref'] ?? '—'),
                    'flag' => $this->loyaltyAuditLabel($r['type'] ?? ''),
                    'detail' => $this->loyaltyAuditDetail($r),
                    'device' => $r['device_id'] ?? '—',
                    'state' => mb_strtolower((string) ($r['status'] ?? 'flagged')),
                ])->all()
            ),
        ];
    }

    /** English label for an audit type — never the raw code. */
    private function loyaltyAuditLabel(string $type): string
    {
        return match ($type) {
            'TOTAL_DISCREPANCY' => 'total drifted',
            'SINGLE_USE_REUSED' => 'single-use code reused',
            'POINTS_OVERDRAFT' => 'points overdraft',
            'PROMO_VERSION_MISMATCH' => 'stale promotion version',
            'POINTS_REDEMPTION_MISMATCH' => 'redemption mismatch',
            default => 'sync flag',
        };
    }

    /** English explanation of one audit row from its detail payload. */
    private function loyaltyAuditDetail(array $row): string
    {
        $d = is_array($row['details_json'] ?? null) ? $row['details_json'] : [];
        return match ($row['type'] ?? '') {
            'TOTAL_DISCREPANCY' => 'the till recorded ' . number_format((float) ($d['client_total'] ?? 0), 2)
                . ' but the server priced ' . number_format((float) ($d['server_total'] ?? 0), 2),
            'SINGLE_USE_REUSED' => "code " . ($d['code'] ?? '?')
                . " — meant for one use — has now been redeemed " . (int) ($d['redemptions_count'] ?? 0) . ' times',
            'POINTS_OVERDRAFT' => 'points were spent on another till while this one was offline — '
                . (\App\Models\POSbot\Customer::find($d['customer_id'] ?? 0)?->name ?? 'the customer')
                . "'s balance went to " . (int) ($d['balance'] ?? 0) . ' points',
            'PROMO_VERSION_MISMATCH' => 'promotion ' . (\Modules\LoyaltyPromotions\Models\LpPromotion::find($d['promotion_id'] ?? 0)?->name ?? 'rules')
                . ' were edited after the till synced — it priced with the older version',
            'POINTS_REDEMPTION_MISMATCH' => 'the till took ' . (int) ($d['client_redeemed'] ?? 0)
                . ' points, the server honoured ' . (int) ($d['server_redeemed'] ?? 0),
            default => 'a synced offline sale needs a look',
        };
    }

    private function t_validate_promo_code(array $a): array
    {
        $code = strtoupper(trim((string) ($a['code'] ?? '')));
        if ($code === '') {
            return ['summary' => 'Which code? Give it in quotes, e.g. SAVE10.'];
        }

        $payload = ['code' => $code];
        $customerName = null;
        if (! empty($a['customer'])) {
            $c = $this->resolveCustomer((string) $a['customer']);
            if (! $c instanceof Customer) {
                return $this->docResolutionMiss($c, 'customer', $a['customer']);
            }
            $payload['customer_id'] = $c->id;
            $customerName = $c->name;
        }

        $res = app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyPosApiController::class)
            ->validateCode(Request::create('', 'POST', $payload));
        $body = $res->getData(true);

        if ($res->getStatusCode() >= 400) {
            $reason = mb_strtolower((string) ($body['message'] ?? 'the code is not valid'));
            // strip the leading "This"/"The" so it reads naturally after our dash
            $reason = preg_replace('/^(this|the) /', '', $reason);
            if (! $customerName && str_contains($reason, 'not valid for this customer')) {
                $reason = 'it is locked to a specific customer — name the customer and I can check whether it is theirs';
            }
            return ['summary' => "Code {$code} would be declined at the till — {$reason}"];
        }

        $data = $body['data'] ?? [];
        $promo = $data['promotion'] ?? [];
        $rule = $this->loyaltyPromoRuleText(
            $promo['type'] ?? '',
            is_array($promo['conditions'] ?? null) ? $promo['conditions'] : [],
            is_array($promo['effects'] ?? null) ? $promo['effects'] : []
        );
        $what = $rule !== '' && $rule !== ($promo['type'] ?? '') ? " — {$rule}" : '';
        $for = $customerName ? " for {$customerName}" : '';
        return ['summary' => "Code {$code} works{$for} — it triggers \"{$promo['name']}\" ({$this->posLabel($promo['type'] ?? '')}{$what})."];
    }

    // =====================================================================
    // Writes — preview → confirm_token → real controller
    // =====================================================================

    private function t_resolve_loyalty_audit(array $a, $user): array
    {
        $target = mb_strtolower(trim((string) ($a['status'] ?? '')));
        $map = ['reviewed' => 'REVIEWED', 'resolved' => 'RESOLVED'];
        if (! isset($map[$target])) {
            return ['summary' => "Say 'reviewed' (seen, keep watching) or 'resolved' (sorted, close it)."];
        }

        $audit = $this->resolveSyncAudit($a['audit'] ?? '');
        if (! $audit instanceof LpOfflineAudit) {
            if ($audit instanceof \Illuminate\Support\Collection) {
                return ['summary' => "Several sync audits match '{$a['audit']}' — which one? " . $audit->map(fn ($m) =>
                    ($m->sale?->invoice_no ?? $m->offline_ref ?? 'unknown sale') . ' (' . $this->loyaltyAuditLabel($m->type) . ')'
                )->implode(', ')];
            }
            return ['summary' => "No sync audit matching '{$a['audit']}' — try a sale invoice number or run loyalty_sync_audits for the list."];
        }

        $current = mb_strtolower((string) $audit->status);
        if ($current === 'resolved' && $target === 'resolved') {
            return ['summary' => 'That audit is already resolved — nothing to do.'];
        }

        $what = 'mark the ' . $this->loyaltyAuditLabel($audit->type)
            . ' audit on ' . ($audit->sale?->invoice_no ?? $audit->offline_ref ?? 'an offline sale')
            . " as {$target}"
            . ($current === 'resolved' ? ' (re-opening it)' : '')
            . (! empty($a['note']) ? ' — your note is recorded with it' : '');
        $scope = 'auditresolve:' . $audit->id . ':' . $map[$target] . ':' . $audit->updated_at;
        if (! self::confirmTokenValid($a, 'resolve_loyalty_audit', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'resolve_loyalty_audit', $scope, $what);
        }

        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyReportController::class)
            ->resolveAudit(Request::create('', 'POST', [
                'status' => $map[$target],
                'note' => isset($a['note']) ? trim((string) $a['note']) : null,
            ]), $audit));
        if (is_array($res)) {
            return $res;
        }
        $inv = $audit->sale?->invoice_no ?? $audit->offline_ref ?? 'the sale';
        return ['summary' => "Marked the audit on {$inv} as {$target}. " . ($target === 'resolved' ? 'It is closed — flagged count drops on the overview.' : 'It stays on the list marked reviewed until someone resolves it.')];
    }

    /** Resolve an audit by invoice number, offline ref, or position in the flagged list ("first"/"second"/1/2). */
    private function resolveSyncAudit($ref): LpOfflineAudit|\Illuminate\Support\Collection|null
    {
        $ref = trim((string) $ref);
        if ($ref === '') {
            return null;
        }
        $ordinals = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'fifth' => 5];
        $pos = $ordinals[mb_strtolower($ref)] ?? (ctype_digit($ref) ? (int) $ref : 0);
        if ($pos > 0) {
            return LpOfflineAudit::query()->where('status', 'FLAGGED')->latest()->skip($pos - 1)->first();
        }
        $q = LpOfflineAudit::query()->with('sale:id,invoice_no')
            ->where(fn ($w) => $w->whereRaw('LOWER(offline_ref) = ?', [mb_strtolower($ref)])
                ->orWhereHas('sale', fn ($s) => $s->whereRaw('LOWER(invoice_no) = ?', [mb_strtolower($ref)])));
        $exact = $q->latest()->get();
        if ($exact->isNotEmpty()) {
            return $exact->count() === 1 ? $exact->first() : $exact->take(8);
        }
        $like = LpOfflineAudit::query()->with('sale:id,invoice_no')
            ->where(fn ($w) => $w->where('offline_ref', 'like', "%{$ref}%")
                ->orWhereHas('sale', fn ($s) => $s->where('invoice_no', 'like', "%{$ref}%")))
            ->latest()->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function t_adjust_loyalty_points(array $a, $user): array
    {
        $customer = $this->resolveCustomer(trim((string) ($a['customer'] ?? '')));
        if (! $customer instanceof Customer) {
            return $this->docResolutionMiss($customer, 'customer', $a['customer'] ?? '');
        }
        $points = (int) ($a['points'] ?? 0);
        if ($points === 0) {
            return ['summary' => 'points must be a non-zero integer — +100 adds, -50 removes.'];
        }
        $reason = trim((string) ($a['reason'] ?? ''));
        if (strlen($reason) < 3) {
            return ['summary' => 'reason is required (min 3 chars) — it is recorded on the ledger.'];
        }
        $account = LpLoyaltyAccount::withoutGlobalScopes()
            ->where('company_id', (int) session('current_company_id'))
            ->where('customer_id', $customer->id)->first();
        $balance = (int) ($account?->current_balance ?? 0);

        $scope = 'lpadj:' . $customer->id . ':' . md5(json_encode([$points, $reason]));
        if (! self::confirmTokenValid($a, 'adjust_loyalty_points', $scope, $user)) {
            return [
                'summary' => "PREVIEW ONLY — nothing posted yet: {$customer->name} balance {$balance} → " . ($balance + $points)
                    . " pts ({$points}), reason \"{$reason}\". Show this, ask the user to confirm, then call again with confirm_token.",
                'data' => [
                    'customer' => $customer->name,
                    'balance_before' => $balance,
                    'balance_after' => $balance + $points,
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->loyaltyPending($user, 'adjust_loyalty_points', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyAccountController::class)
            ->adjust(Request::create('', 'POST', ['delta' => $points, 'reason' => $reason]), $customer->id));
        if (is_array($res)) {
            return $res;
        }
        $summary = $res->getData(true)['summary'] ?? [];
        $newBalance = $summary['account']['current_balance'] ?? $balance + $points;
        return ['summary' => "{$customer->name}: {$points} points posted — balance is now {$newBalance} pts.", 'data' => ['customer' => $customer->name, 'balance' => $newBalance]];
    }

    private function t_create_promotion(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        $type = $this->posCode($a['type'] ?? '');
        if ($name === '' || $type === '') {
            return ['summary' => 'name and type are both required.'];
        }
        $json = $this->loyaltyPromoJson($a, $type);
        if (isset($json['error'])) {
            return ['summary' => $json['error']];
        }
        $payload = array_filter([
            'name' => $name,
            'type' => $type,
            'status' => $this->posCode($a['status'] ?? 'ACTIVE'),
            'starts_at' => $a['starts_at'] ?? null,
            'ends_at' => $a['ends_at'] ?? null,
            'schedule_json' => $json['schedule'],
            'scope_json' => $json['scope'],
            'priority' => isset($a['priority']) ? (int) $a['priority'] : null,
            'stack_group' => trim((string) ($a['stack_group'] ?? '')) !== '' ? trim((string) $a['stack_group']) : null,
            'exclusive' => isset($a['exclusive']) ? (bool) $a['exclusive'] : null,
            'requires_code' => isset($a['requires_code']) ? (bool) $a['requires_code'] : null,
            'min_tier_id' => $json['min_tier_id'],
            'max_redemptions' => isset($a['max_redemptions']) ? (int) $a['max_redemptions'] : null,
            'max_per_customer' => isset($a['max_per_customer']) ? (int) $a['max_per_customer'] : null,
            'conditions_json' => $json['conditions'],
            'effects_json' => $json['effects'],
        ], fn ($v) => $v !== null);

        $scope = 'promo:new:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_promotion', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'create_promotion', $scope, "create promotion \"{$name}\" ({$type}) — " . $this->loyaltyPromoRuleText($type, $json['conditions'] ?? [], $json['effects'] ?? []));
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\PromotionController::class)
            ->store(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $data = $res->getData(true)['data'] ?? [];
        return ['summary' => "Promotion \"{$data['name']}\" created ({$this->posLabel($data['type'])}, status {$this->posLabel($data['status'])}).", 'data' => ['id' => $data['id'] ?? null, 'name' => $data['name'] ?? $name, 'type' => $this->posLabel($data['type'] ?? $type)]];
    }

    private function t_update_promotion(array $a, $user): array
    {
        $promo = $this->resolvePromotion(trim((string) ($a['promotion'] ?? '')));
        if (! $promo instanceof LpPromotion) {
            return $this->docResolutionMiss($promo, 'promotion', $a['promotion'] ?? '');
        }
        $type = $this->posCode($a['type'] ?? $promo->type);
        $json = $this->loyaltyPromoJson($a, $type, $promo);
        if (isset($json['error'])) {
            return ['summary' => $json['error']];
        }
        $payload = [];
        foreach (['name', 'status', 'starts_at', 'ends_at', 'stack_group', 'exclusive', 'requires_code', 'priority', 'max_redemptions', 'max_per_customer'] as $k) {
            if (array_key_exists($k, $a) && $a[$k] !== null && $a[$k] !== '') {
                $payload[$k] = $k === 'status' ? $this->posCode($a[$k]) : $a[$k];
            }
        }
        if (isset($a['type'])) {
            $payload['type'] = $type;
        }
        if ($json['min_tier_id'] !== null) {
            $payload['min_tier_id'] = $json['min_tier_id'];
        }
        foreach (['conditions' => 'conditions_json', 'effects' => 'effects_json', 'scope' => 'scope_json', 'schedule' => 'schedule_json'] as $src => $key) {
            if ($json[$src] !== null) {
                $payload[$key] = $json[$src];
            }
        }
        if (empty($payload)) {
            return ['summary' => 'Nothing to update — pass at least one field to change.'];
        }

        $scope = 'promo:' . $promo->id . ':' . $promo->updated_at . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_promotion', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'update_promotion', $scope, "update promotion \"{$promo->name}\" — changed fields: " . implode(', ', array_keys($payload)));
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\PromotionController::class)
            ->update(Request::create('', 'PUT', $payload), $promo));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Promotion \"{$promo->fresh()->name}\" updated.", 'data' => ['id' => $promo->id, 'name' => $promo->fresh()->name]];
    }

    private function t_delete_promotion(array $a, $user): array
    {
        $promo = $this->resolvePromotion(trim((string) ($a['promotion'] ?? '')));
        if (! $promo instanceof LpPromotion) {
            return $this->docResolutionMiss($promo, 'promotion', $a['promotion'] ?? '');
        }
        $scope = 'promodel:' . $promo->id . ':' . $promo->updated_at;
        if (! self::confirmTokenValid($a, 'delete_promotion', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'delete_promotion', $scope, "delete promotion \"{$promo->name}\" ({$this->posLabel($promo->type)}, {$this->posLabel($promo->status)}) — it stops applying immediately; its promo codes stop working");
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\PromotionController::class)->destroy($promo));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Promotion \"{$promo->name}\" deleted.", 'data' => ['id' => $promo->id]];
    }

    private function t_create_promo_code(array $a, $user): array
    {
        $promo = $this->resolvePromotion(trim((string) ($a['promotion'] ?? '')));
        if (! $promo instanceof LpPromotion) {
            return $this->docResolutionMiss($promo, 'promotion', $a['promotion'] ?? '');
        }
        $bulk = ! empty($a['bulk']);
        $payload = ['promotion_id' => $promo->id];
        if ($bulk) {
            $count = (int) ($a['count'] ?? 0);
            if ($count < 1 || $count > 1000) {
                return ['summary' => 'bulk needs count between 1 and 1000.'];
            }
            $payload += array_filter([
                'is_bulk' => true,
                'count' => $count,
                'prefix' => trim((string) ($a['prefix'] ?? '')) !== '' ? strtoupper(trim((string) $a['prefix'])) : null,
                'length' => isset($a['length']) ? (int) $a['length'] : null,
            ], fn ($v) => $v !== null);
            $label = "generate {$count} bulk promo code(s) on \"{$promo->name}\"" . (! empty($payload['prefix']) ? " with prefix {$payload['prefix']}" : '');
        } else {
            $code = strtoupper(trim((string) ($a['code'] ?? '')));
            if ($code === '') {
                return ['summary' => 'code is required for a single promo code — or set bulk:true to generate a batch.'];
            }
            $payload['code'] = $code;
            $payload += array_filter([
                'single_use' => isset($a['single_use']) ? (bool) $a['single_use'] : null,
                'max_redemptions' => isset($a['max_redemptions']) ? (int) $a['max_redemptions'] : null,
                'expires_at' => $a['expires_at'] ?? null,
            ], fn ($v) => $v !== null);
            if (! empty($a['customer'])) {
                $c = $this->resolveCustomer((string) $a['customer']);
                if (! $c instanceof Customer) {
                    return $this->docResolutionMiss($c, 'customer', $a['customer']);
                }
                $payload['customer_id'] = $c->id;
            }
            $label = "create promo code {$code} on \"{$promo->name}\"" . (! empty($payload['single_use']) ? ' (single-use)' : '');
        }

        $scope = 'pcode:new:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_promo_code', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'create_promo_code', $scope, $label);
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\PromoCodeController::class)
            ->store(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $msg = $bulk ? ($body['message'] ?? 'Codes generated') : "Promo code {$payload['code']} created on \"{$promo->name}\".";
        return ['summary' => $msg, 'data' => $body['data'] ?? ['count' => $body['count'] ?? null]];
    }

    private function t_update_promo_code(array $a, $user): array
    {
        $code = $this->resolvePromoCode(trim((string) ($a['code'] ?? '')));
        if (! $code instanceof LpPromoCode) {
            return $this->docResolutionMiss($code, 'promo code', $a['code'] ?? '');
        }
        $payload = array_filter([
            'is_active' => isset($a['is_active']) ? (bool) $a['is_active'] : null,
            'expires_at' => $a['expires_at'] ?? null,
            'max_redemptions' => isset($a['max_redemptions']) ? (int) $a['max_redemptions'] : null,
        ], fn ($v) => $v !== null);
        if (empty($payload)) {
            return ['summary' => 'Nothing to update — pass is_active, expires_at or max_redemptions.'];
        }
        $scope = 'pcode:' . $code->id . ':' . $code->updated_at . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_promo_code', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'update_promo_code', $scope, "update promo code {$code->code} — changed fields: " . implode(', ', array_keys($payload)));
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\PromoCodeController::class)
            ->update(Request::create('', 'PUT', $payload), $code));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Promo code {$code->code} updated.", 'data' => ['code' => $code->code]];
    }

    private function t_delete_promo_code(array $a, $user): array
    {
        $code = $this->resolvePromoCode(trim((string) ($a['code'] ?? '')));
        if (! $code instanceof LpPromoCode) {
            return $this->docResolutionMiss($code, 'promo code', $a['code'] ?? '');
        }
        $scope = 'pcodedel:' . $code->id . ':' . $code->updated_at;
        if (! self::confirmTokenValid($a, 'delete_promo_code', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'delete_promo_code', $scope, "delete promo code {$code->code} (on \"{$code->promotion?->name}\", {$code->redemptions_count} redemptions so far)");
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\PromoCodeController::class)->destroy($code));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Promo code {$code->code} deleted.", 'data' => ['code' => $code->code]];
    }

    private function t_update_loyalty_program(array $a, $user): array
    {
        $companyId = (int) session('current_company_id');
        $current = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();
        // The controller requires every field — merge edits onto live values.
        $payload = [
            'is_active' => $a['is_active'] ?? ($current?->is_active ?? true),
            'program_name' => trim((string) ($a['program_name'] ?? $current?->program_name ?? 'Loyalty Rewards')),
            'earn_rate' => (float) ($a['earn_rate'] ?? $current?->earn_rate ?? 1.0),
            'point_value' => (float) ($a['point_value'] ?? $current?->point_value ?? 0.01),
            'min_points_to_redeem' => (int) ($a['min_points_to_redeem'] ?? $current?->min_points_to_redeem ?? 100),
            'max_points_per_order' => $a['max_points_per_order'] ?? $current?->max_points_per_order,
            'max_discount_percentage' => (float) ($a['max_discount_percentage'] ?? $current?->max_discount_percentage ?? 100),
            'offline_max_points' => $a['offline_max_points'] ?? $current?->offline_max_points,
            'expiry_months' => $a['expiry_months'] ?? $current?->expiry_months ?? 12,
            'rounding_rule' => $this->posCode($a['rounding_rule'] ?? $current?->rounding_rule ?? 'ROUND'),
        ];
        $changes = [];
        foreach ($payload as $k => $v) {
            if ($current === null || (string) ($current->{$k} ?? '') !== (string) ($v ?? '')) {
                $changes[] = $k;
            }
        }
        if ($current !== null && empty($changes)) {
            return ['summary' => 'Program already has exactly those settings — nothing to change.'];
        }
        $scope = 'lpprog:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_loyalty_program', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'update_loyalty_program', $scope,
                "update loyalty program \"{$payload['program_name']}\" — changed fields: " . implode(', ', $changes)
                . '. Applies to how every future sale earns and redeems points');
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyProgramController::class)
            ->update(Request::create('', 'PUT', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Loyalty program \"{$payload['program_name']}\" settings updated.", 'data' => ['changed' => $changes]];
    }

    private function t_create_loyalty_tier(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '' || ! isset($a['threshold']) || ! isset($a['earn_multiplier']) || ! isset($a['priority'])) {
            return ['summary' => 'name, threshold, earn_multiplier and priority are all required.'];
        }
        $payload = [
            'name' => $name,
            'threshold' => (float) $a['threshold'],
            'earn_multiplier' => (float) $a['earn_multiplier'],
            'color' => trim((string) ($a['color'] ?? '')) !== '' ? trim((string) $a['color']) : '#6366f1',
            'priority' => (int) $a['priority'],
        ];
        $scope = 'lptier:new:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_loyalty_tier', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'create_loyalty_tier', $scope,
                "create tier \"{$name}\" — spend ≥ {$payload['threshold']} earns ×{$payload['earn_multiplier']} (priority {$payload['priority']})");
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyProgramController::class)
            ->storeTier(Request::create('', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Tier \"{$name}\" created (×{$payload['earn_multiplier']} at ≥ {$payload['threshold']} spend).", 'data' => ['name' => $name]];
    }

    private function t_update_loyalty_tier(array $a, $user): array
    {
        $tier = $this->resolveTier(trim((string) ($a['tier'] ?? '')));
        if (! $tier instanceof LpLoyaltyTier) {
            return $this->docResolutionMiss($tier, 'tier', $a['tier'] ?? '');
        }
        $payload = array_filter([
            'name' => trim((string) ($a['name'] ?? '')) !== '' ? trim((string) $a['name']) : null,
            'threshold' => isset($a['threshold']) ? (float) $a['threshold'] : null,
            'earn_multiplier' => isset($a['earn_multiplier']) ? (float) $a['earn_multiplier'] : null,
            'color' => trim((string) ($a['color'] ?? '')) !== '' ? trim((string) $a['color']) : null,
            'priority' => isset($a['priority']) ? (int) $a['priority'] : null,
        ], fn ($v) => $v !== null);
        if (empty($payload)) {
            return ['summary' => 'Nothing to update — pass name, threshold, earn_multiplier, color or priority.'];
        }
        $scope = 'lptier:' . $tier->id . ':' . $tier->updated_at . ':' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_loyalty_tier', $scope, $user)) {
            return $this->promotionPreview($a, $user, 'update_loyalty_tier', $scope, "update tier \"{$tier->name}\" — changed fields: " . implode(', ', array_keys($payload)));
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyProgramController::class)
            ->updateTier(Request::create('', 'PUT', $payload), $tier));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Tier \"{$tier->fresh()->name}\" updated.", 'data' => ['id' => $tier->id]];
    }

    private function t_delete_loyalty_tier(array $a, $user): array
    {
        $tier = $this->resolveTier(trim((string) ($a['tier'] ?? '')));
        if (! $tier instanceof LpLoyaltyTier) {
            return $this->docResolutionMiss($tier, 'tier', $a['tier'] ?? '');
        }
        $scope = 'lptierdel:' . $tier->id . ':' . $tier->updated_at;
        if (! self::confirmTokenValid($a, 'delete_loyalty_tier', $scope, $user)) {
            $holders = LpLoyaltyAccount::withoutGlobalScopes()->where('company_id', (int) session('current_company_id'))
                ->where('tier_id', $tier->id)->count();
            return $this->promotionPreview($a, $user, 'delete_loyalty_tier', $scope,
                "delete tier \"{$tier->name}\" (×{$tier->earn_multiplier}, threshold {$tier->threshold}) — {$holders} customer account(s) currently sit on it");
        }
        $res = $this->callSalesEndpoint(fn () => app(\Modules\LoyaltyPromotions\Http\Controllers\LoyaltyProgramController::class)->destroyTier($tier));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Tier \"{$tier->name}\" deleted.", 'data' => ['id' => $tier->id]];
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /**
     * Map friendly tool params onto the engine's conditions/effects/scope/
     * schedule JSON. For updates ($existing set) merges over the stored JSON —
     * absent keys keep their stored values.
     */
    private function loyaltyPromoJson(array $a, string $type, ?LpPromotion $existing = null): array
    {
        $conditions = $existing ? (array) ($existing->conditions_json ?? []) : [];
        $effects = $existing ? (array) ($existing->effects_json ?? []) : [];
        $scope = $existing ? (array) ($existing->scope_json ?? []) : [];
        $schedule = $existing ? (array) ($existing->schedule_json ?? []) : [];
        $condChanged = $effChanged = $scopeChanged = $schedChanged = false;

        foreach ([['min_spend', 'min_spend', 'float'], ['min_quantity', 'min_quantity', 'float'], ['buy_quantity', 'buy_quantity', 'int']] as [$arg, $key, $cast]) {
            if (isset($a[$arg])) {
                $conditions[$key] = $cast === 'int' ? (int) $a[$arg] : (float) $a[$arg];
                $condChanged = true;
            }
        }
        if (isset($a['products'])) {
            $ids = $this->resolveProductIds((array) $a['products']);
            if (is_string($ids)) {
                return ['error' => $ids];
            }
            $key = $type === 'BUNDLE' ? 'bundle_product_ids' : 'product_ids';
            unset($conditions['bundle_product_ids'], $conditions['product_ids']);
            $conditions[$key] = $ids;
            $condChanged = true;
        }
        if (isset($a['categories'])) {
            $ids = [];
            foreach ((array) $a['categories'] as $ref) {
                $cat = \App\Models\POSbot\ProductCategory::query()
                    ->where('name', 'like', '%' . trim((string) $ref) . '%')->orderBy('name')->first();
                if (! $cat) {
                    return ['error' => "No product category matching '{$ref}'."];
                }
                $ids[] = $cat->id;
            }
            $conditions['category_ids'] = array_values(array_unique($ids));
            $condChanged = true;
        }

        foreach ([['discount_percent', 'percent'], ['discount_amount', 'amount'], ['get_quantity', 'get_quantity'],
            ['get_discount_percent', 'discount_percent'], ['bundle_price', 'bundle_price'], ['free_count', 'free_count']] as [$arg, $key]) {
            if (isset($a[$arg])) {
                $effects[$key] = is_int($a[$arg]) ? $a[$arg] : (float) $a[$arg];
                $effChanged = true;
            }
        }
        if (isset($a['per_unit'])) {
            $effects['per_unit'] = (bool) $a['per_unit'];
            $effChanged = true;
        }

        if (isset($a['branches'])) {
            $ids = [];
            foreach ((array) $a['branches'] as $ref) {
                $b = \App\Models\Branch::query()->where('is_active', true)
                    ->where(fn ($w) => $w->where('name', 'like', '%' . trim((string) $ref) . '%')->orWhere('code', 'like', '%' . trim((string) $ref) . '%'))
                    ->orderBy('name')->first();
                if (! $b) {
                    return ['error' => "No active branch matching '{$ref}'."];
                }
                $ids[] = $b->id;
            }
            $scope['branch_ids'] = array_values(array_unique($ids));
            $scopeChanged = true;
        }
        if (isset($a['channels'])) {
            $scope['channels'] = array_values(array_map('strval', (array) $a['channels']));
            $scopeChanged = true;
        }

        if (isset($a['schedule_days'])) {
            $dayMap = ['mon' => 1, 'monday' => 1, 'tue' => 2, 'tuesday' => 2, 'wed' => 3, 'wednesday' => 3,
                'thu' => 4, 'thursday' => 4, 'fri' => 5, 'friday' => 5, 'sat' => 6, 'saturday' => 6, 'sun' => 7, 'sunday' => 7];
            $days = [];
            foreach ((array) $a['schedule_days'] as $d) {
                $n = is_numeric($d) ? (int) $d : ($dayMap[mb_strtolower(trim((string) $d))] ?? null);
                if ($n === null || $n < 1 || $n > 7) {
                    return ['error' => "schedule_days takes day names (mon..sun) or ISO numbers 1-7 — got '{$d}'."];
                }
                $days[] = $n;
            }
            $schedule['days'] = array_values(array_unique($days));
            $schedChanged = true;
        }
        if (isset($a['schedule_hours'])) {
            $schedule['hours'] = array_values((array) $a['schedule_hours']);
            $schedChanged = true;
        }

        $minTierId = null;
        if (isset($a['min_tier'])) {
            $tier = $this->resolveTier((string) $a['min_tier']);
            if (! $tier instanceof LpLoyaltyTier) {
                return ['error' => "No loyalty tier matching '{$a['min_tier']}'."];
            }
            $minTierId = $tier->id;
        }

        $pack = fn (array $arr, bool $changed) => $existing ? ($changed ? $arr : null) : ($arr ?: null);
        return [
            'conditions' => $pack($conditions, $condChanged),
            'effects' => $pack($effects, $effChanged),
            'scope' => $pack($scope, $scopeChanged),
            'schedule' => $pack($schedule, $schedChanged),
            'min_tier_id' => $minTierId,
        ];
    }

    /** @return array<int>|string product ids, or an error message */
    private function resolveProductIds(array $refs): array|string
    {
        $ids = [];
        foreach ($refs as $ref) {
            $ref = trim((string) $ref);
            if ($ref === '') {
                continue;
            }
            $p = \App\Models\POSbot\Product::query()
                ->where(fn ($w) => $w->whereRaw('LOWER(sku) = ?', [mb_strtolower($ref)])->orWhere('name', 'like', "%{$ref}%"))
                ->orderBy('name')->first();
            if (! $p) {
                return "No product matching '{$ref}' (SKU or name fragment).";
            }
            $ids[] = $p->id;
        }
        return array_values(array_unique($ids));
    }

    private function resolvePromotion(string $ref): LpPromotion|\Illuminate\Support\Collection|null
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        if (is_numeric($ref)) {
            $byId = LpPromotion::query()->find((int) $ref);
            if ($byId) {
                return $byId;
            }
        }
        $exact = LpPromotion::query()->whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = LpPromotion::query()->where('name', 'like', "%{$ref}%")->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolvePromoCode(string $ref): \Modules\LoyaltyPromotions\Models\LpPromoCode|\Illuminate\Support\Collection|null
    {
        $ref = strtoupper(trim($ref));
        if ($ref === '') {
            return null;
        }
        $exact = \Modules\LoyaltyPromotions\Models\LpPromoCode::query()->where('code', $ref)->first();
        if ($exact) {
            return $exact;
        }
        $like = \Modules\LoyaltyPromotions\Models\LpPromoCode::query()->where('code', 'like', "%{$ref}%")->orderBy('code')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    private function resolveTier(string $ref): ?LpLoyaltyTier
    {
        $ref = trim($ref);
        if ($ref === '') {
            return null;
        }
        return LpLoyaltyTier::withoutGlobalScopes()
            ->where('company_id', (int) session('current_company_id'))
            ->where('name', 'like', "%{$ref}%")->orderBy('priority')->first();
    }

    private function loyaltyPromoRuleText(string $type, array $c, array $e): string
    {
        return match ($type) {
            'PERCENTAGE_DISCOUNT' => ($e['percent'] ?? 0) . '% off' . (isset($c['min_spend']) ? " on orders ≥ {$c['min_spend']}" : ''),
            'FIXED_DISCOUNT' => ($e['amount'] ?? 0) . ' off' . (! empty($e['per_unit']) ? ' per unit' : ''),
            'BOGO' => 'buy ' . ($c['buy_quantity'] ?? 1) . ' get ' . ($e['get_quantity'] ?? 1) . ' at ' . ($e['discount_percent'] ?? 100) . '% off',
            'BUNDLE' => "bundle price {$e['bundle_price']} on " . count((array) ($c['bundle_product_ids'] ?? [])) . ' product(s)',
            'CHEAPEST_FREE' => 'cheapest ' . ($e['free_count'] ?? 1) . " free (min {$c['min_quantity']} items)",
            'TIER_DISCOUNT' => ($e['percent'] ?? 0) . '% × tier multiplier',
            default => $type,
        };
    }

    private function promotionPreview(array $a, $user, string $tool, string $scope, string $what): array
    {
        return [
            'summary' => "PREVIEW ONLY — nothing changed yet: {$what}. Show this, ask the user to confirm, then call again with confirm_token.",
            'data' => [
                'awaiting_confirmation' => true,
                'token_rejected' => ! empty($a['confirm_token']),
                'confirm_token' => $this->loyaltyPending($user, $tool, $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                'expires_minutes' => 10,
            ],
        ];
    }

    private function loyaltyPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        \Illuminate\Support\Facades\Cache::put('assist-loyalty-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingLoyaltyConfirmation($user): ?array
    {
        $pending = \Illuminate\Support\Facades\Cache::get('assist-loyalty-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = \Illuminate\Support\Facades\Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
