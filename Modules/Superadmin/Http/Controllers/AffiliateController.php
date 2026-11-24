<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\TableParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Superadmin\Models\SaAffiliate;
use Modules\Superadmin\Models\SaCommission;
use Modules\Superadmin\Support\SaAudit;

class AffiliateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = SaAffiliate::with(['user:id,name,email'])
            ->withCount('referrals')
            ->withSum('commissions', 'amount')
            ->orderByDesc('id');

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"));
            });
        }

        $affiliates = $query->paginate(TableParams::perPage($request, 25));

        // Recent commissions per affiliate for the expanded row view
        $commissions = SaCommission::with('payment.company:id,name')
            ->whereIn('affiliate_id', $affiliates->getCollection()->pluck('id'))
            ->orderByDesc('id')->get()->groupBy('affiliate_id');

        $affiliates->getCollection()->transform(function ($affiliate) use ($commissions) {
            $affiliate->commission_list = $commissions->get($affiliate->id)?->take(20)->values() ?? [];

            return $affiliate;
        });

        return response()->json($affiliates);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
            'code' => 'nullable|string|max:50|unique:sa_affiliates,code',
            'commission_rate' => 'required|numeric|min:0|max:100',
            'is_active' => 'boolean',
        ]);

        $validated['code'] = $validated['code'] ?? strtoupper(Str::random(8));
        $affiliate = SaAffiliate::create($validated);

        SaAudit::write('affiliate_created', 'SaAffiliate', $affiliate->id, $affiliate->code,
            "Affiliate \"{$affiliate->code}\" created for user #{$affiliate->user_id} at {$affiliate->commission_rate}%",
            null, $affiliate->only(['user_id', 'code', 'commission_rate', 'is_active']));

        return response()->json(['message' => __('Affiliate created'), 'data' => $affiliate], 201);
    }

    public function update(Request $request, SaAffiliate $affiliate): JsonResponse
    {
        $before = $affiliate->only(['code', 'commission_rate', 'is_active']);
        $affiliate->update($request->validate([
            'code' => 'sometimes|string|max:50|unique:sa_affiliates,code,' . $affiliate->id,
            'commission_rate' => 'sometimes|numeric|min:0|max:100',
            'is_active' => 'boolean',
        ]));

        SaAudit::write('affiliate_updated', 'SaAffiliate', $affiliate->id, $affiliate->code,
            "Affiliate \"{$affiliate->code}\" updated", $before,
            $affiliate->fresh()->only(['code', 'commission_rate', 'is_active']));

        return response()->json(['message' => __('Affiliate updated'), 'data' => $affiliate]);
    }

    public function markPaid(SaCommission $commission): JsonResponse
    {
        DB::transaction(function () use ($commission) {
            // Lock + state guard — a double-clicked "mark paid" must not
            // pay out twice or overwrite a concurrent review.
            $locked = SaCommission::whereKey($commission->id)->lockForUpdate()->firstOrFail();
            abort_unless($locked->status === 'pending', 422, 'Commission is not pending.');
            $locked->update(['status' => 'paid', 'paid_at' => now()]);
        });

        $affiliateCode = $commission->affiliate?->code ?? "#{$commission->affiliate_id}";
        SaAudit::write('commission_paid', 'SaCommission', $commission->id, $affiliateCode,
            "Commission #{$commission->id} ({$commission->amount}) marked paid for affiliate {$affiliateCode}",
            ['status' => 'pending'], ['status' => 'paid', 'paid_at' => now()->toDateTimeString()]);

        return response()->json(['message' => __('Commission marked as paid.')]);
    }
}
