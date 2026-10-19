<?php

namespace Modules\Notifications\Support;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Sanitizes user-editable HTML before it is stored in a notification body
 * or template. Template/manager-entered markup is allowed within a fixed
 * allowlist; scripts, event-handler attributes, dangerous URL schemes and
 * active content never survive — the delivery log viewer renders email
 * bodies as HTML, so anything stored here is a stored-XSS candidate.
 */
class MessageSanitizer
{
    private static ?HTMLPurifier $purifier = null;

    public static function clean(?string $html): string
    {
        if ($html === null || $html === '') {
            return '';
        }

        return static::purifier()->purify($html);
    }

    private static function purifier(): HTMLPurifier
    {
        if (static::$purifier === null) {
            $config = HTMLPurifier_Config::createDefault();
            $config->set('HTML.Allowed',
                'p,br,strong,b,em,i,u,s,ul,ol,li,blockquote,'
                .'table,thead,tbody,tfoot,tr,td,th,caption,'
                .'a[href|title],span,div,h1,h2,h3,h4,h5,h6,hr,small'
            );
            $config->set('CSS.AllowedProperties',
                'text-align,padding,margin,border,font-weight,font-style,'
                .'text-decoration,color,background-color,width,font-size'
            );
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true]);
            $config->set('HTML.TargetBlank', true); // nofollow+noopener handled by purifier
            $config->set('Attr.EnableID', false);
            $config->set('AutoFormat.RemoveEmpty', true);
            $config->set('Cache.SerializerPath', storage_path('framework/cache'));

            static::$purifier = new HTMLPurifier($config);
        }

        return static::$purifier;
    }
}
