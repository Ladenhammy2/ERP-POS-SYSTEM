<?php

namespace Modules\Notifications\Support;

/**
 * NTF-03 — one secret-scrubber for gateway error text.
 *
 * Gateway error bodies echo request params; whatever survives lands in
 * ntf_logs.error_message, which the delivery-log UI renders. The old
 * pattern required a bare `=`/`:`/space after the keyword, so JSON-
 * shaped replies (`{"token":"sk-…"}`, `"password" : "…"`) leaked
 * verbatim — the quote after the keyword broke the separator match.
 *
 * Three call sites now delegate here: DispatchService::scrubError,
 * SmsChannel::excerpt, WhatsAppChannel::excerpt.
 */
class ErrorScrubber
{
    private const PATTERN =
        '/(bearer|token|api[-_]?key|key|password|passwd|secret|authorization|credential|signature|sig|hmac|private)'
        .'["\'\s]*[:=]\s*["\']?[^\s"\',;}]+/i';

    /** Scrub credential-shaped fragments and bound the result. */
    public static function clean(?string $text, int $max = 500): string
    {
        return mb_substr(
            (string) preg_replace(self::PATTERN, '$1=***', (string) $text),
            0,
            $max
        );
    }
}
