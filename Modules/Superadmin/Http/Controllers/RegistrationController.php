<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\User;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\Superadmin\Jobs\SendEmail;
use Modules\Superadmin\Models\SaAffiliate;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaPackage;
use Modules\Superadmin\Models\SaReferral;
use Modules\Superadmin\Models\SaSetting;
use Modules\Superadmin\Services\SubscriptionService;

/**
 * Public company + owner self-registration — UltimatePOS-style wizard:
 * business details, business settings, and owner credentials provision a
 * fully-working tenant in one transaction (company, head-office branch,
 * owner user, module seed data, trial subscription, welcome email).
 */
class RegistrationController extends Controller
{
    public function __construct(private SubscriptionService $service) {}

    /** Public dropdown data for the wizard — currencies + trial packages. */
    public function options(): JsonResponse
    {
        return response()->json([
            'currencies' => Currency::where('is_active', true)
                ->orderBy('code')->get(['code', 'name', 'symbol']),
            'packages' => SaPackage::where('is_active', true)
                ->orderBy('sort_order')->orderBy('price')
                ->get(['id', 'name', 'description', 'price', 'interval', 'trial_days']),
            'billing_currency' => SaSetting::billingCurrency(),
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // Step 1 — business details
            'company_name' => 'required|string|max:255',
            'start_date' => 'nullable|date',
            'currency_code' => 'nullable|string|size:3|exists:currencies,code',
            'website' => 'nullable|url|max:255',
            'phone' => 'nullable|string|max:50',
            'alternate_phone' => 'nullable|string|max:50',
            'country' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'landmark' => 'nullable|string|max:255',
            'timezone' => ['nullable', 'string', 'max:100', Rule::in(DateTimeZone::listIdentifiers())],
            'logo' => 'nullable|image|mimes:jpeg,png,jpg,gif,webp|max:2048',

            // Step 2 — business settings
            'tax_label_1' => 'nullable|string|max:100',
            'tax_number' => 'nullable|string|max:100',
            'tax_label_2' => 'nullable|string|max:100',
            'tax_number_2' => 'nullable|string|max:100',
            'fy_start_month' => 'nullable|integer|min:1|max:12',
            'stock_accounting_method' => 'nullable|in:fifo,lifo,wac',
            'default_profit_percent' => 'nullable|numeric|min:0|max:100',

            // Step 3 — owner credentials
            'prefix' => 'nullable|in:Mr,Mrs,Miss,Dr',
            'first_name' => 'required|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'username' => 'nullable|string|min:4|max:50|alpha_dash|unique:users,username',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => ['required', 'string', \Illuminate\Validation\Rules\Password::default(), 'confirmed'],

            'package_id' => 'nullable|exists:sa_packages,id',
            'referral_code' => 'nullable|string|max:50',
        ]);

        $package = isset($validated['package_id'])
            ? SaPackage::where('is_active', true)->findOrFail($validated['package_id'])
            : SaPackage::where('is_active', true)->orderBy('sort_order')->orderBy('price')->first();

        [$company, $user] = DB::transaction(function () use ($validated, $request) {
            // FY start month → first day of that month this year, so the
            // existing date-typed column stays consistent; raw month also
            // kept in registration_data for exact round-trip.
            $fyStart = isset($validated['fy_start_month'])
                ? now()->startOfYear()->month((int) $validated['fy_start_month'])->startOfMonth()->toDateString()
                : null;

            $company = Company::create([
                'name' => $validated['company_name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'website' => $validated['website'] ?? null,
                'address' => $validated['landmark'] ?? null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? null,
                'postal_code' => $validated['postal_code'] ?? null,
                'country' => $validated['country'] ?? null,
                'tax_number' => $validated['tax_number'] ?? null,
                'default_currency_code' => $validated['currency_code'] ?? null,
                'timezone' => $validated['timezone'] ?? null,
                'fiscal_year_start' => $fyStart,
                'default_retail_profit_percent' => $validated['default_profit_percent'] ?? 0,
                'is_active' => true,
            ]);

            if ($request->hasFile('logo')) {
                $file = $request->file('logo');
                $filename = $file->hashName();
                $file->move(public_path('logos'), $filename);
                $company->update(['logo_path' => 'logos/'.$filename]);
            }

            // Head-office branch — the address from step 1 becomes the
            // primary business location so the tenant isn't branch-less.
            Branch::create([
                'company_id' => $company->id,
                'name' => $validated['company_name'].' — Head Office',
                'code' => 'HO',
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'address' => $validated['landmark'] ?? null,
                'city' => $validated['city'] ?? null,
                'state' => $validated['state'] ?? null,
                'postal_code' => $validated['postal_code'] ?? null,
                'country' => $validated['country'] ?? null,
                'is_head_office' => true,
                'is_active' => true,
            ]);

            $name = trim(implode(' ', array_filter([
                $validated['prefix'] ?? null,
                $validated['first_name'],
                $validated['last_name'] ?? null,
            ])));

            $user = User::create([
                'name' => $name,
                'username' => $validated['username'] ?? null,
                'email' => $validated['email'],
                'password' => $validated['password'],
                'role' => 'admin', // tenant admin — scoped to this company only
                'status' => 'active',
            ]);

            $company->users()->attach($user->id);

            SaCompanyMeta::create([
                'company_id' => $company->id,
                'owner_user_id' => $user->id,
                'registration_data' => array_filter([
                    'start_date' => $validated['start_date'] ?? null,
                    'alternate_phone' => $validated['alternate_phone'] ?? null,
                    'landmark' => $validated['landmark'] ?? null,
                    'tax_label_1' => $validated['tax_label_1'] ?? null,
                    'tax_label_2' => $validated['tax_label_2'] ?? null,
                    'tax_number_2' => $validated['tax_number_2'] ?? null,
                    'fy_start_month' => isset($validated['fy_start_month']) ? (int) $validated['fy_start_month'] : null,
                    'stock_accounting_method' => $validated['stock_accounting_method'] ?? 'wac',
                    'owner_prefix' => $validated['prefix'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''),
            ]);

            // Enabled modules seed per-company data (chart of accounts,
            // CRM metadata, …) — same convention as CompanyController.
            foreach (\App\Support\Modules::enabled() as $module) {
                $seeder = "Modules\\{$module['name']}\\Database\\Seeders\\{$module['name']}Seeder";
                if (class_exists($seeder) && method_exists($seeder, 'seedForCompany')) {
                    $seeder::seedForCompany($company->id);
                }
            }

            return [$company, $user];
        });

        if ($package) {
            $this->service->startTrial($company, $package);
        }

        if (! empty($validated['referral_code'])) {
            $affiliate = SaAffiliate::where('code', $validated['referral_code'])->where('is_active', true)->first();
            if ($affiliate) {
                SaReferral::firstOrCreate([
                    'affiliate_id' => $affiliate->id,
                    'company_id' => $company->id,
                ]);
            }
        }

        Auth::login($user);
        $request->session()->put('current_company_id', $company->id);
        $request->session()->regenerate();

        SendEmail::dispatch(
            $user->email,
            'Welcome to '.config('app.name'),
            "Hi {$user->name},\n\n"
                ."Your business \"{$company->name}\" is ready.\n\n"
                ."Sign in: ".url('/login')."\n"
                ."Login email: {$user->email}\n\n"
                .($package ? "Plan: {$package->name}".($package->trial_days ? " ({$package->trial_days}-day free trial)" : '')."\n\n" : '')
                ."— The ".config('app.name')." team"
        );

        return response()->json([
            'message' => 'Business registered — welcome aboard!',
            'trial' => $package?->trial_days,
        ], 201);
    }
}
