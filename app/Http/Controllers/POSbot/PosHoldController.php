<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\PosHold;
use App\Support\Idempotent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Support\TableParams;

class PosHoldController extends Controller
{
    /**
     * List all held sales for the current company/branch.
     */
    public function index(Request $request): JsonResponse
    {
        $query = PosHold::query()
            ->with(['customer:id,name,code,phone', 'creator:id,name']);

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('hold_reference', 'like', "%{$search}%")
                  ->orWhere('customer_name', 'like', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'like', "%{$search}%")
                        ->orWhere('code', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                  });
            });
        }

        $perPage = TableParams::perPage($request, 50);
        $holds = $query->orderBy('created_at', 'desc')->paginate($perPage);

        return response()->json($holds);
    }

    /**
     * Count of held sales (for badge).
     */
    public function count(): JsonResponse
    {
        $count = PosHold::count();
        return response()->json(['data' => ['count' => $count]]);
    }

    /**
     * Store a new held sale (cart snapshot).
     */
    public function store(Request $request): JsonResponse
    {
        if ($existing = Idempotent::existing(PosHold::class, $request)) {
            return $this->storeResponse($existing, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            'customer_id' => ['nullable', \App\Support\TenantRule::existsForBranch('customers')],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'sale_date' => ['required', 'date'],
            'price_type' => ['nullable', 'in:retail,wholesale'],
            'grand_total' => ['nullable', 'numeric', 'min:0'],
            'item_count' => ['nullable', 'integer', 'min:0'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
            'cart_payload' => ['required', 'array', 'max:50'],
            'cart_payload.items' => ['required', 'array', 'min:1'],
            'cart_payload.items.*.quantity' => ['nullable', 'numeric', 'min:0'],
            'cart_payload.items.*.unit_price' => ['nullable', 'numeric', 'min:0'],
            'cart_payload.items.*.discount_type' => ['nullable', 'in:NONE,FIXED,PERCENTAGE'],
            'cart_payload.items.*.discount_value' => ['nullable', 'numeric', 'min:0'],
        ]);

        // Display-only summary fields are recomputed from the cart — the
        // client-supplied grand_total/item_count are never trusted.
        $items = $validated['cart_payload']['items'];
        $itemCount = count($items);
        $grandTotal = round(collect($items)->reduce(function ($sum, $item) {
            $gross = (float) ($item['quantity'] ?? 0) * (float) ($item['unit_price'] ?? 0);
            $dv = (float) ($item['discount_value'] ?? 0);
            $discount = match ($item['discount_type'] ?? 'NONE') {
                'PERCENTAGE' => min($gross, $gross * $dv / 100),
                'FIXED' => min($gross, $dv),
                default => 0,
            };
            return $sum + max(0, $gross - $discount);
        }, 0.0), 4);

        // A held cart lives at the cashier's working location — a NULL
        // branch would vanish for restricted users (PosHold hard-narrows),
        // so an unresolvable branch must reject, not silently mint one.
        $branchId = \App\Support\BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );

        $hasBranches = \App\Models\Branch::where('company_id', session('current_company_id'))
            ->where('is_active', true)
            ->exists();
        if ($hasBranches && $branchId === null && \App\Support\BranchScope::accessibleIds() !== null) {
            return response()->json([
                'message' => __('Select a branch before parking the sale.'),
                'branch_required' => true,
            ], 422);
        }

        $holdReference = 'HOLD-' . strtoupper(Str::random(8));

        $hold = Idempotent::run($request, PosHold::class, fn () => DB::transaction(function () use ($request, $validated, $holdReference, $itemCount, $grandTotal, $branchId) {
            $hold = PosHold::create([
                ...Idempotent::attribute($request),
                'hold_reference' => $holdReference,
                'branch_id' => $branchId,
                'customer_id' => $validated['customer_id'] ?? null,
                'customer_name' => $validated['customer_name'] ?? null,
                'sale_date' => $validated['sale_date'],
                'price_type' => $validated['price_type'] ?? 'retail',
                'grand_total' => $grandTotal,
                'item_count' => $itemCount,
                'notes' => $validated['notes'] ?? null,
                'cart_payload' => $validated['cart_payload'],
                'created_by' => Auth::id(),
            ]);

            $this->logAudit('hold_created', $hold);

            return $hold;
        }));

        return $this->storeResponse($hold, ! $hold->wasRecentlyCreated);
    }

    private function storeResponse(PosHold $hold, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Sale held successfully'),
            'replayed' => $replayed,
            'data' => $hold->load(['customer:id,name,code,phone', 'creator:id,name']),
        ], 201);
    }

    /**
     * Show a single held sale (with full cart payload for resume).
     */
    public function show(PosHold $posHold): JsonResponse
    {
        return response()->json([
            'data' => $posHold->load(['customer:id,name,code,phone', 'creator:id,name']),
        ]);
    }

    /**
     * Delete a held sale.
     */
    public function destroy(PosHold $posHold): JsonResponse
    {
        // A hold belongs to the cashier who parked it — anyone else needs
        // sales.manage to discard it. Resuming another cashier's hold is
        // still allowed (show), it just can't silently vanish.
        if ((int) $posHold->created_by !== (int) Auth::id()
            && ! Auth::user()->hasPermission('sales.manage')) {
            return response()->json([
                'message' => __('Only the cashier who created this hold (or a manager) can delete it.'),
            ], 403);
        }

        DB::transaction(function () use ($posHold) {
            $this->logAudit('hold_deleted', $posHold);
            $posHold->delete();
        });

        return response()->json(['message' => __('Held sale deleted')]);
    }

    private function logAudit(string $action, PosHold $hold): void
    {
        AuditLog::create([
            'company_id' => $hold->company_id ?? session('current_company_id'),
            'branch_id' => $hold->branch_id ?? session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'pos_holds',
            'action' => $action,
            'subject_type' => 'PosHold',
            'subject_id' => $hold->id,
            'subject_name' => $hold->hold_reference,
            'description' => "Held sale {$hold->hold_reference} {$action}",
            'old_values' => $action === 'hold_deleted' ? $hold->getAttributes() : null,
            'new_values' => $action === 'hold_deleted' ? null : $hold->getAttributes(),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
