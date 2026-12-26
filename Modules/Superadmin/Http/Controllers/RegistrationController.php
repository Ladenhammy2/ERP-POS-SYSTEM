<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Currency;
use App\Models\HRMbot\AuditLog;
use App\Models\User;
use App\Rules\NotDisposableEmail;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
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

    /**
     * Registration OTP — step one of proof-of-inbox. Mails a 6-digit
     * code; entering it at verify-code mints a single-use
     * verification_token without which register() refuses to provision.
     * Responses are identical whether or not the address is already
     * registered (taken addresses get a notice, never a usable code).
     */
    public function sendCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // dns = the domain must actually accept mail; disposable
            // strips throwaway inboxes the OTP can't catch.
            'email' => ['required', 'email:rfc,dns', 'max:255', new NotDisposableEmail],
        ]);
        $email = strtolower($validated['email']);

        // Per-IP daily cap on code sends — a coarse backstop, not the
        // primary gate: the 3/hr per-email cap bounds each recipient and
        // OTP is required before any tenant exists. 25/day tolerates
        // carrier-grade NAT pools sharing one egress IP.
        if (RateLimiter::tooManyAttempts('register-code-ip:'.$request->ip(), 25)) {
            return response()->json([
                'message' => __('Too many verification requests today. Please try again tomorrow.'),
            ], 429);
        }
        RateLimiter::hit('register-code-ip:'.$request->ip(), 86400);

        if (User::where('email', $email)->exists()) {
            if (! RateLimiter::tooManyAttempts('register-notice:'.$email, 3)) {
                RateLimiter::hit('register-notice:'.$email, 86400);
                SendEmail::dispatch(
                    $email,
                    __('Sign-in attempt notice — :app', ['app' => config('app.name')]),
                    __('Hi,')."\n\n"
                        .__('Someone just tried to register a new business with this email address.')."\n"
                        .__('If that was you, sign in instead — this address already has an account.')."\n"
                        .__("If it wasn't you, no action is needed; nothing was created.")."\n\n"
                        ."— ".__('The :app team', ['app' => config('app.name')])
                );
            }

            return response()->json([
                'message' => __('If that address can receive mail, a verification code is on its way.'),
            ]);
        }

        // A live fresh OTP can't be clobbered — without this, a stranger
        // re-requesting a code for the victim's address would rotate the
        // session binding (below) out from under them. ~2 min covers the
        // delivery+typing window; after that a resend mints a new code
        // bound to the requesting session.
        $existing = Cache::get(self::otpKey($email));
        if ($existing
            && ($existing['expires'] ?? 0) > time()
            && time() - ($existing['created'] ?? 0) < 120) {
            return response()->json([
                'message' => __('If that address can receive mail, a verification code is on its way.'),
            ]);
        }

        // Two recipient bounds: 3/hr paces resends, 6/day caps total
        // mail-bomb volume a stranger can trigger to this address —
        // the per-IP cap alone can't bound a distributed sender.
        if (RateLimiter::tooManyAttempts('register-code-daily:'.$email, 6)
            || RateLimiter::tooManyAttempts('register-code:'.$email, 3)) {
            return response()->json([
                'message' => __('Please wait before requesting another code.'),
            ], 429);
        }
        RateLimiter::hit('register-code-daily:'.$email, 86400);
        RateLimiter::hit('register-code:'.$email, 3600);

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        Cache::put(self::otpKey($email), [
            // HMAC'd, not a bare SHA-256 — a cache-store reader can't
            // brute a 6-digit space without the app key.
            'hash' => self::otpHash($code),
            // Bound to THIS session — verify-code only compares codes
            // presented by the requesting session, so a stranger who
            // knows the address can't burn or guess the victim's code.
            'sid' => $request->session()->getId(),
            'attempts' => 0,
            'created' => time(),
            'expires' => now()->addMinutes(10)->getTimestamp(),
        ], 600);

        $appName = config('app.name');
        $appNameHtml = e($appName);
        $hiLine = e(__('Hi,'));
        $codeIntro = e(__('Enter this code to verify your email address and continue your business registration:'));
        $codeExpiry = e(__('This code expires in 10 minutes. If you did not sign up, you can ignore this message.'));
        $teamLine = '&mdash; '.e(__('The :app team', ['app' => $appName]));
        $html = <<<HTML
        <!DOCTYPE html>
        <html><body style="margin:0;padding:24px;background:#f4f6f8;font-family:Arial,Helvetica,sans-serif;">
          <div style="max-width:480px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;padding:32px;">
            <p style="margin:0 0 20px;font-size:18px;font-weight:bold;color:#1f2937;">{$appNameHtml}</p>
            <p style="margin:0 0 12px;color:#374151;">{$hiLine}</p>
            <p style="margin:0 0 24px;color:#374151;">{$codeIntro}</p>
            <p style="margin:0 0 24px;text-align:center;font-size:34px;font-weight:bold;letter-spacing:10px;color:#1f2937;">{$code}</p>
            <p style="margin:0 0 8px;color:#6b7280;font-size:13px;">{$codeExpiry}</p>
            <p style="margin:0;color:#6b7280;font-size:13px;">{$teamLine}</p>
          </div>
        </body></html>
        HTML;

        SendEmail::dispatch(
            $email,
            __('Your verification code — :app', ['app' => $appName]),
            __('Hi,')."\n\n".__('Enter this code to verify your email address and continue your business registration: :code', ['code' => $code])."\n\n".__('This code expires in 10 minutes.')."\n\n— ".__('The :app team', ['app' => $appName]),
            $html
        );

        return response()->json([
            'message' => __('If that address can receive mail, a verification code is on its way.'),
        ]);
    }

    /**
     * Registration OTP — step two. Correct code → single-use
     * verification_token (1h) bound to the verified address; register()
     * pulls it during provisioning. The OTP is bound to the session that
     * requested it: guesses from any other session are refused BEFORE the
     * attempt counter, so knowing a victim's email can't burn their code
     * (the old 5-strikes burn made a stranger's wrong guesses lethal).
     * Within the owning session 5 wrong attempts still burns the code —
     * self-inflicted, and bounds brute force to 5/1M per OTP.
     */
    public function verifyCode(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'code' => ['required', 'string', 'size:6'],
        ]);
        $email = strtolower($validated['email']);

        $key = self::otpKey($email);
        $otp = Cache::get($key);

        $foreignSession = $otp
            && ! hash_equals((string) ($otp['sid'] ?? ''), $request->session()->getId());

        if (! $otp || $foreignSession || ! hash_equals($otp['hash'], self::otpHash($validated['code']))) {
            if ($otp && ! $foreignSession) {
                $otp['attempts']++;
                if ($otp['attempts'] >= 5) {
                    Cache::forget($key);
                } else {
                    Cache::put($key, $otp, max(1, $otp['expires'] - time()));
                }
            }

            return response()->json([
                'message' => __('That code is invalid or expired — request a new one.'),
                'errors' => ['code' => ['That code is invalid or expired — request a new one.']],
            ], 422);
        }

        Cache::forget($key);
        $token = Str::random(48);
        Cache::put('reg-token:'.$token, $email, 3600);

        return response()->json([
            'message' => __('Email verified.'),
            'verification_token' => $token,
        ]);
    }

    private static function otpKey(string $email): string
    {
        return 'reg-otp:'.hash('sha256', $email);
    }

    /** Keyed OTP digest — offline brute of the 6-digit space needs the app key. */
    private static function otpHash(string $code): string
    {
        return hash_hmac('sha256', $code, (string) config('app.key'));
    }

    public function register(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // Step 1 — business details
            'company_name' => 'required|string|max:255',
            'start_date' => 'nullable|date',
            'currency_code' => ['nullable', 'string', 'size:3', Rule::exists('currencies', 'code')->where('is_active', true)],
            'website' => 'nullable|url|max:255',
            'phone' => 'nullable|string|max:50',
            'alternate_phone' => 'nullable|string|max:50',
            'country' => 'nullable|string|max:100',
            'state' => 'nullable|string|max:100',
            'city' => 'nullable|string|max:100',
            'postal_code' => 'nullable|string|max:20',
            'landmark' => 'nullable|string|max:255',
            'timezone' => ['nullable', 'string', 'max:100', Rule::in(DateTimeZone::listIdentifiers())],
            'logo' => ['nullable', 'file'],

            // Step 2 — business settings
            'tax_label_1' => 'nullable|string|max:100',
            'tax_number' => 'nullable|string|max:100',
            'tax_label_2' => 'nullable|string|max:100',
            'tax_number_2' => 'nullable|string|max:100',
            'fy_start_month' => 'nullable|integer|min:1|max:12',
            'stock_accounting_method' => 'nullable|in:fifo,lifo,wac',
            'default_profit_percent' => 'nullable|numeric|min:0|max:100',

            // Step 3 — owner credentials. No unique: rules here — a 422
            // on a taken email/username is a registration-enumeration
            // oracle; existence is checked and answered identically below.
            'prefix' => 'nullable|in:Mr,Mrs,Miss,Dr',
            'first_name' => 'required|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'username' => 'nullable|string|min:4|max:50|alpha_dash',
            'email' => ['required', 'email:rfc,dns', 'max:255', new NotDisposableEmail],
            'password' => ['required', 'string', \Illuminate\Validation\Rules\Password::default(), 'confirmed'],
            // Proof-of-inbox token from verify-code — no code, no tenant.
            'verification_token' => 'required|string|max:64',

            // Every tenant must pick a plan — no silent default.
            'package_id' => ['required', Rule::exists('sa_packages', 'id')->where('is_active', true)],
            'referral_code' => 'nullable|string|max:50',
        ]);

        // One canonical form everywhere — the token, limiter keys and
        // mail paths already lowercase; storing the same form keeps
        // identity collation-independent (a CS collation would otherwise
        // treat User@x.com / user@x.com as two accounts).
        $email = strtolower($validated['email']);

        // Registering on an existing session must not leak that tenant's
        // scope into the provisioning writes — the drift guard would
        // rewrite seed rows' company_id to the stale session company.
        $request->session()->forget(['current_company_id', 'current_branch_id']);

        // Per-IP daily cap — a coarse backstop, not the abuse gate: every
        // provision already requires a single-use token minted against a
        // verified real inbox (that's the scarce resource, not the IP).
        // 20/day bounds bulk creation from one node while carrier-grade
        // NAT pools (thousands per egress IP — common in target markets)
        // don't lock legitimate signups out. users.email UNIQUE is the
        // identity-level bound — one account per inbox, IP-independent.
        if (RateLimiter::tooManyAttempts('register-daily:'.$request->ip(), 20)) {
            return response()->json([
                'message' => __('Too many registration attempts today. Please try again tomorrow.'),
            ], 429);
        }
        RateLimiter::hit('register-daily:'.$request->ip(), 86400);

        $package = SaPackage::findOrFail($validated['package_id']);

        // The response for an existing email/username is identical to a
        // real signup — provisioning nothing and mailing a notice to the
        // address's real owner keeps "is this email registered?" unanswers.
        if (User::where('email', $email)->exists()
            || (! empty($validated['username']) && User::where('username', $validated['username'])->exists())) {
            if (! RateLimiter::tooManyAttempts('register-notice:'.$email, 3)) {
                RateLimiter::hit('register-notice:'.$email, 86400);
                SendEmail::dispatch(
                    $email,
                    __('Sign-in attempt notice — :app', ['app' => config('app.name')]),
                    __('Hi,')."\n\n"
                        .__('Someone just tried to register a new business with this email address.')."\n"
                        .__('If that was you, sign in instead — this address already has an account.')."\n"
                        .__("If it wasn't you, no action is needed; nothing was created.")."\n\n"
                        ."— ".__('The :app team', ['app' => config('app.name')])
                );
            }

            return response()->json([
                'message' => __('Business registered — check your inbox for the activation link (expires in 10 minutes).'),
                'activation_required' => true,
                'trial' => $package->trial_days,
            ], 201);
        }

        // The token is consumed only AFTER the cheap rejects — a 429 or
        // dup answer must not burn a legitimate user's proof-of-inbox
        // (pulled, not read, so a replay can't provision a second tenant).
        $tokenEmail = Cache::pull('reg-token:'.$validated['verification_token']);
        if (! is_string($tokenEmail) || ! hash_equals($tokenEmail, $email)) {
            return response()->json([
                'message' => __('Verify your email address first.'),
                'errors' => ['email' => [__('Please verify this email address — request a new code.')]],
            ], 422);
        }

        // The upload lands before the transaction — a rolled-back tenant
        // must not orphan the file; the catch blocks below delete it.
        $logoPath = $request->hasFile('logo')
            ? \App\Support\SecureUpload::image($request->file('logo'), 'logo', ['dir' => 'logos', 'field' => 'logo'])->storage_key
            : null;

        // Referral read happens before the atomic block so the closure
        // only carries the resolved model.
        $affiliate = empty($validated['referral_code']) ? null
            : SaAffiliate::where('code', $validated['referral_code'])->where('is_active', true)->first();

        try {
            [$company, $user] = DB::transaction(function () use ($validated, $request, $package, $affiliate, $email, $logoPath) {
            // FY start month → first day of that month this year, so the
            // existing date-typed column stays consistent; raw month also
            // kept in registration_data for exact round-trip.
            $fyStart = isset($validated['fy_start_month'])
                ? now()->startOfYear()->month((int) $validated['fy_start_month'])->startOfMonth()->toDateString()
                : null;

            $company = Company::create([
                'name' => $validated['company_name'],
                'email' => $email,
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

            if ($logoPath) {
                $company->update(['logo_path' => $logoPath]);
                // The logo stored pre-tx with no tenant — bind it now so
                // quota + ledger attribute it here (a rollback leaves the
                // row unattributed for the catch's release() to reap).
                \App\Support\StorageUsage::assignCompany('local', $logoPath, $company->id);
            }

            // Head-office branch — the address from step 1 becomes the
            // primary business location so the tenant isn't branch-less.
            Branch::create([
                'company_id' => $company->id,
                'name' => $validated['company_name'].' — Head Office',
                'code' => 'HO',
                'email' => $email,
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
                'email' => $email,
                'password' => $validated['password'],
                'role' => 'admin', // tenant admin — scoped to this company only
                'status' => 'active',
            ]);

            // SEC-004 — the OTP proved the inbox exists (stops fake
            // tenants being provisioned), but the account is NOT active:
            // the owner must click the emailed activation link (10-minute
            // signed URL) before login is possible.
            $user->forceFill([
                'email_verified_at' => null,
                'email_verification_required' => true,
            ])->save();

            $company->users()->attach($user->id);

            // Forensic trail for the provisioning event itself — the
            // only record tying this tenant to a source IP/agent.
            AuditLog::create([
                'company_id' => $company->id,
                'user_id' => $user->id,
                'module' => 'auth',
                'action' => 'tenant_registered',
                'subject_type' => 'Company',
                'subject_id' => $company->id,
                'subject_name' => $company->name,
                'description' => "Tenant \"{$company->name}\" self-registered (owner {$user->email})",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);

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

            // Atomic with the tenant: under module gating a company with
            // NO subscription is unrestricted-forever, so a subscription
            // write that could fail post-commit would orphan a plan-less
            // tenant with full access. Same for the referral row — a
            // failed insert must roll the whole tenant back, not leave
            // the company provisioned without its affiliate link.
            $this->service->startTrial($company, $package);

            if ($affiliate) {
                // Self-referral is never commissionable — skipped silently
                // so the response stays identical: the affiliate can't be
                // the new owner (same email can't provision anyway, but
                // collation-independent comparison costs nothing), and a
                // code submitted while signed in as the affiliate is
                // circular no matter what owner address is used.
                $self = $affiliate->user_id === $user->id
                    || $affiliate->user_id === $request->user()?->id
                    || strtolower((string) $affiliate->user?->email) === $email;

                if (! $self) {
                    SaReferral::firstOrCreate([
                        'affiliate_id' => $affiliate->id,
                        'company_id' => $company->id,
                    ]);
                }
            }

            return [$company, $user];
        });
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            // TOCTOU guard: the exists() check above races a concurrent
            // registration on the same email/username — the DB unique
            // indexes (users_username_unique, users_email_unique) are the
            // real arbiter. The loser gets the SAME non-enumerating 201
            // as the pre-check dup path: nothing was provisioned, the
            // concurrent request owns the account, and the response
            // reveals nothing about which key collided.
            if ($logoPath) {
                \App\Support\StorageUsage::release('local', $logoPath);
            }

            return response()->json([
                'message' => __('Business registered — check your inbox for the activation link (expires in 10 minutes).'),
                'activation_required' => true,
                'trial' => $package->trial_days,
            ], 201);
        } catch (\Throwable $e) {
            if ($logoPath) {
                \App\Support\StorageUsage::release('local', $logoPath);
            }

            throw $e;
        }

        // No session — the account stays unusable until the activation
        // link is clicked (login 403s `email_unverified` meanwhile).
        EmailVerificationController::sendLink($user);

        SendEmail::dispatch(
            $user->email,
            __('Welcome to :app', ['app' => config('app.name')]),
            __('Hi :name,', ['name' => $user->name])."\n\n"
                .__('Your business ":company" is ready.', ['company' => $company->name])."\n\n"
                .__('Sign in: :url', ['url' => url('/login')])."\n"
                .__('Login email: :email', ['email' => $user->email])."\n\n"
                .($package ? __('Plan: :name:trial', ['name' => $package->name, 'trial' => $package->trial_days ? __(' (:days-day free trial)', ['days' => $package->trial_days]) : ''])."\n\n" : '')
                ."— ".__('The :app team', ['app' => config('app.name')])
        );

        return response()->json([
            'message' => __('Business registered — check your inbox for the activation link (expires in 10 minutes).'),
            'activation_required' => true,
            'trial' => $package->trial_days,
        ], 201);
    }
}
