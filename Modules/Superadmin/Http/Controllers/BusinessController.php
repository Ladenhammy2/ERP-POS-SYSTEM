<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\User;
use App\Support\TableParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaPayment;
use Modules\Superadmin\Models\SaSubscription;
use Modules\Superadmin\Support\SaAudit;

/**
 * Platform view of every tenant — list, suspend, and impersonate.
 */
class BusinessController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Company::query()
            ->withCount('users')
            ->orderBy('name');

        if ($search = trim((string) $request->input('search', ''))) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($status = $request->input('subscription_status')) {
            // Filter on each company's latest subscription only.
            $latestIds = SaSubscription::selectRaw('MAX(id)')->groupBy('company_id');
            $query->whereIn('id',
                SaSubscription::select('company_id')->where('status', $status)->whereIn('id', $latestIds)
            );
        }

        $companies = $query->paginate(TableParams::perPage($request, 25));

        // Attach the latest subscription + owner per company — resolved
        // here rather than via relations on the core Company model, which
        // must never reference module classes.
        $ids = $companies->getCollection()->pluck('id');
        $subscriptions = SaSubscription::with('package:id,name,price,interval')
            ->whereIn('company_id', $ids)->orderByDesc('id')->get()
            ->unique('company_id')->keyBy('company_id');
        $owners = SaCompanyMeta::with('owner:id,name,email')
            ->whereIn('company_id', $ids)->get()->keyBy('company_id');

        $companies->getCollection()->transform(function ($company) use ($subscriptions, $owners) {
            $company->subscription = $subscriptions->get($company->id);
            $company->owner = $owners->get($company->id)?->owner;

            return $company;
        });

        return response()->json($companies);
    }

    public function suspend(Company $company): JsonResponse
    {
        // SA-07 — a no-op "suspend" must not mint a fresh audit row that
        // reads like a real transition.
        if (! $company->is_active) {
            return response()->json(['message' => __('Business ":name" is already suspended.', ['name' => $company->name])], 422);
        }

        $company->update(['is_active' => false]);
        $this->audit('business_suspended', $company, "Suspended business \"{$company->name}\"");

        return response()->json(['message' => __('Business ":name" suspended.', ['name' => $company->name])]);
    }

    public function activate(Company $company): JsonResponse
    {
        if ($company->is_active) {
            return response()->json(['message' => __('Business ":name" is already active.', ['name' => $company->name])], 422);
        }

        $company->update(['is_active' => true]);
        $this->audit('business_activated', $company, "Activated business \"{$company->name}\"");

        return response()->json(['message' => __('Business ":name" activated.', ['name' => $company->name])]);
    }

    /**
     * Direct package assignment — skips the checkout/payment flow for
     * installs the platform owner manages manually. Creates a fresh ACTIVE
     * subscription (latest-by-id wins in SubscriptionService::currentFor,
     * so it supersedes whatever the company had). ends_at NULL means the
     * subscription never expires — internal assignments don't lapse into
     * write-lock.
     */
    public function assignPackage(Request $request, Company $company): JsonResponse
    {
        $validated = $request->validate([
            'package_id' => ['required', 'integer', 'exists:sa_packages,id'],
            'ends_at' => ['nullable', 'date', 'after_or_equal:today', 'before_or_equal:+50 years'],
        ]);

        // SA-07 — an instant ACTIVE assignment while a checkout sits in
        // review would let that review "approve" on top of this plan.
        if (SaPayment::where('company_id', $company->id)
            ->where('status', SaPayment::STATUS_PENDING)->exists()) {
            return response()->json(['message' => __('A payment review is pending for this business — resolve it first.')], 422);
        }

        $package = SaPackage::findOrFail($validated['package_id']);

        $subscription = SaSubscription::create([
            'company_id' => $company->id,
            'package_id' => $package->id,
            'status' => SaSubscription::STATUS_ACTIVE,
            'starts_at' => now(),
            'ends_at' => $validated['ends_at'] ?? null,
            'price_paid' => 0,
        ]);

        // The per-company enabled-modules list caches for 5 minutes — the
        // new package's module set must bite immediately, not after TTL.
        Cache::forget('modules:enabled:' . $company->id);

        $this->audit('package_assigned', $company,
            "Assigned package \"{$package->name}\" to \"{$company->name}\"");

        return response()->json([
            'message' => __('Package ":package" assigned to :company.', ['package' => $package->name, 'company' => $company->name]),
            'data' => $subscription,
        ]);
    }

    /**
     * Login as the tenant's owner for troubleshooting. The real user id is
     * kept in session so the impersonation banner can return, and the
     * /api/user payload exposes `impersonated_by`.
     */
    public function impersonate(Request $request, Company $company): JsonResponse
    {
        $ownerId = SaCompanyMeta::where('company_id', $company->id)->value('owner_user_id');
        $target = $ownerId
            ? User::find($ownerId)
            : $company->users()->orderBy('users.id')->first();

        if (! $target) {
            return response()->json(['message' => __('No user found for this business.')], 422);
        }

        // Capture the real actor BEFORE the session is swapped — after
        // Auth::login the audit helper's Auth::id() would record the
        // impersonated user as the actor of their own impersonation.
        $impersonatorId = Auth::id();
        $request->session()->put('impersonator_id', $impersonatorId);
        Auth::login($target);
        $request->session()->put('current_company_id', $company->id);
        $request->session()->forget('current_branch_id');

        $this->audit('impersonation_started', $company,
            "Started impersonating \"{$target->name}\" of \"{$company->name}\"",
            $impersonatorId);

        return response()->json([
            'message' => __('Now impersonating :name', ['name' => $target->name]),
            'user_id' => $target->id,
        ]);
    }

    private function audit(string $action, Company $company, string $description, ?int $actorId = null): void
    {
        SaAudit::write($action, 'Company', $company->id, $company->name, $description,
            companyId: $company->id, actorId: $actorId);
    }
}
