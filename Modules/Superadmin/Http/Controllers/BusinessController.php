<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\HRMbot\AuditLog;
use App\Models\User;
use App\Support\TableParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaSubscription;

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
        $company->update(['is_active' => false]);
        $this->audit('business_suspended', $company, "Suspended business \"{$company->name}\"");

        return response()->json(['message' => "Business \"{$company->name}\" suspended."]);
    }

    public function activate(Company $company): JsonResponse
    {
        $company->update(['is_active' => true]);
        $this->audit('business_activated', $company, "Activated business \"{$company->name}\"");

        return response()->json(['message' => "Business \"{$company->name}\" activated."]);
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
            return response()->json(['message' => 'No user found for this business.'], 422);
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
            'message' => "Now impersonating {$target->name}",
            'user_id' => $target->id,
        ]);
    }

    private function audit(string $action, Company $company, string $description, ?int $actorId = null): void
    {
        AuditLog::create([
            'company_id' => $company->id,
            'user_id' => $actorId ?? Auth::id(),
            'module' => 'superadmin',
            'action' => $action,
            'subject_type' => 'Company',
            'subject_id' => $company->id,
            'subject_name' => $company->name,
            'description' => $description,
            'old_values' => null,
            'new_values' => null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
