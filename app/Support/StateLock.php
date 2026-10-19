<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Race-safe status transitions.
 *
 * Every "complete / dispatch / convert / cancel" endpoint checks the
 * document's status before its transaction and mutates inside it — two
 * concurrent requests both pass the check and both apply the side effects
 * (stock deducted twice, journal posted twice). Calling assert() as the
 * FIRST statement inside the transaction closes that window: the row is
 * re-read under SELECT … FOR UPDATE, so the second request blocks until
 * the first commits, then sees the new status and is rejected with the
 * same 422 the pre-check would have produced.
 *
 * Must be called inside DB::transaction() — the lock lives for the
 * transaction and the 422 rolls it back.
 */
final class StateLock
{
    /**
     * @param  string|string[]|null  $expected  status value(s) the row must still hold; null = any (lock + refresh only)
     * @return Model the same instance, attributes refreshed from the locked row
     */
    public static function assert(Model $model, string|array|null $expected, string $message, string $column = 'status'): Model
    {
        $fresh = $model->newQueryWithoutScopes()
            ->whereKey($model->getKey())
            ->lockForUpdate()
            ->first();

        if (! $fresh || ($expected !== null && ! in_array($fresh->{$column}, (array) $expected, true))) {
            throw new HttpResponseException(response()->json(['message' => $message], 422));
        }

        // Later code in the transaction works from the locked snapshot, not
        // the (possibly stale) pre-check read.
        $model->setRawAttributes($fresh->getAttributes(), true);

        return $model;
    }
}
