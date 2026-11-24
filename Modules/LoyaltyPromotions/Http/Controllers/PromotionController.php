<?php

namespace Modules\LoyaltyPromotions\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\LoyaltyPromotions\Models\LpPromotion;
use Modules\LoyaltyPromotions\Services\PromotionService;

class PromotionController extends Controller
{
    public function __construct(private readonly PromotionService $promotionService) {}

    public function index(Request $request): JsonResponse
    {
        $query = LpPromotion::query()->withCount('codes');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->input('type'));
        }

        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $query->where('name', 'like', "%{$s}%");
        }

        $sort = $request->input('sort', 'priority');
        $dir = strtolower($request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $dir);

        $perPage = min(100, max(1, (int) $request->input('per_page', 15)));
        $promotions = $query->paginate($perPage);

        return response()->json($promotions);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', 'in:PERCENTAGE_DISCOUNT,FIXED_DISCOUNT,BOGO,BUNDLE,CHEAPEST_FREE,TIER_DISCOUNT'],
            'status' => ['nullable', 'in:DRAFT,ACTIVE,PAUSED,EXPIRED'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'schedule_json' => ['nullable', 'array'],
            'scope_json' => ['nullable', 'array'],
            'priority' => ['nullable', 'integer'],
            'stack_group' => ['nullable', 'string', 'max:64'],
            'exclusive' => ['nullable', 'boolean'],
            'requires_code' => ['nullable', 'boolean'],
            'min_tier_id' => ['nullable', 'integer'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'max_per_customer' => ['nullable', 'integer', 'min:1'],
            'conditions_json' => ['nullable', 'array'],
            'effects_json' => ['nullable', 'array'],
        ]);

        $promo = LpPromotion::create([
            'company_id' => session('current_company_id'),
            'name' => $validated['name'],
            'type' => $validated['type'],
            'status' => $validated['status'] ?? 'ACTIVE',
            'starts_at' => $validated['starts_at'] ?? null,
            'ends_at' => $validated['ends_at'] ?? null,
            'schedule_json' => $validated['schedule_json'] ?? null,
            'scope_json' => $validated['scope_json'] ?? null,
            'priority' => (int) ($validated['priority'] ?? 0),
            'stack_group' => $validated['stack_group'] ?? null,
            'exclusive' => (bool) ($validated['exclusive'] ?? false),
            'requires_code' => (bool) ($validated['requires_code'] ?? false),
            'min_tier_id' => $validated['min_tier_id'] ?? null,
            'max_redemptions' => $validated['max_redemptions'] ?? null,
            'max_per_customer' => $validated['max_per_customer'] ?? null,
            'conditions_json' => $validated['conditions_json'] ?? null,
            'effects_json' => $validated['effects_json'] ?? null,
            'created_by' => auth()->id(),
        ]);

        return response()->json(['message' => __('Promotion created successfully'), 'data' => $promo], 201);
    }

    public function show(LpPromotion $promotion): JsonResponse
    {
        $promotion->load(['codes', 'minTier', 'creator']);
        return response()->json(['data' => $promotion]);
    }

    public function update(Request $request, LpPromotion $promotion): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'type' => ['sometimes', 'required', 'in:PERCENTAGE_DISCOUNT,FIXED_DISCOUNT,BOGO,BUNDLE,CHEAPEST_FREE,TIER_DISCOUNT'],
            'status' => ['nullable', 'in:DRAFT,ACTIVE,PAUSED,EXPIRED'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'schedule_json' => ['nullable', 'array'],
            'scope_json' => ['nullable', 'array'],
            'priority' => ['nullable', 'integer'],
            'stack_group' => ['nullable', 'string', 'max:64'],
            'exclusive' => ['nullable', 'boolean'],
            'requires_code' => ['nullable', 'boolean'],
            'min_tier_id' => ['nullable', 'integer'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'max_per_customer' => ['nullable', 'integer', 'min:1'],
            'conditions_json' => ['nullable', 'array'],
            'effects_json' => ['nullable', 'array'],
        ]);

        $validated['version'] = (int) $promotion->version + 1;
        $promotion->update($validated);

        return response()->json(['message' => __('Promotion updated successfully'), 'data' => $promotion->fresh()]);
    }

    public function destroy(LpPromotion $promotion): JsonResponse
    {
        $promotion->delete();
        return response()->json(['message' => __('Promotion deleted successfully')]);
    }

    public function simulate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string'],
            'type' => ['required', 'in:PERCENTAGE_DISCOUNT,FIXED_DISCOUNT,BOGO,BUNDLE,CHEAPEST_FREE,TIER_DISCOUNT'],
            'conditions_json' => ['nullable', 'array'],
            'effects_json' => ['nullable', 'array'],
            'days' => ['nullable', 'integer', 'min:1', 'max:90'],
        ]);

        $res = $this->promotionService->simulatePromotion($validated, (int) ($validated['days'] ?? 30));
        return response()->json(['data' => $res]);
    }
}
