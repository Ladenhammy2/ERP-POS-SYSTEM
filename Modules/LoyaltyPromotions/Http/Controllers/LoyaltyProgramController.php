<?php

namespace Modules\LoyaltyPromotions\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\LoyaltyPromotions\Models\LpLoyaltyProgram;
use Modules\LoyaltyPromotions\Models\LpLoyaltyTier;

class LoyaltyProgramController extends Controller
{
    public function show(): JsonResponse
    {
        $companyId = (int) session('current_company_id');
        $program = LpLoyaltyProgram::withoutGlobalScopes()->where('company_id', $companyId)->first();

        if (! $program) {
            $program = LpLoyaltyProgram::create([
                'company_id' => $companyId,
                'is_active' => true,
                'program_name' => 'Loyalty Rewards',
                'earn_rate' => 1.0000,
                'point_value' => 0.0100,
                'min_points_to_redeem' => 100,
                'max_discount_percentage' => 100.00,
                'expiry_months' => 12,
                'rounding_rule' => 'ROUND',
            ]);
        }

        $tiers = LpLoyaltyTier::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->orderBy('priority')
            ->get();

        return response()->json([
            'program' => $program,
            'tiers' => $tiers,
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
            'program_name' => ['required', 'string', 'max:128'],
            'earn_rate' => ['required', 'numeric', 'min:0.0001'],
            'point_value' => ['required', 'numeric', 'min:0.0001'],
            'min_points_to_redeem' => ['required', 'integer', 'min:0'],
            'max_points_per_order' => ['nullable', 'integer', 'min:1'],
            'max_discount_percentage' => ['required', 'numeric', 'min:1', 'max:100'],
            'offline_max_points' => ['nullable', 'integer', 'min:1'],
            'expiry_months' => ['nullable', 'integer', 'min:1'],
            'rounding_rule' => ['required', 'in:FLOOR,ROUND,CEIL'],
        ]);

        $companyId = (int) session('current_company_id');
        $program = LpLoyaltyProgram::withoutGlobalScopes()->firstOrCreate(['company_id' => $companyId]);
        $program->update($validated);

        return response()->json(['message' => __('Loyalty program settings updated successfully'), 'data' => $program]);
    }

    public function storeTier(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64'],
            'threshold' => ['required', 'numeric', 'min:0'],
            'earn_multiplier' => ['required', 'numeric', 'min:0.1', 'max:10.0'],
            'color' => ['nullable', 'string', 'max:16'],
            'priority' => ['required', 'integer', 'min:0'],
        ]);

        $tier = LpLoyaltyTier::create([
            'company_id' => session('current_company_id'),
            'name' => $validated['name'],
            'threshold' => $validated['threshold'],
            'earn_multiplier' => $validated['earn_multiplier'],
            'color' => $validated['color'] ?? '#6366f1',
            'priority' => (int) $validated['priority'],
        ]);

        return response()->json(['message' => __('Tier created successfully'), 'data' => $tier], 201);
    }

    public function updateTier(Request $request, LpLoyaltyTier $tier): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:64'],
            'threshold' => ['sometimes', 'required', 'numeric', 'min:0'],
            'earn_multiplier' => ['sometimes', 'required', 'numeric', 'min:0.1', 'max:10.0'],
            'color' => ['nullable', 'string', 'max:16'],
            'priority' => ['sometimes', 'required', 'integer', 'min:0'],
        ]);

        $tier->update($validated);
        return response()->json(['message' => __('Tier updated successfully'), 'data' => $tier]);
    }

    public function destroyTier(LpLoyaltyTier $tier): JsonResponse
    {
        $tier->delete();
        return response()->json(['message' => __('Tier deleted successfully')]);
    }
}
