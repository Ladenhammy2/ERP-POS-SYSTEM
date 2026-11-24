<?php

namespace Modules\LoyaltyPromotions\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\LoyaltyPromotions\Models\LpPromoCode;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use Modules\LoyaltyPromotions\Services\PromotionService;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PromoCodeController extends Controller
{
    public function __construct(private readonly PromotionService $promotionService) {}

    public function index(Request $request): JsonResponse
    {
        $query = LpPromoCode::query()->with('customer:id,name,phone');

        if ($request->filled('promotion_id')) {
            $query->where('promotion_id', $request->input('promotion_id'));
        }

        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $query->where('code', 'like', "%{$s}%");
        }

        $perPage = min(100, max(1, (int) $request->input('per_page', 20)));
        return response()->json($query->latest()->paginate($perPage));
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'promotion_id' => ['required', 'integer', 'exists:lp_promotions,id'],
            'is_bulk' => ['nullable', 'boolean'],
            'code' => ['required_without:is_bulk', 'nullable', 'string', 'max:64'],
            'single_use' => ['nullable', 'boolean'],
            'customer_id' => ['nullable', 'integer'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'expires_at' => ['nullable', 'date'],
            // Bulk options
            'count' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'prefix' => ['nullable', 'string', 'max:8'],
            'length' => ['nullable', 'integer', 'min:4', 'max:16'],
        ]);

        if (! empty($validated['is_bulk'])) {
            $created = $this->promotionService->generatePromoCodes((int) $validated['promotion_id'], $validated);
            return response()->json(['message' => __('Generated :count promo codes', ['count' => count($created)]), 'count' => count($created)], 201);
        }

        $promoCode = LpPromoCode::create([
            'company_id' => session('current_company_id'),
            'promotion_id' => $validated['promotion_id'],
            'code' => strtoupper(trim($validated['code'])),
            'single_use' => (bool) ($validated['single_use'] ?? false),
            'customer_id' => $validated['customer_id'] ?? null,
            'max_redemptions' => $validated['max_redemptions'] ?? null,
            'expires_at' => $validated['expires_at'] ?? null,
            'is_active' => true,
        ]);

        return response()->json(['message' => __('Promo code created successfully'), 'data' => $promoCode], 201);
    }

    public function update(Request $request, LpPromoCode $promoCode): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['nullable', 'boolean'],
            'expires_at' => ['nullable', 'date'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
        ]);

        $promoCode->update($validated);
        return response()->json(['message' => __('Promo code updated successfully'), 'data' => $promoCode]);
    }

    public function destroy(LpPromoCode $promoCode): JsonResponse
    {
        $promoCode->delete();
        return response()->json(['message' => __('Promo code deleted successfully')]);
    }

    public function export(Request $request): StreamedResponse
    {
        $promotionId = $request->input('promotion_id');
        $query = LpPromoCode::query();
        if ($promotionId) {
            $query->where('promotion_id', $promotionId);
        }

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="promo_codes_' . date('Y-m-d') . '.csv"',
        ];

        return response()->stream(function () use ($query) {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, ['ID', 'Code', 'Single Use', 'Redemptions', 'Max Redemptions', 'Expires At', 'Active']);

            foreach ($query->cursor() as $row) {
                fputcsv($handle, [
                    $row->id,
                    $row->code,
                    $row->single_use ? 'Yes' : 'No',
                    $row->redemptions_count,
                    $row->max_redemptions ?? 'Unlimited',
                    $row->expires_at ? $row->expires_at->format('Y-m-d H:i') : 'Never',
                    $row->is_active ? 'Yes' : 'No',
                ]);
            }

            fclose($handle);
        }, 200, $headers);
    }
}
