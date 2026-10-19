<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\TableParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Superadmin\Models\SaCoupon;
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

    public function store(Request $request): JsonResponse
    {
        $coupon = SaCoupon::create($request->validate($this->rules()));

        return response()->json(['message' => 'Coupon created', 'data' => $coupon], 201);
    }

    public function update(Request $request, SaCoupon $coupon): JsonResponse
    {
        $coupon->update($request->validate($this->rules($coupon->id)));

        return response()->json(['message' => 'Coupon updated', 'data' => $coupon]);
    }

    public function destroy(SaCoupon $coupon): JsonResponse
    {
        $coupon->delete();

        return response()->json(['message' => 'Coupon deleted']);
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
            return response()->json(['message' => 'Coupon is invalid or expired.'], 422);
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
            'amount' => 'required|numeric|min:0',
            'max_uses' => 'nullable|integer|min:1',
            'expires_at' => 'nullable|date',
            'is_active' => 'boolean',
        ];
    }
}
