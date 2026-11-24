<?php

namespace Modules\Crm\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Crm\Models\CrmContactLogin;

class ContactLoginController extends Controller
{
    public function index(): JsonResponse
    {
        // crm_contact_logins has no company_id — scope through the contact.
        $user = Auth::user();

        return response()->json([
            'data' => CrmContactLogin::whereHas('contact', function ($q) use ($user) {
                $q->where('company_id', session('current_company_id'));
                // Assigned-only tier — same rule as ContactController.
                if (! $user?->hasPermission('crm.view_all')) {
                    $q->where(function ($w) use ($user) {
                        $w->where('assigned_to', $user?->id ?? 0)
                            ->orWhere('created_by', $user?->id ?? 0);
                    });
                }
            })
                ->with('contact:id,first_name,last_name,company_name,email,type')->latest()->get(),
        ]);
    }

    private function authorizeCompany(CrmContactLogin $login): void
    {
        // Company match alone lets a branch-restricted user manage logins
        // for contacts they cannot see — the scoped whereKey adds the
        // branch filter on top.
        abort_unless(
            $login->contact?->company_id === (int) session('current_company_id')
            && \Modules\Crm\Models\CrmContact::whereKey($login->contact_id)->exists(),
            404
        );
    }

    public function store(Request $request): JsonResponse
    {
        $companyId = (int) session('current_company_id');

        $validated = $request->validate([
            'contact_id' => [
                'required',
                Rule::exists('crm_leads_and_customers', 'id')->where('company_id', $companyId),
                Rule::unique('crm_contact_logins', 'contact_id'),
            ],
            'username' => ['required', 'string', 'max:255', Rule::unique('crm_contact_logins', 'username')],
            'password' => ['nullable', 'string', \Illuminate\Validation\Rules\Password::default()],
            'is_active' => ['nullable', 'boolean'],
        ]);

        // Company-scoped exists is not enough — the contact must also be
        // inside this user's branch scope.
        abort_unless(
            \Modules\Crm\Models\CrmContact::whereKey($validated['contact_id'])->exists(),
            422,
            'Contact is not accessible in your assigned branches'
        );

        // Blank password → generate a strong random one shown once.
        $generated = null;
        if (empty($validated['password'])) {
            $generated = \Illuminate\Support\Str::password(14, spaces: false);
            $validated['password'] = $generated;
        }

        $validated['password_changed_at'] = now();

        $login = DB::transaction(function () use ($validated) {
            $login = CrmContactLogin::create($validated);
            $this->logAudit('portal_login_created', $login);

            return $login;
        });

        return response()->json([
            'message' => __('Portal login created.'),
            'data' => $login->load('contact:id,first_name,last_name,company_name'),
            'generated_password' => $generated,
        ], 201);
    }

    public function update(Request $request, CrmContactLogin $contactLogin): JsonResponse
    {
        $this->authorizeCompany($contactLogin);

        $validated = $request->validate([
            'username' => ['sometimes', 'string', 'max:255', Rule::unique('crm_contact_logins', 'username')->ignore($contactLogin->id)],
            'password' => ['nullable', 'string', \Illuminate\Validation\Rules\Password::default()],
            'generate_password' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        // Password change/reset: stamp it so every live portal session is
        // invalidated on the next request, and clear any lockout.
        // generate_password produces a random one shown exactly once.
        $generated = null;
        if (! empty($validated['generate_password'])) {
            $generated = \Illuminate\Support\Str::password(14, spaces: false);
            $validated['password'] = $generated;
        }
        unset($validated['generate_password']);

        if (! empty($validated['password'])) {
            $validated['password_changed_at'] = now();
            $validated['failed_attempts'] = 0;
            $validated['locked_until'] = null;
        } else {
            unset($validated['password']);
        }

        DB::transaction(function () use ($contactLogin, $validated) {
            $contactLogin->update($validated);
            $this->logAudit('portal_login_updated', $contactLogin);
        });

        return response()->json([
            'message' => __('Portal login updated.'),
            'data' => $contactLogin->fresh(),
            'generated_password' => $generated,
        ]);
    }

    public function destroy(CrmContactLogin $contactLogin): JsonResponse
    {
        $this->authorizeCompany($contactLogin);

        DB::transaction(function () use ($contactLogin) {
            $this->logAudit('portal_login_deleted', $contactLogin);
            $contactLogin->delete();
        });

        return response()->json(['message' => __('Portal login deleted.')]);
    }

    private function logAudit(string $action, CrmContactLogin $login): void
    {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            // Subject-attributed: the login belongs to the contact's branch.
            'branch_id' => $login->contact?->branch_id,
            'user_id' => Auth::id(),
            'module' => 'crm_portal',
            'action' => $action,
            'subject_type' => 'CrmContactLogin',
            'subject_id' => $login->id,
            'subject_name' => $login->username,
            'description' => "CRM portal login {$login->username} {$action}",
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
