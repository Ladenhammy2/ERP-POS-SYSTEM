<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

/**
 * Allowlisted server-side sorting for paginated index/details endpoints.
 * ?sort=<key>&dir=asc|desc — unknown keys fall back to the default so the
 * API can never be pointed at an arbitrary column.
 *
 * $sortable maps the public sort key to the DB column/expression:
 *   ['invoice_no' => 'sales.invoice_no', 'grand_total' => 'sales.grand_total']
 */
trait SortsTable
{
    protected function applySort($query, Request $request, array $sortable, string $defaultColumn = 'created_at', string $defaultDir = 'desc', ?string $tieBreaker = null): void
    {
        $key = (string) $request->input('sort', '');
        $dir = strtolower((string) $request->input('dir', $defaultDir)) === 'asc' ? 'asc' : 'desc';
        $pk = $tieBreaker ?: $query->getModel()->getQualifiedKeyName();

        if ($key !== '' && isset($sortable[$key])) {
            $column = $sortable[$key];
            if ($column instanceof \Closure) {
                $column($query, $dir);
            } else {
                $query->orderBy($column, $dir);
            }

            // Deterministic tiebreaker so pagination is stable
            if ($column !== $pk) {
                $query->orderBy($pk);
            }
            return;
        }

        $query->orderBy($defaultColumn, in_array(strtolower($defaultDir), ['asc', 'desc'], true) ? $defaultDir : 'desc');

        if ($defaultColumn !== $pk) {
            $query->orderBy($pk);
        }
    }
}
