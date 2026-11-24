<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\HRMbot\AuditLog;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Modules\Superadmin\Jobs\SendEmail;
use Modules\Superadmin\Models\SaCompanyMeta;
use Modules\Superadmin\Models\SaSubscription;

/**
 * Email confirmation for self-registered tenant owners (SEC-004).
 *
 * Two-hop activation so mail-scanner prefetches can't activate accounts:
 * the emailed GET link (signed, sha1(email)-pinned) NEVER mutates — it
 * hands the SPA a second signed URL for a POST-only confirm endpoint.
 * Safe Link / Gmail prefetchers fetch GETs; they cannot produce the
 * POST + CSRF token the confirm hop needs, so only a human clicking the
 * button activates the account. The confirm URL inherits the emailed
 * link's `expires` value, so the 10-minute window covers both hops.
 */
class EmailVerificationController extends Controller
{
    public function verify(Request $request, User $user, string $hash)
    {
        // Signature check ran in the `signed` middleware; the hash pins
        // the link to the address it was mailed to.
        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return redirect('/?verify_error=1');
        }

        if ($user->hasVerifiedEmail()) {
            return redirect('/?verified=1');
        }

        $expires = $request->query('expires');
        $expiry = $expires
            ? \Illuminate\Support\Carbon::createFromTimestamp((int) $expires)
            : now()->addMinutes(10);

        $confirmUrl = URL::temporarySignedRoute(
            'sa.verify-email-confirm',
            $expiry,
            ['user' => $user->id, 'hash' => $hash]
        );

        return redirect('/?activate_url='.urlencode($confirmUrl));
    }

    /** The real activation — POST-only, scanner-unreachable. */
    public function confirm(Request $request, User $user, string $hash): JsonResponse
    {
        if (! hash_equals(sha1($user->getEmailForVerification()), $hash)) {
            return response()->json(['message' => __('That activation link is invalid.')], 403);
        }

        if (! $user->hasVerifiedEmail()) {
            $user->forceFill([
                'email_verified_at' => now(),
                'email_verification_required' => false,
            ])->save();

            // The trial clock starts at activation, not registration —
            // trial days are meaningless while the owner can't sign in.
            // Only a single-user self-registered tenant rebases (meta
            // pins the owner; >1 member means an admin-built company
            // whose running trial other users may already rely on).
            // ends_at=null keeps this to never-paid trial rows — an
            // expired PAID sub can never resurrect itself this way.
            $company = $user->accessibleCompanies()->first();
            $meta = $company
                ? SaCompanyMeta::where('company_id', $company->id)->first()
                : null;
            if ($meta?->owner_user_id === $user->id && $company->users()->count() === 1) {
                $sub = SaSubscription::where('company_id', $company->id)->latest('id')->first();
                if ($sub && $sub->ends_at === null
                    && in_array($sub->status, [SaSubscription::STATUS_TRIAL, SaSubscription::STATUS_EXPIRED], true)) {
                    $sub->update([
                        'status' => SaSubscription::STATUS_TRIAL,
                        'starts_at' => now(),
                        'trial_ends_at' => now()->addDays($sub->package?->trial_days ?? 0),
                    ]);
                }
            }

            AuditLog::create([
                'company_id' => $user->accessibleCompanies()->first()?->id,
                'user_id' => $user->id,
                'module' => 'auth',
                'action' => 'email_verified',
                'subject_type' => 'User',
                'subject_id' => $user->id,
                'subject_name' => $user->name,
                'description' => "Email verified for \"{$user->name}\"",
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        }

        return response()->json(['message' => __('Account activated — you can now sign in.')]);
    }

    /** Resend the link — own account only, tightly throttled. */
    public function resend(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user->email_verification_required || $user->hasVerifiedEmail()) {
            return response()->json(['message' => __('Email already verified.')]);
        }

        if (RateLimiter::tooManyAttempts('email-verify-resend:'.$user->id, 3)) {
            return response()->json([
                'message' => __('Please wait before requesting another verification email.'),
            ], 429);
        }
        RateLimiter::hit('email-verify-resend:'.$user->id, 3600);

        self::sendLink($user);

        return response()->json(['message' => __('Verification email sent.')]);
    }

    /**
     * Public resend — for owners blocked at login (unverified users get
     * no session, so the authenticated resend is unreachable for them).
     * Always answers the same message; no account enumeration.
     */
    public function resendPublic(Request $request): JsonResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        $user = User::where('email', $request->input('email'))->first();

        // Shares the per-user limiter with the authenticated resend —
        // an attacker can't bypass the 3/hour cap by switching endpoints.
        if ($user?->email_verification_required && $user->email_verified_at === null
            && ! RateLimiter::tooManyAttempts('email-verify-resend:'.$user->id, 3)) {
            RateLimiter::hit('email-verify-resend:'.$user->id, 3600);
            self::sendLink($user);
        }

        return response()->json(['message' => __('If that account exists and needs verification, a new link is on its way.')]);
    }

    /** Mint the signed link and queue the mail — shared by register + resend. */
    public static function sendLink(User $user): void
    {
        $url = URL::temporarySignedRoute(
            'sa.verify-email',
            now()->addMinutes(10),
            ['user' => $user->id, 'hash' => sha1($user->getEmailForVerification())]
        );

        $appName = config('app.name');
        $appNameHtml = e($appName);
        $name = e($user->name);
        $link = e($url);
        $hiLine = e(__('Hi :name,', ['name' => $user->name]));
        $activateIntro = e(__('Click below to activate your business account. You will not be able to sign in until it is activated:'));
        $activateLabel = e(__('Activate Account'));
        $linkExpiry = e(__('This link expires in 10 minutes. If it lapses, request a new one from the sign-in page. If you did not sign up, you can ignore this message.'));
        $teamLine = '&mdash; '.e(__('The :app team', ['app' => $appName]));
        // Branded HTML — the link only ever appears behind the "Verify
        // Email" button, never as a raw URL in the message body.
        $html = <<<HTML
        <!DOCTYPE html>
        <html><body style="margin:0;padding:24px;background:#f4f6f8;font-family:Arial,Helvetica,sans-serif;">
          <div style="max-width:480px;margin:0 auto;background:#ffffff;border:1px solid #e5e7eb;border-radius:12px;padding:32px;">
            <p style="margin:0 0 20px;font-size:18px;font-weight:bold;color:#1f2937;">{$appNameHtml}</p>
            <p style="margin:0 0 12px;color:#374151;">{$hiLine}</p>
            <p style="margin:0 0 24px;color:#374151;">{$activateIntro}</p>
            <p style="margin:0 0 24px;text-align:center;">
              <a href="{$link}" style="display:inline-block;background:#facc15;color:#1f2937;font-weight:bold;font-size:15px;padding:13px 36px;border-radius:8px;text-decoration:none;">{$activateLabel}</a>
            </p>
            <p style="margin:0 0 8px;color:#6b7280;font-size:13px;">{$linkExpiry}</p>
            <p style="margin:0;color:#6b7280;font-size:13px;">{$teamLine}</p>
          </div>
        </body></html>
        HTML;

        SendEmail::dispatch(
            $user->email,
            __('Activate your account — :app', ['app' => $appName]),
            __('Hi :name,', ['name' => $user->name])."\n\n".__('Activate your business account: :url', ['url' => $url])."\n\n".__('This link expires in 10 minutes. If it lapses, request a new one from the sign-in page.')."\n\n— ".__('The :app team', ['app' => $appName]),
            $html
        );
    }
}
