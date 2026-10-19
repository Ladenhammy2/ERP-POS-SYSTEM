<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Shared resolution for the `per_page` table parameter. Every server-driven
 * grid sends `per_page` explicitly; this keeps the cap policy in one place.
 *
 * - Numeric values are clamped to [1, $max].
 * - The string 'all' (case-insensitive) returns ALL_PER_PAGE, which paginators
 *   treat as "return everything on one page".
 */
final class TableParams
{
    public const ALL_PER_PAGE = PHP_INT_MAX;
    public const DEFAULT_MAX = 1000;

    public static function perPage(Request $request, int $default = 25, int $max = self::DEFAULT_MAX): int
    {
        $raw = $request->input('per_page', $default);
        if ($raw === null) {
            $raw = $request->get('per_page', $default);
        }

        if (is_string($raw) && strtolower(trim($raw)) === 'all') {
            return self::ALL_PER_PAGE;
        }

        return min(max((int) $raw, 1), $max);
    }
}
