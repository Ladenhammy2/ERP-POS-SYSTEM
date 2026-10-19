<?php

namespace App\Services;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Server-side HTML sanitizer for user-authored rich text (TipTap output).
 *
 * Whitelists only the formatting elements the shared RichTextEditor can
 * produce, plus safe links. Strips scripts, event handlers, iframes,
 * objects, embeds, and restricts inline styles to text-align and link
 * protocols to http/https/mailto.
 */
class HtmlSanitizer
{
    private static ?HTMLPurifier $purifier = null;

    public static function clean(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        // HTMLPurifier emits a harmless E_USER_WARNING while building its
        // element/attribute definition; Laravel's handler would escalate it.
        set_error_handler(static fn (int $severity): bool => $severity === E_USER_WARNING);
        try {
            $clean = static::purifier()->purify($html);
        } finally {
            restore_error_handler();
        }

        return trim($clean) === '' ? null : $clean;
    }

    private static function purifier(): HTMLPurifier
    {
        if (static::$purifier === null) {
            $config = HTMLPurifier_Config::createDefault();
            $config->set('HTML.Allowed', 'p,br,strong,b,em,i,u,s,strike,ul,ol,li,blockquote,hr,h1,h2,h3,h4,a[href|target|title]');
            $config->set('HTML.AllowedAttributes', '*.style,a.href,a.target,a.title');
            $config->set('CSS.AllowedProperties', 'text-align');
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            $config->set('HTML.TargetNoreferrer', true);
            $config->set('HTML.TargetNoopener', true);
            $config->set('URI.AllowedSchemes', [
                'http' => true,
                'https' => true,
                'mailto' => true,
            ]);
            $config->set('AutoFormat.RemoveEmpty', true);
            $config->set('Cache.DefinitionImpl', null);

            static::$purifier = new HTMLPurifier($config);
        }

        return static::$purifier;
    }
}
