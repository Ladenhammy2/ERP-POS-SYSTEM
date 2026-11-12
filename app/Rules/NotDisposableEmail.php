<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects throwaway/disposable mailbox domains. The OTP still proves
 * inbox ownership for real providers — this strips the "real inbox,
 * throwaway owner" loophole. Matches the exact domain or any subdomain
 * of a listed provider.
 */
class NotDisposableEmail implements ValidationRule
{
    private const DOMAINS = [
        'mailinator.com', 'tempmail.com', 'temp-mail.org', 'temp-mail.io',
        '10minutemail.com', '10minutemail.net', 'guerrillamail.com',
        'guerrillamail.net', 'guerrillamail.org', 'guerrillamail.info',
        'sharklasers.com', 'grr.la', 'yopmail.com', 'yopmail.fr',
        'throwawaymail.com', 'fakemail.net', 'fakeinbox.com',
        'maildrop.cc', 'getnada.com', 'tempmailaddress.com',
        'dispostable.com', 'spam4.me', 'trashmail.com', 'trashmail.net',
        'trashmail.org', 'trashmail.at', 'mailnesia.com', 'mintemail.com',
        'mytemp.email', 'tempail.com', 'moakt.com', 'emailondeck.com',
        'mailcatch.com', 'tempinbox.com', 'burnermail.io',
        'inboxkitten.com', 'tempmailo.com', 'mailsac.com',
        'harakirimail.com', 'mailhazard.com', 'mailtothis.com',
        'deadaddress.com', 'emailtemporanea.com', 'jetable.org',
        'spamgourmet.com', 'mailpoof.com', 'mailsac.org',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! str_contains($value, '@')) {
            return; // format errors belong to the `email` rule
        }

        $domain = strtolower(substr(strrchr($value, '@'), 1));

        foreach (self::DOMAINS as $blocked) {
            if ($domain === $blocked || str_ends_with($domain, '.'.$blocked)) {
                $fail('Please use a real email address — temporary or disposable addresses are not accepted.');

                return;
            }
        }
    }
}
