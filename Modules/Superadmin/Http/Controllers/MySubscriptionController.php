<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Product;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Superadmin\Jobs\SendEmail;
use Modules\Superadmin\Models\SaCoupon;
use Modules\Superadmin\Models\SaCouponRedemption;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaSetting;
use Modules\Superadmin\Models\SaSubscription;
use Modules\Superadmin\Services\SubscriptionService;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Tenant-facing subscription page — the current company's plan, usage
 * vs limits, checkout and offline payment-proof upload.
 */
class MySubscriptionController extends Controller
{
    public function __construct(private SubscriptionService $service) {}

    public function show(): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        // currentFor (latest row incl. pending) is intentional here —
        // DISPLAY only: the in-flight checkout's payment must stay
        // visible for the "awaiting review" block. Access control uses
        // governingFor underneath (writable/effectiveStatus).
        $subscription = $this->service->currentFor($companyId)?->load(['package', 'payments' => fn ($q) => $q->orderByDesc('id')]);

        $usage = $companyId ? [
            'branch' => Branch::where('company_id', $companyId)->count(),
            'user' => DB::table('company_user')->where('company_id', $companyId)->count(),
            'product' => Product::where('company_id', $companyId)->count(),
            // MB — same unit the package's storage_limit_mb expresses.
            'storage' => (int) round(\App\Support\StorageUsage::usedBytes($companyId) / 1048576),
        ] : [];

        return response()->json([
            'data' => [
                'subscription' => $subscription,
                'status' => $this->service->effectiveStatus($companyId),
                'usage' => $usage,
                'packages' => SaPackage::where('is_active', true)->orderBy('sort_order')->orderBy('price')->get(),
                'billing_currency' => SaSetting::billingCurrency(),
                'payment_settings' => [
                    'offline_enabled' => SaSetting::enabled('enable_offline_payment'),
                    'offline_instructions' => SaSetting::get('offline_payment_details'),
                ],
            ],
        ]);
    }

    /**
     * Checkout — creates a pending subscription + a pending offline
     * payment, optionally carrying the proof + payer note in one request.
     * Alerts every superadmin that a payment awaits review.
     */
    public function checkout(Request $request): JsonResponse
    {
        if (! SaSetting::enabled('enable_offline_payment')) {
            return response()->json(['message' => __('Offline payments are currently disabled.')], 422);
        }

        $validated = $request->validate([
            'package_id' => 'required|exists:sa_packages,id',
            'coupon' => 'nullable|string|max:50',
            'reference' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:2000',
            'proof' => ['nullable', 'file'],
        ]);

        $companyId = (int) session('current_company_id');
        $company = Company::findOrFail($companyId);
        $package = SaPackage::where('is_active', true)->findOrFail($validated['package_id']);

        $gross = (float) $package->price;
        $discount = 0;
        $coupon = null;

        if (! empty($validated['coupon'])) {
            // Only existence is checked here — usability MUST be judged by
            // the atomic consume inside the transaction. An early
            // isUsable() read is both the SA-03 TOCTOU and would wrongly
            // 422 a same-coupon retry whose own pending checkout still
            // holds the last use (the tx releases it before consuming).
            $coupon = SaCoupon::where('code', $validated['coupon'])->first();
            if (! $coupon) {
                return response()->json(['message' => __('Coupon is invalid or expired.')], 422);
            }
            $discount = $coupon->discountFor($gross);
        }

        $proofPath = $request->hasFile('proof')
            ? \App\Support\SecureUpload::handle($request->file('proof'), 'proof', [
                'dir' => 'sa_payment_proofs', 'field' => 'proof', 'company_id' => $companyId,
            ])->storage_key
            : null;

        [$subscription, $payment] = DB::transaction(function () use ($company, $package, $coupon, $discount, $gross, $validated, $proofPath) {
            // A repeat checkout supersedes earlier pending subscriptions
            // (and their unrejected payments) so only one is reviewable.
            // This runs FIRST: cancelPending releases the superseded
            // attempt's coupon use, which a same-coupon retry needs to
            // re-take below when max_uses is already reached.
            SaPayment::where('company_id', $company->id)
                ->where('status', SaPayment::STATUS_PENDING)
                ->update(['status' => SaPayment::STATUS_REJECTED, 'review_note' => 'Superseded by a new payment request.']);
            SaSubscription::where('company_id', $company->id)
                ->where('status', SaSubscription::STATUS_PENDING)
                ->get()
                ->each(fn ($sub) => $this->service->cancelPending($sub));

            $subscription = $this->service->checkout($company, $package, $coupon?->id, $discount, max($gross - $discount, 0));

            // SA-03 + SA-08 — the conditional increment can never push
            // used_count past max_uses, and the ledger's unique
            // (coupon_id, company_id) key makes one-redemption-per-tenant
            // atomic. A failed consume aborts the whole checkout.
            if ($coupon && ! $this->service->consumeCoupon($coupon, $company->id, $subscription->id)) {
                $alreadyRedeemed = SaCouponRedemption::where('coupon_id', $coupon->id)
                    ->where('company_id', $company->id)->exists();
                abort(422, $alreadyRedeemed
                    ? __('You have already redeemed this coupon.')
                    : __('Coupon is invalid or expired.'));
            }

            $payment = SaPayment::create([
                'subscription_id' => $subscription->id,
                'company_id' => $company->id,
                'amount' => $subscription->price_paid,
                'method' => 'offline',
                'reference' => $validated['reference'] ?? null,
                'payer_note' => $validated['note'] ?? null,
                'proof_path' => $proofPath,
                'status' => SaPayment::STATUS_PENDING,
            ]);

            return [$subscription, $payment];
        });

        $this->alertSuperadmins($company, $package, $payment);

        return response()->json([
            'message' => __('Payment submitted — your subscription will activate once an administrator verifies it.'),
            'data' => ['subscription' => $subscription->load('package'), 'payment' => $payment],
        ], 201);
    }

    /** Attach a payment-proof document to a pending payment. */
    public function uploadProof(Request $request, SaPayment $payment): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        if ($payment->company_id !== $companyId) {
            return response()->json(['message' => __('Not found.')], 404);
        }
        if ($payment->status !== SaPayment::STATUS_PENDING) {
            return response()->json(['message' => __('Payment already reviewed.')], 422);
        }

        $request->validate([
            'proof' => 'required|file',
            'reference' => 'nullable|string|max:255',
            'note' => 'nullable|string|max:2000',
        ]);

        $hadProof = (bool) $payment->proof_path;
        $replacedProof = $payment->proof_path;
        $path = \App\Support\SecureUpload::handle($request->file('proof'), 'proof', [
            'dir' => 'sa_payment_proofs', 'field' => 'proof', 'company_id' => $payment->company_id,
        ])->storage_key;
        $payment->update(array_filter([
            'proof_path' => $path,
            'reference' => $request->input('reference'),
            'payer_note' => $request->input('note'),
        ], fn ($v) => $v !== null));

        // SA-11 — replacing a proof must not orphan the previous file.
        if ($replacedProof) {
            \App\Support\StorageUsage::release('local', $replacedProof, $payment->company_id);
            self::deleteProofFile($replacedProof);
        }

        // First proof on a bare pending payment → alert reviewers.
        if (! $hadProof) {
            $this->alertSuperadmins($payment->company, $payment->subscription?->package, $payment);
        }

        return response()->json(['message' => __('Payment proof uploaded — awaiting review.'), 'data' => $payment]);
    }

    /** Stream the payment proof — owning tenant or superadmin only. */
    public function proof(SaPayment $payment): StreamedResponse
    {
        if ($payment->company_id !== (int) session('current_company_id')) {
            abort(404);
        }

        return self::streamProof($payment);
    }

    /**
     * Proofs are stored on the private (local) disk; rows created before
     * this change live on the public disk — fall back for them.
     */
    public static function streamProof(SaPayment $payment): StreamedResponse
    {
        abort_unless($payment->proof_path, 404);

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($payment->proof_path)) {
                // CSP sandbox + nosniff — a proof image/PDF must never
                // execute script in the app's origin (uploaded content).
                $response = Storage::disk($disk)->response($payment->proof_path);
                $response->headers->set('Content-Security-Policy', 'sandbox');
                $response->headers->set('X-Content-Type-Options', 'nosniff');

                return $response;
            }
        }

        abort(404);
    }

    /**
     * Remove a proof file wherever it lives — new rows store on the
     * private local disk; legacy rows may sit on public.
     */
    public static function deleteProofFile(?string $path): void
    {
        if (! $path || str_contains($path, '..')) {
            return;
        }

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                Storage::disk($disk)->delete($path);
            }
        }
    }

    private function alertSuperadmins(Company $company, ?SaPackage $package, SaPayment $payment): void
    {
        $emails = User::where('is_superadmin', true)->pluck('email')->filter();

        foreach ($emails as $email) {
            SendEmail::dispatch(
                $email,
                "Offline payment received — {$company->name}",
                "A business has submitted an offline payment for review.\n\n"
                ."Business: {$company->name}\n"
                ."Package: ".($package?->name ?? '—')."\n"
                ."Amount: {$payment->amount}\n"
                ."Reference: ".($payment->reference ?: '—')."\n\n"
                ."Open Superadmin → Payments to review the proof and approve or decline."
            );
        }
    }
}
