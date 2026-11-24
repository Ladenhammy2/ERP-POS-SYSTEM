<?php

namespace Modules\LoyaltyPromotions\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\LoyaltyPromotions\Models\LpLoyaltyAccount;
use Modules\LoyaltyPromotions\Services\LoyaltyService;

class LoyaltyAccountController extends Controller
{
    public function __construct(private readonly LoyaltyService $loyaltyService) {}

    public function index(Request $request): JsonResponse
    {
        $query = LpLoyaltyAccount::query()->with(['customer:id,name,phone,email,code', 'tier']);

        if ($request->filled('tier_id')) {
            $query->where('tier_id', $request->input('tier_id'));
        }

        if ($request->filled('search')) {
            $s = trim($request->input('search'));
            $query->whereHas('customer', function ($q) use ($s) {
                $q->where('name', 'like', "%{$s}%")
                  ->orWhere('phone', 'like', "%{$s}%")
                  ->orWhere('code', 'like', "%{$s}%");
            });
        }

        $sort = $request->input('sort', 'current_balance');
        $dir = strtolower($request->input('dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sort, $dir);

        $perPage = min(100, max(1, (int) $request->input('per_page', 15)));
        return response()->json($query->paginate($perPage));
    }

    public function show(int $customerId): JsonResponse
    {
        $summary = $this->loyaltyService->getCustomerSummary($customerId);
        if (isset($summary['error'])) {
            return response()->json(['message' => $summary['error']], 404);
        }
        return response()->json(['data' => $summary]);
    }

    public function adjust(Request $request, int $customerId): JsonResponse
    {
        $validated = $request->validate([
            'delta' => ['required', 'integer', 'not_in:0'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $ledger = $this->loyaltyService->manualAdjust(
            $customerId,
            (int) $validated['delta'],
            trim($validated['reason']),
            auth()->id()
        );

        return response()->json([
            'message' => __('Points adjusted successfully'),
            'data' => $ledger,
            'summary' => $this->loyaltyService->getCustomerSummary($customerId),
        ]);
    }
}
