<?php

namespace Modules\Superadmin\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Modules\Superadmin\Jobs\SendEmail;
use Modules\Superadmin\Models\SaSetting;

/**
 * Public landing-page contact endpoint — no auth, no tenant context.
 * scope-exempt: platform mailer — the recipient is the configured
 * support address, never tenant data.
 *
 * Abuse controls: per-IP throttle (route-level `contact.` limiter) and
 * a `website` honeypot — bots that fill the hidden field get a fake
 * success so they move on instead of retrying with a different shape.
 */
class ContactController extends Controller
{
    /** Support details shown beside the form — public by definition. */
    public function info(): JsonResponse
    {
        return response()->json([
            'support_email' => SaSetting::get('support_email'),
            'support_phone' => SaSetting::get('support_phone'),
        ]);
    }

    public function send(Request $request): JsonResponse
    {
        // Honeypot: invisible to humans, irresistible to form-fillers.
        if ($request->filled('website')) {
            return response()->json(['message' => __('Your message has been sent.')]);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:190'],
            'phone' => ['nullable', 'string', 'max:30'],
            'subject' => ['nullable', 'string', 'max:150'],
            'message' => ['required', 'string', 'max:3000'],
        ]);

        $recipient = SaSetting::get('support_email') ?: config('mail.from.address');
        if (!$recipient) {
            return response()->json(['message' => __('The contact form is not configured yet.')], 503);
        }

        $subject = __('Website inquiry') . (!empty($validated['subject']) ? ': ' . $validated['subject'] : '') . ' — ' . $validated['name'];

        $body = __('New message from the landing page')."\n"
            . "----------------------------------------\n"
            . __('Name:')."  {$validated['name']}\n"
            . __('Email:')." {$validated['email']}\n"
            . __('Phone:')." " . ($validated['phone'] ?? '—') . "\n"
            . "----------------------------------------\n\n"
            . $validated['message'] . "\n";

        SendEmail::dispatch($recipient, $subject, $body);

        return response()->json(['message' => __('Your message has been sent — we will get back to you shortly.')]);
    }
}
