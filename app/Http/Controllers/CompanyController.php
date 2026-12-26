<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\User;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class CompanyController extends Controller
{
    public function index(): JsonResponse
    {
        $user = Auth::user();

        if ($user->isSuperadmin()) {
            $companies = Company::orderBy('name')->get();
        } else {
            // Company memberships plus companies reached only through branch
            // assignments — a branch-only user still lands in the right tenant.
            $companies = $user->accessibleCompanies();
        }

        return response()->json([
            'data' => $this->decorate($companies->each(fn ($c) => $this->hideGatewaySecrets($c))),
        ]);
    }

    /**
     * Reference tables for the delete affordance — a company delete
     * cascades through every company_id in the schema, so the UI must
     * show what dies and refuse the session company.
     */
    private const REFERENCE_TABLES = [
        'users' => 'company_user',
        'branches' => 'branches',
        'employees' => 'employees',
        'sales' => 'sales',
        'purchases' => 'purchase_orders',
        'payslips' => 'payslips',
    ];

    private function decorate($companies)
    {
        $ids = $companies->pluck('id');
        $sessionCompanyId = (int) session('current_company_id');

        // One grouped count per table — no per-company query fan-out.
        $counts = [];
        foreach (self::REFERENCE_TABLES as $key => $table) {
            $counts[$key] = \Illuminate\Support\Facades\DB::table($table)
                ->whereIn('company_id', $ids)
                ->groupBy('company_id')
                ->get(['company_id', \Illuminate\Support\Facades\DB::raw('COUNT(*) as c')])
                ->pluck('c', 'company_id');
        }

        return $companies->each(function ($company) use ($counts, $sessionCompanyId) {
            $company->references = array_map(
                fn ($map) => (int) ($map[$company->id] ?? 0),
                $counts
            );
            $company->is_current = $company->id === $sessionCompanyId;
        });
    }

    /**
     * Lightweight search endpoint for autocomplete pickers — returns the
     * companies the actor can access plus the session's current company, so
     * page filters can mirror the sidebar's company selector.
     */
    public function search(Request $request): JsonResponse
    {
        $user = Auth::user();
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        if ($user->isSuperadmin()) {
            $companies = Company::orderBy('name')->get();
        } else {
            // Memberships + branch-derived companies; an employee's company
            // comes from their employee record. Suspended tenants stay out
            // of the picker feed (accessibleCompanies filters them too).
            $companies = $user->accessibleCompanies()
                ->merge(collect([$user->employee?->company])->filter()->where('is_active', true))
                ->unique('id')
                ->values();
        }

        // Pickers allow switching only when there's somewhere to go AND
        // the actor may switch — switching is admin-only (the endpoint
        // enforces it too), so a non-admin member always gets the
        // read-only label even when they belong to several companies.
        // Count before the search filter narrows the list.
        $canSwitch = $user->isSuperadmin() || ($user->isAdmin() && $companies->count() > 1);

        if ($search !== '') {
            $companies = $companies->filter(
                fn ($company) => stripos((string) $company->name, $search) !== false
            )->values();
        }

        // This endpoint is open to any authenticated user — the gateway
        // secrets must never ride along in the payload.
        return response()->json([
            'data' => $companies->take($limit)->values()->each(fn ($c) => $this->hideGatewaySecrets($c)),
            'current_id' => session('current_company_id'),
            'can_switch' => $canSwitch,
        ]);
    }

    public function create(Request $request): JsonResponse
    {
        // A company is a billing entity — only the platform owner creates
        // one. `companies.create` is platform-reserved so the middleware
        // already blocks everyone else; this stays as defense-in-depth.
        if (! Auth::user()?->isSuperadmin()) {
            return response()->json(['message' => __('Only the platform owner can create a business.')], 403);
        }

        $validated = $request->validate($this->rules());
        unset($validated['logo_path'], $validated['letterhead_path']);

        $storedKeys = [];
        if ($request->hasFile('logo')) {
            $storedKeys[] = $validated['logo_path'] = \App\Support\SecureUpload::image(
                $request->file('logo'), 'logo', ['dir' => 'logos', 'field' => 'logo']
            )->storage_key;
        }

        if ($request->hasFile('letterhead')) {
            $storedKeys[] = $validated['letterhead_path'] = \App\Support\SecureUpload::image(
                $request->file('letterhead'), 'logo', ['dir' => 'letterheads', 'field' => 'letterhead']
            )->storage_key;
        }

        unset($validated['logo'], $validated['letterhead']);

        // Atomic tenant provisioning: the company row, its module seeds,
        // the creator membership, and the audit all commit or roll back
        // together — a failed seeder can't mint a half-seeded company and
        // a failed audit can't leave a silent create.
        try {
            $company = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $storedKeys) {
                $company = Company::create($validated);

                // The files were stored pre-row under the session tenant —
                // rebind them to the company they belong to, in-tx so a
                // rollback keeps the ledger consistent with the file.
                foreach ($storedKeys as $key) {
                    \App\Support\StorageUsage::assignCompany('local', $key, $company->id);
                }

                // Enabled modules seed per-company data (chart of accounts,
                // CRM metadata, …). Convention:
                // <Name>Seeder::seedForCompany($id) — guarded so company
                // creation works with modules removed.
                foreach (\App\Support\Modules::enabled() as $module) {
                    $seeder = "Modules\\{$module['name']}\\Database\\Seeders\\{$module['name']}Seeder";
                    if (class_exists($seeder) && method_exists($seeder, 'seedForCompany')) {
                        $seeder::seedForCompany($company->id);
                    }
                }

                $user = Auth::user();
                if ($user) {
                    $company->users()->attach($user->id);
                }

                $this->logAudit('created', $company, null, $company->getAttributes());

                return $company;
            });
        } catch (\Throwable $e) {
            // Tenant rolled back — the branding files must not orphan.
            foreach ($storedKeys as $key) {
                \App\Support\StorageUsage::release('local', $key);
            }
            throw $e;
        }

        return response()->json([
            'message' => __('Company created successfully'),
            'data' => $this->hideGatewaySecrets($company),
        ], 201);
    }

    public function update(Request $request, $id): JsonResponse
    {
        $company = Company::findOrFail($id);

        // Company settings are company-level config (gateways, currency,
        // timezone, receipt layout) — membership isn't enough. A
        // branch-restricted holder of `companies.edit` reaches the company
        // via accessibleCompanies() but must not rewrite tenant-wide
        // settings; hasCompanyAccess() is false the moment they hold any
        // branch rows in that company.
        $user = Auth::user();
        if ($user && ! $user->isSuperadmin() && ! $user->hasCompanyAccess($company->id)) {
            return response()->json(['message' => __('You do not have access to this company.')], 403);
        }

        $validated = $request->validate($this->rules($company));
        unset($validated['logo_path'], $validated['letterhead_path']);

        // Suspension is a platform lever — tenant members may not flip
        // their own company inactive (self-lockout) nor reactivate it.
        if (! $user->isSuperadmin()) {
            unset($validated['is_active']);
        }

        if ($request->hasFile('logo')) {
            $validated['logo_path'] = \App\Support\SecureUpload::image(
                $request->file('logo'), 'logo', ['dir' => 'logos', 'field' => 'logo', 'company_id' => $company->id]
            )->storage_key;
        }

        if ($request->hasFile('letterhead')) {
            $validated['letterhead_path'] = \App\Support\SecureUpload::image(
                $request->file('letterhead'), 'logo', ['dir' => 'letterheads', 'field' => 'letterhead', 'company_id' => $company->id]
            )->storage_key;
        }

        unset($validated['logo'], $validated['letterhead']);

        if (isset($validated['exchange_rates']) && is_array($validated['exchange_rates'])) {
            $normalizedRates = [];
            foreach ($validated['exchange_rates'] as $item) {
                if (!is_array($item) || empty($item['currency_code'])) {
                    continue;
                }
                $code = strtoupper(trim((string) $item['currency_code']));
                if ($code === $company->default_currency_code) {
                    continue;
                }
                $baseToRate = !empty($item['base_to_rate']) ? (float) $item['base_to_rate'] : null;
                $rateToBase = !empty($item['rate_to_base']) ? (float) $item['rate_to_base'] : null;

                if ($baseToRate !== null && $baseToRate > 0 && ($rateToBase === null || $rateToBase <= 0)) {
                    $rateToBase = round(1.0 / $baseToRate, 8);
                } elseif ($rateToBase !== null && $rateToBase > 0 && ($baseToRate === null || $baseToRate <= 0)) {
                    $baseToRate = round(1.0 / $rateToBase, 4);
                }

                if ($rateToBase > 0 && $baseToRate > 0) {
                    $normalizedRates[$code] = [
                        'currency_code' => $code,
                        'rate_to_base' => $rateToBase,
                        'base_to_rate' => $baseToRate,
                        'updated_at' => now()->toDateTimeString(),
                    ];
                }
            }
            $validated['exchange_rates'] = $normalizedRates;
        }

        // Secrets omitted from the payload keep their stored values — the
        // client never receives them, so "blank" means "unchanged".
        foreach (['email_gateway_config', 'sms_gateway_config'] as $key) {
            if (isset($validated[$key]) && is_array($validated[$key])) {
                $existing = $company->getAttribute($key) ?? [];
                foreach (['password', 'api_key', 'api_secret', 'token'] as $secret) {
                    if (!array_key_exists($secret, $validated[$key]) && isset($existing[$secret])) {
                        $validated[$key][$secret] = $existing[$secret];
                    }
                }
            }
        }

        $oldValues = $company->getAttributes();

        // Write + audit in one transaction — a failed audit rolls the
        // update back instead of leaving a silent committed change.
        \Illuminate\Support\Facades\DB::transaction(function () use ($company, $validated, $oldValues) {
            $company->update($validated);

            $this->logAudit('updated', $company,
                $this->redactGatewaySecrets($oldValues),
                $this->redactGatewaySecrets($company->fresh()->getAttributes()));
        });

        // A replaced logo/letterhead leaves its file orphaned — drop the
        // old copy once the update commits.
        if (isset($validated['logo_path'])) {
            $this->unlinkBranding($oldValues['logo_path'] ?? null, $company->id);
        }
        if (isset($validated['letterhead_path'])) {
            $this->unlinkBranding($oldValues['letterhead_path'] ?? null, $company->id);
        }

        return response()->json([
            'message' => __('Company updated successfully'),
            'data' => $this->hideGatewaySecrets($company->fresh()),
        ]);
    }

    public function destroy($id): JsonResponse
    {
        $company = Company::findOrFail($id);

        // `companies.delete` is platform-reserved — only the platform
        // owner reaches here. Kept explicit as defense-in-depth; the old
        // module-conditional member path was dead code the middleware
        // could never let through.
        $user = Auth::user();
        if (! $user?->isSuperadmin()) {
            return response()->json(['message' => __('Only the platform owner can delete a business.')], 403);
        }

        // You cannot raze the building you're standing in: the delete
        // audit is written into the session company's stream, so the
        // session company must still exist afterwards.
        if ((int) session('current_company_id') === (int) $company->id) {
            return response()->json([
                'message' => __('Switch to another company before deleting this one.'),
            ], 422);
        }

        $oldValues = $company->getAttributes();
        $companyName = $company->name;
        $brandingPaths = [$oldValues['logo_path'] ?? null, $oldValues['letterhead_path'] ?? null];

        // The whole tenant cascades — wrap the wipe and its audit in one
        // transaction so a failed audit can't leave a silent delete.
        // The tenant's audit trail detaches (company_id → NULL via
        // nullOnDelete) rather than dying with it.
        \Illuminate\Support\Facades\DB::transaction(function () use ($company, $oldValues, $companyName) {
            $company->delete();
            $this->logAudit('deleted', null, $oldValues, null, $companyName);
        });

        // Branding files live outside the cascade — clean them up once
        // the delete is committed (they can't roll back anyway).
        foreach ($brandingPaths as $path) {
            $this->unlinkBranding($path, $company->id);
        }

        return response()->json([
            'message' => __('Company deleted successfully'),
        ]);
    }

    public function switch($id): JsonResponse
    {
        $user = Auth::user();
        $company = Company::find($id);

        if (!$company) {
            return response()->json(['message' => __('Company not found')], 404);
        }

        // Company switching is admin-only — the sidebar, filter selects,
        // and App.jsx all gate on is_admin, and this endpoint now enforces
        // the same rule (a member could previously hop between their own
        // companies by raw API despite the read-only UI).
        if (!$user->isSuperadmin() && !$user->isAdmin()) {
            return response()->json(['message' => __('Only admins can switch companies.')], 403);
        }

        // Superadmins switch anywhere; admins may switch only among their
        // own memberships — a company admin with two businesses can hop
        // between them, a tenant admin can never leave their tenant.
        if (!$user->isSuperadmin() && !$user->accessibleCompanies()->contains('id', $company->id)) {
            return response()->json(['message' => __('You do not have access to this company.')], 403);
        }

        // Store the model id, not the raw route param — the param is a
        // string and every client-side comparison against the integer
        // companies[].id fails on it, which is what made the sidebar
        // label fall back to companies[0] after a reload.
        session(['current_company_id' => $company->id]);
        // The previous session branch belongs to the old company — reset so
        // EnforceUserScope re-resolves access for the new tenant.
        session()->forget('current_branch_id');

        $this->logAudit('updated', $company, null, null, null, "Switched to company \"{$company->name}\"");

        return response()->json([
            'message' => __('Switched to ') . $company->name,
            'data' => $company,
        ]);
    }

    public function current(): JsonResponse
    {
        $companyId = session('current_company_id');

        if (!$companyId) {
            $first = Auth::user()?->accessibleCompanies()->first();
            if ($first) {
                session(['current_company_id' => $first->id]);
                $companyId = $first->id;
            }
        }

        // Settings shape changes only via save() — Company::booted forgets
        // this key on write. The redacted array is cached, never the model
        // (keeps gateway secrets out of the cache store entirely).
        $data = $companyId
            ? Cache::remember("company:current:{$companyId}", now()->addMinutes(10), function () use ($companyId) {
                $company = Company::with('currency')->find($companyId);
                return $company ? $this->hideGatewaySecrets($company)->toArray() : null;
            })
            : null;

        // Live (uncached) subscription summary — the SPA's lock gate
        // reads it, so approvals/expiry must show on the next request,
        // not after the 10-min cache above. Absent module → key omitted,
        // clients treat that as unrestricted.
        if (is_array($data)) {
            try {
                $moduleOn = collect(\App\Support\Modules::enabled())
                    ->contains('name', 'Superadmin');
                if ($moduleOn) {
                    $service = app(\Modules\Superadmin\Services\SubscriptionService::class);
                    $sub = $service->governingFor($companyId);
                    $data['subscription'] = $sub === null
                        ? ['status' => 'none']
                        : [
                            'status' => $service->effectiveStatus($companyId),
                            'package' => $sub->package?->name,
                            'trial_ends_at' => $sub->trial_ends_at,
                            'ends_at' => $sub->ends_at,
                        ];
                }
            } catch (\Throwable) {
                // Module present but unmigrated/broken — never block the
                // company payload on billing state.
            }
        }

        return response()->json(['data' => $data]);
    }

    // Branding files live under public/logos and public/letterheads — the
    // only dirs this controller writes to. Anything else (legacy paths,
    // external URLs, seeds) is left alone; a normalized `storage/…`
    // prefix maps onto the same public dirs.
    private function unlinkBranding(?string $path, ?int $companyId = null): void
    {
        // The counted copy is the local-disk one — release() measures and
        // debits it; CompanyBranding::delete clears any legacy public
        // leftovers (pre-migration layout) on top.
        $freed = \App\Support\CompanyBranding::delete($path, 'logos')
            + \App\Support\CompanyBranding::delete($path, 'letterheads');
        if ($freed > 0 && $companyId) {
            \App\Support\StorageUsage::debit($companyId, $freed);
        }
    }

    // Gateway credentials are write-mostly — never echo secrets back to the
    // client or persist them into the audit trail.
    private function hideGatewaySecrets(Company $company): Company
    {
        foreach (['email_gateway_config', 'sms_gateway_config'] as $key) {
            $config = $company->getAttribute($key);
            if (is_array($config)) {
                unset($config['password'], $config['api_key'], $config['api_secret'], $config['token']);
                $company->setAttribute($key, $config);
            }
        }

        return $company;
    }

    private function redactGatewaySecrets(array $attributes): array
    {
        foreach (['email_gateway_config', 'sms_gateway_config'] as $key) {
            $config = isset($attributes[$key]) ? json_decode($attributes[$key], true) : null;
            if (is_array($config)) {
                unset($config['password'], $config['api_key'], $config['api_secret'], $config['token']);
                $attributes[$key] = json_encode($config);
            }
        }

        return $attributes;
    }

    private function logAudit(string $action, ?Company $company, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        AuditLog::create([
            'company_id' => $company?->id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'settings',
            'action' => $action,
            'subject_type' => 'Company',
            'subject_id' => $company?->id,
            'subject_name' => $subjectName ?? ($company?->name ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $company?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $companyName): string
    {
        $name = $companyName ?? 'Unknown company';

        return match ($action) {
            'created' => "Created company settings \"{$name}\"",
            'updated' => "Updated company settings \"{$name}\"",
            'deleted' => "Deleted company \"{$name}\"",
            default => "{$action} company settings \"{$name}\"",
        };
    }

    /** The update validation contract — shared with assistant tooling. */
    public function rulesFor(?Company $company = null): array
    {
        return $this->rules($company);
    }

    private function rules(?Company $company = null): array
    {
        return [
            'name' => 'required|string|max:255',
            'legal_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'website' => 'nullable|url|max:255',
            'address' => 'nullable|string|max:500',
            'city' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'tax_number' => 'nullable|string|max:100',
            'registration_number' => 'nullable|string|max:100',
            'default_currency_code' => ['nullable', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode($company?->default_currency_code)],
            'timezone' => 'nullable|string|max:100',
            'date_format' => 'nullable|string|max:50',
            'default_pagination' => 'nullable|integer|min:1|max:500',
            'pos_idle_lock_minutes' => 'nullable|integer|min:1|max:480',
            'page_live_refresh_seconds' => 'nullable|integer|min:0|max:3600',
            'pos_max_discount_percent' => 'nullable|numeric|min:0|max:100',
            'attendance_geofence_required' => 'nullable|boolean',
            'default_currency_precision' => 'nullable|integer|min:0|max:6',
            'currency_symbol_position' => 'nullable|string|in:before,after',
            'invoice_header_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'receipt_settings' => 'nullable|array|max:50',
            'receipt_settings.mode' => 'nullable|string|in:a4,thermal',
            'receipt_settings.paper_width' => 'nullable|integer|in:58,80',
            'receipt_settings.show_logo' => 'nullable|boolean',
            'receipt_settings.show_customer' => 'nullable|boolean',
            'receipt_settings.show_cashier' => 'nullable|boolean',
            'receipt_settings.show_tax_breakdown' => 'nullable|boolean',
            'receipt_settings.show_due_balance' => 'nullable|boolean',
            'receipt_settings.show_barcode' => 'nullable|boolean',
            'receipt_settings.auto_print' => 'nullable|boolean',
            'receipt_settings.copies' => 'nullable|integer|min:1|max:3',
            'receipt_settings.header_note' => 'nullable|string|max:255',
            'receipt_settings.footer_text' => 'nullable|string|max:500',
            'default_retail_profit_percent' => 'nullable|numeric|min:0|max:100',
            'default_wholesale_profit_percent' => 'nullable|numeric|min:0|max:100',
            'fiscal_year_start' => 'nullable|date',
            'email_gateway_config' => 'nullable|array|max:50',
            'email_gateway_config.from_address' => 'nullable|email|max:255',
            'email_gateway_config.from_name' => 'nullable|string|max:255',
            'email_gateway_config.reply_to' => 'nullable|email|max:255',
            'sms_gateway_config' => 'nullable|array|max:50',
            'sms_gateway_config.endpoint' => 'nullable|url|max:255',
            'sms_gateway_config.api_key' => 'nullable|string|max:255',
            'sms_gateway_config.sender_id' => 'nullable|string|max:50',
            'logo_path' => 'nullable|string|max:255',
            'logo' => ['nullable', 'file'],
            'letterhead_path' => 'nullable|string|max:255',
            'letterhead' => ['nullable', 'file'],
            'description' => 'nullable|string|max:2000',
            'exchange_rates' => 'nullable|array|max:50',
            'exchange_rates.*.currency_code' => ['required_with:exchange_rates', 'string', 'size:3', 'exists:currencies,code'],
            'exchange_rates.*.rate_to_base' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'exchange_rates.*.base_to_rate' => ['nullable', 'numeric', 'gt:0', 'max:999999999'],
            'is_active' => 'boolean',
        ];
    }
}
