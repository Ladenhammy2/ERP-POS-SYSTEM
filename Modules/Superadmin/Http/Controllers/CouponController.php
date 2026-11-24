<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\TableParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Superadmin\Models\SaCoupon;
use Modules\Superadmin\Models\SaCouponRedemption;
use Modules\Superadmin\Support\SaAudit;
use Modules\Superadmin\Models\SaPackage;

class CouponController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SaCoupon::orderByDesc('id');

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where('code', 'like', "%{$search}%");
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    private const AUDITED = ['code', 'discount_type', 'amount', 'max_uses', 'expires_at', 'is_active'];

    public function store(Request $request): JsonResponse
    {
        $coupon = SaCoupon::create($request->validate($this->rules()));

        SaAudit::write('coupon_created', 'SaCoupon', $coupon->id, $coupon->code,
            "Coupon \"{$coupon->code}\" created ({$coupon->discount_type} {$coupon->amount}, max_uses ".($coupon->max_uses ?? 'unlimited').")",
            null, $coupon->only(self::AUDITED));

        return response()->json(['message' => __('Coupon created'), 'data' => $coupon], 201);
    }

    public function update(Request $request, SaCoupon $coupon): JsonResponse
    {
        $before = $coupon->only(self::AUDITED);
        $coupon->update($request->validate($this->rules($coupon->id)));

        SaAudit::write('coupon_updated', 'SaCoupon', $coupon->id, $coupon->code,
            "Coupon \"{$coupon->code}\" updated", $before, $coupon->fresh()->only(self::AUDITED));

        return response()->json(['message' => __('Coupon updated'), 'data' => $coupon]);
    }

    public function destroy(SaCoupon $coupon): JsonResponse
    {
        // SA-07 — a redeemed coupon is redemption history; deleting it
        // corrupts used_count accounting and any future ledger joins.
        if ($coupon->used_count > 0 || $coupon->redemptions()->exists()) {
            return response()->json(['message' => __('Coupon has been redeemed — deactivate it instead.')], 422);
        }

        SaAudit::write('coupon_deleted', 'SaCoupon', $coupon->id, $coupon->code,
            "Coupon \"{$coupon->code}\" deleted", $coupon->only(self::AUDITED), null);

        $coupon->delete();

        return response()->json(['message' => __('Coupon deleted')]);
    }

    /** Tenant endpoint — validate a code against a package at checkout. */
    public function apply(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => 'required|string|max:50',
            'package_id' => 'required|exists:sa_packages,id',
        ]);

        $coupon = SaCoupon::where('code', $validated['code'])->first();
        $package = SaPackage::findOrFail($validated['package_id']);

        if (! $coupon || ! $coupon->isUsable()) {
            return response()->json(['message' => __('Coupon is invalid or expired.')], 422);
        }

        // SA-08 — the preview should tell the tenant the code is burned
        // for THEM before they upload a proof; the ledger row is the
        // source of truth (released redemptions don't block).
        $companyId = session('current_company_id');
        if ($companyId && SaCouponRedemption::where('coupon_id', $coupon->id)
            ->where('company_id', $companyId)->exists()) {
            return response()->json(['message' => __('You have already redeemed this coupon.')], 422);
        }

        $discount = $coupon->discountFor((float) $package->price);

        return response()->json([
            'data' => [
                'code' => $coupon->code,
                'discount' => $discount,
                'price' => (float) $package->price,
                'total' => max((float) $package->price - $discount, 0),
            ],
        ]);
    }

    private function rules(?int $ignoreId = null): array
    {
        return [
            'code' => 'required|string|max:50|unique:sa_coupons,code' . ($ignoreId ? ',' . $ignoreId : ''),
            'discount_type' => 'required|in:percent,fixed',
            'amount' => 'required|numeric|min:0|max:99999999.9999',
            'max_uses' => 'nullable|integer|min:1|max:1000000',
            'expires_at' => 'nullable|date|after:now|before_or_equal:+20 years',
            'is_active' => 'boolean',
        ];
    }
}
