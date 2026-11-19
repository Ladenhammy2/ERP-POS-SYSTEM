<?php

namespace Modules\Assistant\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Modules\Superadmin\Http\Controllers\CouponController;
use Modules\Superadmin\Http\Controllers\MySubscriptionController;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaSetting;
use Symfony\Component\HttpKernel\Exception\HttpException;

trait SubscriptionTools
{
    private const SUBSCRIPTION_TOOLS = [
        'my_subscription' => [
            'description' => 'The My Subscription page for YOUR ACTIVE company: current plan and status (live | trial | grace | pending | expired | none), package name/price/interval in the PLATFORM billing currency (not your company currency), trial/renewal end dates, discount applied, live usage vs package limits (branches, users, products — NULL limit means unlimited), any pending payment awaiting platform-owner review (amount, reference, whether a proof was uploaded), the full active package catalog, and whether offline payments are enabled with the payment instructions.',
            'parameters' => [],
            'permission' => 'subscription.view', 'handler' => 't_my_subscription',
        ],
        'apply_subscription_coupon' => [
            'description' => 'Preview a coupon code against a package BEFORE checkout — same check the Apply button runs: existence, active, not expired, under max uses, and not already redeemed by THIS company (one redemption per tenant). Returns the discount and the total you would pay. Does NOT consume the coupon — that only happens atomically inside a confirmed checkout.',
            'parameters' => ['code' => ['type' => 'string', 'required' => true], 'package_id' => ['type' => 'integer', 'required' => true]],
            'permission' => 'subscription.view', 'handler' => 't_apply_subscription_coupon',
        ],
        'subscription_checkout' => [
            'description' => 'Submit a plan purchase/change for the ACTIVE company — creates a PENDING subscription and PENDING offline payment awaiting platform-owner review (not instant activation). Required: package_id from my_subscription. Optional: coupon code, transaction reference, payer note. Requires offline payments enabled. A new checkout SUPERSEDES any earlier pending checkout (its pending payments are auto-rejected and its pending subscription cancelled — only one is ever reviewable). The payment proof file itself must be uploaded on the My Subscription page — chat cannot carry files. Preview + explicit confirmation + confirm_token.',
            'parameters' => ['package_id' => ['type' => 'integer', 'required' => true],
                'coupon' => ['type' => 'string'], 'reference' => ['type' => 'string'], 'note' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string']],
            'permission' => 'subscription.view', 'handler' => 't_subscription_checkout',
        ],
        'get_subscription_guide' => [
            'description' => 'Complete My Subscription page guide and lifecycle explainer: what every status means (live, trial, grace, pending review, expired, none), the trial→end→grace→expired→lockout arc, how pending checkouts and payment proofs work, coupon rules, usage-vs-limit bars, billing currency vs company currency, who approves payments, what the lock screen shows owners vs employees, renewal/extension semantics, and what lives on the platform-owner side instead.',
            'parameters' => [],
            'permission' => null, 'handler' => 't_get_subscription_guide',
        ],
    ];

    private function subscriptionRequest(string $method, string $uri, array $payload = []): Request
    {
        $request = Request::create($uri, $method, $payload);
        $request->setLaravelSession(request()->hasSession() ? request()->session() : app('session')->driver());
        return $request;
    }

    private function callSubscriptionController(callable $call): array
    {
        try {
            $response = $call();
            $body = $response->getData(true);
            return [$response->getStatusCode() < 400 ? 'summary' : 'error' => $body['message'] ?? 'Subscription operation failed.', 'data' => $body['data'] ?? Arr::except($body, 'message')];
        } catch (\Illuminate\Validation\ValidationException $e) {
            return ['error' => 'Validation failed: '.implode(' ', array_map(fn ($m) => implode(' ', $m), $e->errors()))];
        } catch (HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException) {
            return ['error' => 'Not found — that package or payment no longer exists.'];
        }
    }

    private function t_my_subscription(array $a, $actor): array
    {
        try {
            $body = app(MySubscriptionController::class)->show()->getData(true)['data'] ?? [];
        } catch (HttpException $e) {
            return ['error' => $e->getMessage() ?: 'Forbidden.'];
        }
        $sub = $body['subscription'] ?? null;
        $status = $body['status'] ?? 'none';
        $billing = $body['billing_currency'] ?? 'USD';
        $pkg = $sub['package'] ?? null;

        $payments = collect($sub['payments'] ?? [])->map(fn ($p) => Arr::only($p, [
            'id', 'amount', 'method', 'reference', 'status', 'review_note', 'created_at',
        ]) + ['has_proof' => ! empty($p['proof_path'])])->values()->all();

        $usage = collect($body['usage'] ?? [])->map(function ($count, $resource) use ($pkg) {
            $limit = $pkg["{$resource}_limit"] ?? null;
            return ['used' => $count, 'limit' => $limit,
                'unlimited' => $limit === null,
                'percent' => $limit !== null ? (int) min(100, round($count / max($limit, 1) * 100)) : null];
        })->all();

        $packages = collect($body['packages'] ?? [])->map(fn ($p) => Arr::only($p, [
            'id', 'name', 'description', 'price', 'interval', 'trial_days', 'grace_days',
            'branch_limit', 'user_limit', 'product_limit', 'invoice_limit', 'enabled_modules',
        ]) + ['is_current_plan' => $sub && $sub['package_id'] === $p['id']])->all();

        $data = [
            'status' => $status,
            'status_explained' => self::statusMeaning($status),
            'billing_currency' => $billing,
            'currency_note' => "Package prices are billed in {$billing} — the platform's billing currency — NOT your company's default currency.",
            'current_plan' => $sub ? [
                'package' => $pkg['name'] ?? null,
                'price' => $pkg['price'] ?? null,
                'interval' => $pkg['interval'] ?? null,
                'status' => $sub['status'],
                'trial_ends_at' => $sub['trial_ends_at'] ?? null,
                'ends_at' => $sub['ends_at'] ?? null,
                'discount_amount' => $sub['discount_amount'] ?? null,
                'price_paid' => $sub['price_paid'] ?? null,
            ] : null,
            'payments' => $payments,
            'usage_vs_limits' => $usage,
            'packages' => $packages,
            'offline_payments_enabled' => $body['payment_settings']['offline_enabled'] ?? false,
            'payment_instructions' => $body['payment_settings']['offline_instructions'] ?? null,
        ];

        $labels = ['live' => 'Active', 'trial' => 'Trial', 'grace' => 'Grace period', 'pending' => 'Awaiting payment review', 'expired' => 'Expired', 'none' => 'No subscription'];
        return ['summary' => 'Subscription status: '.($labels[$status] ?? $status)
            .($pkg ? " — {$pkg['name']} ({$billing} {$pkg['price']} / {$pkg['interval']})" : '')
            .'. '.self::statusMeaning($status),
            'data' => $data];
    }

    private function t_apply_subscription_coupon(array $a, $actor): array
    {
        $v = Validator::make($a, ['code' => 'required|string|max:50', 'package_id' => 'required|integer|min:1'])->validate();
        $package = SaPackage::where('is_active', true)->find($v['package_id']);
        if (! $package) return ['error' => 'That package is not available — pick from the catalog in my_subscription.'];

        $res = $this->callSubscriptionController(fn () => app(CouponController::class)->apply(
            $this->subscriptionRequest('POST', 'superadmin/api/coupons/apply',
                ['code' => strtoupper(trim($v['code'])), 'package_id' => $package->id])));
        if (isset($res['error'])) return $res;
        $d = $res['data'];
        return ['summary' => "Coupon {$d['code']} applies to {$package->name}: saves {$d['discount']} — total {$d['total']} (was {$d['price']}). Nothing is consumed until a checkout is confirmed.",
            'data' => $d + ['package' => $package->name, 'consumed' => false]];
    }

    private function t_subscription_checkout(array $a, $actor): array
    {
        if (! SaSetting::enabled('enable_offline_payment')) {
            return ['error' => 'Offline payments are currently disabled — plan changes are unavailable right now.'];
        }
        $id = filter_var($a['package_id'] ?? null, FILTER_VALIDATE_INT);
        $package = $id ? SaPackage::where('is_active', true)->find($id) : null;
        if (! $package) return ['error' => 'That package is not available — resolve its id from my_subscription.'];

        $payload = ['package_id' => $package->id];
        foreach (['coupon', 'reference', 'note'] as $f) {
            if (! empty($a[$f])) $payload[$f] = trim((string) $a[$f]);
        }

        // Pre-flight the coupon for the preview; the atomic consume still
        // judges usability inside the checkout transaction.
        $couponLine = '';
        if (! empty($payload['coupon'])) {
            $preview = $this->callSubscriptionController(fn () => app(CouponController::class)->apply(
                $this->subscriptionRequest('POST', 'superadmin/api/coupons/apply',
                    ['code' => strtoupper($payload['coupon']), 'package_id' => $package->id])));
            if (isset($preview['error'])) return ['error' => $preview['error']];
            $couponLine = " Coupon {$preview['data']['code']} saves {$preview['data']['discount']} — total {$preview['data']['total']}.";
        }

        $billing = SaSetting::billingCurrency();
        $scope = self::subscriptionFingerprint($actor, ['checkout', $package->id, $payload]);
        if (! self::confirmTokenValid($a, 'subscription_checkout', $scope, $actor)) {
            return ['summary' => "Submit a {$billing} {$package->price} / {$package->interval} payment request for '{$package->name}'?{$couponLine} "
                .'This creates a PENDING subscription and PENDING payment — access changes only after the platform owner approves it. '
                .'Any earlier pending checkout is superseded (its pending payments auto-reject). '
                .'Upload the payment proof on the My Subscription page afterwards if you are not attaching it there. Ask for explicit confirmation.',
                'data' => $this->subscriptionMutationPending($actor, 'subscription_checkout',
                    ['package_id' => $package->id, 'package' => $package->name, 'price' => $package->price, 'interval' => $package->interval, 'coupon' => $payload['coupon'] ?? null], $scope)];
        }
        return $this->callSubscriptionController(fn () => app(MySubscriptionController::class)->checkout(
            $this->subscriptionRequest('POST', 'superadmin/api/my/checkout', $payload)));
    }

    private static function statusMeaning(string $status): string
    {
        return match ($status) {
            'live' => 'Active paid plan — full access.',
            'trial' => 'Free trial — full access until trial_ends_at, then the grace window, then lockout.',
            'grace' => 'Past the end date but inside the package grace window — full access still; renew to avoid lockout.',
            'pending' => 'A payment is awaiting platform-owner review — the company stays read-only only if it has no live plan behind it.',
            'expired' => 'Locked out — every api/* call returns 402 until a payment is approved; data is safe, nothing is lost.',
            'none' => 'No subscription on record — the company is unrestricted (legacy installs behave this way).',
            default => $status,
        };
    }

    private function t_get_subscription_guide(array $a, $actor): array
    {
        return array_filter(['summary' => 'My Subscription page — plan, usage, checkout and the whole billing lifecycle.', 'title' => 'My Subscription — complete guide', 'steps' => [
            'This page bills YOUR ACTIVE company — the tenant you are standing in. It shows the current plan, live usage vs the package limits, the full package catalog, and the offline checkout. Prices are in the platform billing currency (sa_settings.billing_currency), not your company currency.',
            'Statuses — what each badge means: "Active" is a live paid plan; "Trial" is free until trial_ends_at; "Grace period" is past the end date but inside the package\'s grace_days window (still full access); "Awaiting payment review" means a checkout payment is in the platform owner\'s queue; "Expired" is locked out; "No subscription" means unrestricted legacy access.',
            'The lifecycle: registration starts a trial (trial_days from the package — zero means the trial ends immediately and grace starts) → at trial/period end the package grace_days window holds full access → after that, expired. A daily console sweep flips live rows past their end+grace to expired and mails warnings beforehand.',
            'Lockout semantics: once expired, EVERY api/* call returns 402 subscription_expired — reads included. The SPA shows a lock screen: employees see "contact the account owner"; the owner sees this billing page embedded right in the lock screen so payment is possible without navigating. Superadmins are never locked. Login, company/branch switches, modules, company/current and this billing API always stay reachable.',
            'Pending is deliberately soft: a pending checkout is an in-flight payment REQUEST, not billing state — it never shadows a live plan behind it. It only yields the read-only pending state for a company whose governing plan is already dead (expired or never had one).',
            'Checkout flow: pick a package → the modal shows the offline payment instructions → optional coupon → optional transaction reference, note, and proof file → submit. That creates a PENDING subscription + PENDING payment in one transaction and emails every platform owner to review.',
            'Approval/rejection is platform-owner work (Superadmin → Payments, each write additionally needs a fresh password confirmation): APPROVE activates the subscription — starting now, or extending from the current ends_at when the plan is still live, so paid-for days are never lost. REJECT marks the payment rejected; if a prior real plan exists it resurfaces (the pending row is cancelled), otherwise the pending row stays — and either way the coupon use is released so the same code can be retried.',
            'Only one checkout is reviewable at a time: submitting a new checkout automatically rejects every earlier pending payment and cancels the pending subscription behind it (releasing its coupon). There is no abandon button — supersede or wait for review.',
            'Coupons: the Apply button checks existence, active flag, expiry, max_uses, and whether YOUR company already redeemed it — one redemption per tenant, enforced by a unique ledger row even against races. The discount (percent or fixed) is previewed against the package price; the use is consumed atomically only inside the checkout transaction and released on rejection or supersession.',
            'Usage bars: live counts of branches, member-user grants and products against the package limits — NULL means unlimited. invoice_limit exists on packages but is not shown on this card.',
            'Payment proofs: image or PDF up to 5 MB, stored on the private disk, streamed back with a CSP sandbox (uploaded content can never run script). Replacing a proof deletes the old file; the first proof on a bare pending payment emails the reviewers.',
            'Packages (Superadmin → Packages): name, description, price, interval (month or year), trial_days, grace_days, limits (branch/user/product/invoice), an enabled_modules allowlist that can gate whole modules per company, is_active and sort_order. Only active packages appear here.',
            'Module gating is server-side: a package\'s enabled_modules allowlist intersects the global module toggles — a gated module 403s for the whole company even when a role grants its permissions.',
            'What is NOT on this page: no card/online gateway — only offline payments (and only while the platform owner has them enabled); no self-serve cancellation, refund, or free package assignment — those are platform-owner actions under Superadmin → Businesses / Payments; trials start at registration, not here.',
            'Assistant tools: my_subscription (the whole page payload with statuses explained), apply_subscription_coupon (preview only — never consumes), subscription_checkout (preview → explicit confirmation → one-time token; proof files stay a page upload).',
        ], 'action' => $actor->hasPermission('subscription.view') ? ['type' => 'navigate', 'key' => 'my.subscription', 'label' => 'My Subscription'] : null], fn ($v) => $v !== null);
    }

    private static function subscriptionFingerprint($actor, array $payload, ?SaPackage $package = null): string
    {
        $fresh = $actor->fresh();
        return hash('sha256', json_encode([$payload, session('current_company_id'), session('current_branch_id'),
            $fresh->only(['role', 'status', 'is_superadmin']),
            $package?->only(['id', 'price', 'interval', 'is_active'])]));
    }

    private function subscriptionMutationPending($actor, string $tool, array $details, string $scope): array
    {
        $token = self::issueConfirmToken($tool, $scope, $actor);
        Cache::put('assist-subscription-pending:'.$actor->id.':'.(int) session('current_company_id'), [
            'tool' => $tool, 'package_id' => $details['package_id'] ?? null, 'confirm_token' => $token], now()->addMinutes(10));
        return $details + ['confirm_token' => $token, 'expires_minutes' => 10];
    }

    public static function pendingSubscriptionConfirmation($actor): ?array
    {
        $pending = Cache::get('assist-subscription-pending:'.$actor->id.':'.(int) session('current_company_id'));
        if (! is_array($pending)) return null;
        $token = Cache::get('assist-confirm:'.$pending['confirm_token']);
        if (! is_array($token) || (int) $token['user_id'] !== (int) $actor->id
            || (int) $token['company_id'] !== (int) session('current_company_id') || $token['tool'] !== $pending['tool']) return null;
        return Arr::only($pending, ['tool', 'package_id', 'confirm_token']);
    }
}
