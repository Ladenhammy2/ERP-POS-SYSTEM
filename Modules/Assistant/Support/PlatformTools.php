<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Modules\Superadmin\Http\Controllers\AffiliateController;
use Modules\Superadmin\Http\Controllers\BusinessController;
use Modules\Superadmin\Http\Controllers\CouponController;
use Modules\Superadmin\Http\Controllers\DashboardController;
use Modules\Superadmin\Http\Controllers\PackageController;
use Modules\Superadmin\Http\Controllers\SettingController;
use Modules\Superadmin\Http\Controllers\SubscriptionController;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait PlatformTools
{
    /**
     * Read-only window into the platform-owner console. EVERY console WRITE
     * additionally requires `password.confirm` (a fresh re-auth within the
     * password window) — a confirm_token is not a substitute for that second
     * factor, so writes deliberately stay page-side.
     */
    private const PLATFORM_TOOLS = [
        'platform_dashboard' => [
            'description' => 'Superadmin console → Dashboard: the platform KPIs — total/active/suspended businesses, registrations this month, subscriptions grouped by status, payments awaiting review, revenue this month and all time with a 12-month trend, subscriptions expiring in 7 days, active affiliates and pending commission total. Platform owner only.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_platform_dashboard',
        ],
        'platform_businesses' => [
            'description' => 'Superadmin console → Businesses: every company on the platform — name, email, member count, Active/Suspended badge, its latest subscription (package + status + end date) and the owner account. Search name/email, filter active/suspended or by latest-subscription status. Platform owner only; gateway credentials are never returned.',
            'parameters' => ['search' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['all', 'active', 'suspended']],
                'subscription_status' => ['type' => 'string', 'description' => 'Filter by the company\'s LATEST subscription state, e.g. active, trial, pending, expired.'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => null, 'handler' => 't_platform_businesses',
        ],
        'platform_subscriptions' => [
            'description' => 'Superadmin console → Subscriptions: every subscription row across all tenants — company, package, status, start/end and trial dates, price paid and discount. Search by company name, filter by status or package. Platform owner only.',
            'parameters' => ['search' => ['type' => 'string', 'description' => 'Company name fragment'],
                'status' => ['type' => 'string', 'description' => 'e.g. active, trial, pending, expired, cancelled'],
                'package_id' => ['type' => 'integer'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => null, 'handler' => 't_platform_subscriptions',
        ],
        'platform_payments' => [
            'description' => 'Superadmin console → Payments: the offline-payment review queue — defaults to pending. Each row: company, amount + billing currency, method, reference, status, review note, when submitted/reviewed, whether a proof file exists (the file itself never travels through chat). Search company name or reference; filter status (pending|approved|rejected). Platform owner only — approving/rejecting stays on the page behind password re-confirmation.',
            'parameters' => ['search' => ['type' => 'string'],
                'status' => ['type' => 'string', 'enum' => ['pending', 'approved', 'rejected'], 'description' => 'Default pending'],
                'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => null, 'handler' => 't_platform_payments',
        ],
        'platform_packages' => [
            'description' => 'Superadmin console → Packages: the plan catalog every tenant can subscribe to — name, price, interval, trial/grace days, branch/user/product/invoice limits, the enabled-modules allowlist, active flag, sort order and how many subscriptions reference each plan. Search by name. Platform owner only.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => null, 'handler' => 't_platform_packages',
        ],
        'platform_coupons' => [
            'description' => 'Superadmin console → Coupons: every discount code — code, discount type (percent/fixed), amount, max uses, expiry, active flag and redemption count. Search by code. Platform owner only.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => null, 'handler' => 't_platform_coupons',
        ],
        'platform_affiliates' => [
            'description' => 'Superadmin console → Affiliates: every affiliate account — code, owner name/email, referral count, lifetime commission total, active flag, and their recent commission rows (which company\'s payment earned it, amount, status). Search code or owner. Platform owner only.',
            'parameters' => ['search' => ['type' => 'string'], 'page' => ['type' => 'integer'], 'per_page' => ['type' => 'integer']],
            'permission' => null, 'handler' => 't_platform_affiliates',
        ],
        'platform_settings' => [
            'description' => 'Superadmin console → Settings: the platform billing configuration — whether offline payments are enabled, the payment instructions shown at checkout, the support email/phone shown to tenants, and the platform billing currency. Platform owner only.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_platform_settings',
        ],
        'get_platform_guide' => [
            'description' => 'Complete Superadmin console guide: every tab (Dashboard, Businesses, Subscriptions, Payments, Packages, Coupons, Affiliates, Communicator, Settings), what each shows, and the hard rule that every console write requires fresh password re-confirmation — which is why the assistant only reads this surface and points you to the page for actions.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_platform_guide',
        ],
    ];

    /** The console's own `superadmin` middleware, mirrored — flag, not permission. */
    private function platformGate($actor): ?array
    {
        return $actor->isSuperadmin() ? null
            : ['error' => 'The platform console is owner-only — it spans every business on the installation.'];
    }

    private function platformRequest(array $params): Request
    {
        $request = Request::create('superadmin/api/console', 'GET', $params);
        $request->setLaravelSession(request()->hasSession() ? request()->session() : app('session')->driver());
        return $request;
    }

    private function platformPage(callable $call): array
    {
        $body = $call()->getData(true);
        $rows = collect($body['data'] ?? []);
        return [$rows->all(), $body];
    }

    private function platformParams(array $a): array
    {
        $v = Validator::make($a, [
            'search' => 'sometimes|string|max:200', 'page' => 'sometimes|integer|min:1|max:100000',
            'per_page' => 'sometimes|integer|min:1|max:100',
        ])->validate();
        return ['search' => $v['search'] ?? null, 'page' => (int) ($v['page'] ?? 1),
            'per_page' => min(max((int) ($v['per_page'] ?? 25), 1), 100)];
    }

    private function t_platform_dashboard(array $a, $actor): array
    {
        if ($err = $this->platformGate($actor)) return $err;
        $d = app(DashboardController::class)->index()->getData(true)['data'] ?? [];
        return ['summary' => "Platform: {$d['businesses_active']} active / {$d['businesses_suspended']} suspended businesses, "
            ."{$d['payments_pending']} payments awaiting review, {$d['expiring_in_7_days']} subscriptions expiring within 7 days.",
            'data' => $d];
    }

    private function t_platform_businesses(array $a, $actor): array
    {
        if ($err = $this->platformGate($actor)) return $err;
        $p = $this->platformParams($a);
        $v = Validator::make($a, ['status' => 'sometimes|in:all,active,suspended', 'subscription_status' => 'sometimes|string|max:30'])->validate();
        $params = array_filter(['search' => $p['search'], 'page' => $p['page'], 'per_page' => $p['per_page'],
            'is_active' => isset($v['status']) && $v['status'] !== 'all' ? ($v['status'] === 'active' ? '1' : '0') : null,
            'subscription_status' => $v['subscription_status'] ?? null], fn ($x) => $x !== null);
        [$rows, $body] = $this->platformPage(fn () => app(BusinessController::class)->index($this->platformRequest($params)));
        // The console serializes full company rows — gateway configs carry
        // live secrets and never transit chat, even for the owner.
        $rows = array_map(fn ($c) => Arr::except($c, ['email_gateway_config', 'sms_gateway_config']), $rows);
        return ['summary' => ($body['total'] ?? count($rows)).' businesses on the platform.',
            'data' => Arr::except($body, 'data'),
            'table' => ['columns' => ['id', 'name', 'email', 'users_count', 'is_active', 'subscription', 'owner'],
                'rows' => $rows]];
    }

    private function t_platform_subscriptions(array $a, $actor): array
    {
        if ($err = $this->platformGate($actor)) return $err;
        $p = $this->platformParams($a);
        $v = Validator::make($a, ['status' => 'sometimes|string|max:30', 'package_id' => 'sometimes|integer|min:1'])->validate();
        $params = array_filter(['search' => $p['search'], 'page' => $p['page'], 'per_page' => $p['per_page'],
            'status' => $v['status'] ?? null, 'package_id' => $v['package_id'] ?? null], fn ($x) => $x !== null);
        [$rows, $body] = $this->platformPage(fn () => app(SubscriptionController::class)->index($this->platformRequest($params)));
        return ['summary' => ($body['total'] ?? count($rows)).' subscription rows across all businesses.',
            'data' => Arr::except($body, 'data'),
            'table' => ['columns' => ['id', 'company', 'package', 'status', 'starts_at', 'ends_at', 'trial_ends_at', 'price_paid', 'discount_amount'],
                'rows' => $rows]];
    }

    private function t_platform_payments(array $a, $actor): array
    {
        if ($err = $this->platformGate($actor)) return $err;
        $p = $this->platformParams($a);
        $v = Validator::make($a, ['status' => 'sometimes|in:pending,approved,rejected'])->validate();
        $params = array_filter(['search' => $p['search'], 'page' => $p['page'], 'per_page' => $p['per_page'],
            'status' => $v['status'] ?? 'pending'], fn ($x) => $x !== null);
        [$rows, $body] = $this->platformPage(fn () => app(SubscriptionController::class)->payments($this->platformRequest($params)));
        // Internal storage path is plumbing — expose only whether a proof exists.
        $rows = array_map(fn ($r) => Arr::except($r, ['proof_path']) + ['has_proof' => ! empty($r['proof_path'] ?? null)], $rows);
        return ['summary' => ($body['total'] ?? count($rows)).' payments in the '.($params['status']).' queue. Review and approve/reject on the Superadmin → Payments tab (password re-confirmation required).',
            'data' => Arr::except($body, 'data'),
            'table' => ['columns' => ['id', 'company', 'amount', 'method', 'reference', 'payer_note', 'status', 'review_note', 'has_proof', 'created_at', 'reviewed_at'],
                'rows' => $rows]];
    }

    private function t_platform_packages(array $a, $actor): array
    {
        if ($err = $this->platformGate($actor)) return $err;
        $p = $this->platformParams($a);
        $params = array_filter(['search' => $p['search'], 'page' => $p['page'], 'per_page' => $p['per_page']], fn ($x) => $x !== null);
        [$rows, $body] = $this->platformPage(fn () => app(PackageController::class)->index($this->platformRequest($params)));
        return ['summary' => ($body['total'] ?? count($rows)).' packages in the catalog.',
            'data' => Arr::except($body, 'data'),
            'table' => ['columns' => ['id', 'name', 'price', 'interval', 'trial_days', 'grace_days', 'branch_limit', 'user_limit', 'product_limit', 'invoice_limit', 'enabled_modules', 'is_active', 'sort_order', 'subscriptions_count'],
                'rows' => $rows]];
    }

    private function t_platform_coupons(array $a, $actor): array
    {
        if ($err = $this->platformGate($actor)) return $err;
        $p = $this->platformParams($a);
        $params = array_filter(['search' => $p['search'], 'page' => $p['page'], 'per_page' => $p['per_page']], fn ($x) => $x !== null);
        [$rows, $body] = $this->platformPage(fn () => app(CouponController::class)->index($this->platformRequest($params)));
        return ['summary' => ($body['total'] ?? count($rows)).' coupons defined.',
            'data' => Arr::except($body, 'data'),
            'table' => ['columns' => ['id', 'code', 'discount_type', 'amount', 'max_uses', 'expires_at', 'is_active'],
                'rows' => $rows]];
    }

    private function t_platform_affiliates(array $a, $actor): array
    {
        if ($err = $this->platformGate($actor)) return $err;
        $p = $this->platformParams($a);
        $params = array_filter(['search' => $p['search'], 'page' => $p['page'], 'per_page' => $p['per_page']], fn ($x) => $x !== null);
        [$rows, $body] = $this->platformPage(fn () => app(AffiliateController::class)->index($this->platformRequest($params)));
        return ['summary' => ($body['total'] ?? count($rows)).' affiliates registered.',
            'data' => Arr::except($body, 'data'),
            'table' => ['columns' => ['id', 'code', 'user', 'referrals_count', 'commissions_sum_amount', 'is_active', 'commission_list'],
                'rows' => $rows]];
    }

    private function t_platform_settings(array $a, $actor): array
    {
        if ($err = $this->platformGate($actor)) return $err;
        $d = app(SettingController::class)->show()->getData(true)['data'] ?? [];
        return ['summary' => 'Platform billing settings — offline payments '.($d['enable_offline_payment'] ? 'ENABLED' : 'disabled').", billing currency {$d['billing_currency']}.",
            'data' => $d];
    }

    private function t_get_platform_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'Superadmin console — every tab, and the password-gate rule that keeps writes on the page.', 'title' => 'Platform console — complete guide', 'steps' => [
            'The Superadmin console is the platform owner\'s control room — it sees EVERY business on the installation, not one tenant. Only accounts flagged as platform owner can open it; membership and role grants never substitute.',
            'Dashboard tab: platform KPIs — businesses total/active/suspended, registrations this month, subscriptions grouped by status, payments awaiting review, revenue this month and all time with a 12-month trend, subscriptions expiring inside 7 days, active affiliates and pending commission totals.',
            'Businesses tab: every company with member count, its latest subscription and owner. Actions: suspend/activate (tenant-wide lock or unlock — every user of that business), assign-package (grant or change a plan directly, no payment), and impersonate (sign in as the business owner for support).',
            'Subscriptions tab: every subscription row across all tenants — company, package, status, start/end and trial dates, price paid, discount.',
            'Payments tab: the offline-payment review queue. A pending payment has an uploaded proof (image/PDF, sandboxed). Approve activates or extends the subscription — from now, or from the current end date so paid days are never lost. Reject releases the coupon and lets a prior live plan resurface.',
            'Packages tab: the plan catalog — name, price, interval, trial/grace days, branch/user/product/invoice limits, an enabled-modules allowlist that can gate whole modules per company, active flag and sort order. Packages in use by subscriptions are deactivated, not deleted.',
            'Coupons tab: discount codes — percent or fixed, max uses, expiry, one redemption per tenant. Redeemed coupons are deactivated, not deleted.',
            'Affiliates tab: referral partners — code, owner, referral count, commission totals and per-payment commission rows; marking a commission paid is a real-money action.',
            'Communicator tab: mass-mail to tenants — additionally rate-limited per operator.',
            'Settings tab: billing configuration — offline payments on/off, the payment instructions shown at checkout, support contact details, and the platform billing currency (distinct from each company\'s own currency).',
            'THE GATE: every console WRITE — suspend, assign, approve, impersonate, package/coupon/affiliate/settings edits, mass-mail — requires a fresh password re-confirmation (the 5-minute password.confirm window). That is a deliberate second factor a chat confirmation token cannot replace, which is why the assistant only READS this surface: it will show you the queue and the numbers, then point you to the console to act.',
            'Assistant tools: platform_dashboard, platform_businesses, platform_subscriptions, platform_payments (the review queue, default pending), platform_packages, platform_coupons, platform_affiliates, platform_settings — all read-only, all refusing non-owner accounts. Impersonation, approvals, suspensions, assignments, edits and mass-mail stay on the page.',
        ], 'action' => $actor->isSuperadmin() ? ['type' => 'navigate', 'key' => 'superadmin', 'label' => 'Superadmin'] : null], fn ($v) => $v !== null);
    }
}
