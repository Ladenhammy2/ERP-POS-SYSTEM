<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;

/**
 * Create-endpoint idempotency keyed on a client-minted request id.
 *
 * Forms generate one UUID per instance and send it as client_request_id.
 * Every creating table carries a UNIQUE (company_id, client_request_id)
 * index, so the database — not application state — guarantees that a
 * double-click, network retry or replayed POST produces exactly one row.
 *
 * Usage inside a controller store():
 *
 *   if ($existing = Idempotent::existing(Sale::class, $request)) {
 *       return $this->replayResponse($existing);
 *   }
 *   ...
 *   $sale = Idempotent::run($request, Sale::class, fn () => DB::transaction(...));
 *
 * run() handles the true concurrent race: both requests miss the lookup,
 * both reach the insert, the loser blocks on the uncommitted unique entry
 * and gets a duplicate-key error once the winner commits — run() catches
 * that and returns the winner's row so the caller responds identically.
 *
 * The key is validated with a strict pattern so it can never be abused as
 * a free-text column; absent keys (NULL) are never deduplicated.
 */
final class Idempotent
{
    public const FIELD = 'client_request_id';

    /** Validation rule for the request field. */
    public static function rule(): array
    {
        return ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'];
    }

    /** Normalized key from the request, or null when absent. */
    public static function key(Request $request): ?string
    {
        $key = $request->input(self::FIELD);

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Row already created for this key in the current company, if any.
     * Includes soft-deleted rows — a replay of a request whose result was
     * since trashed must still not create a second document.
     *
     * @template T of Model
     * @param  class-string<T>  $model
     * @return T|null
     */
    public static function existing(string $model, Request $request, array $where = []): ?Model
    {
        $key = self::key($request);
        $companyId = BranchScope::companyId();

        if ($key === null || $companyId === null) {
            return null;
        }

        return self::query($model)
            ->where('company_id', $companyId)
            ->where(self::FIELD, $key)
            ->where($where)
            ->first();
    }

    /**
     * Execute the creating closure; on a duplicate-key race return the row
     * the competing request created instead of surfacing a 500.
     *
     * @template T of Model
     * @param  class-string<T>  $model
     * @param  callable(): T  $create
     * @return T
     */
    public static function run(Request $request, string $model, callable $create, array $where = []): Model
    {
        try {
            return $create();
        } catch (QueryException $e) {
            if (! self::isDuplicateKey($e)) {
                throw $e;
            }

            $existing = self::existing($model, $request, $where);
            if ($existing) {
                return $existing;
            }

            throw $e;
        }
    }

    /** Attribute to merge into the creating model's data. */
    public static function attribute(Request $request): array
    {
        return [self::FIELD => self::key($request)];
    }

    /** Company + soft-delete scopes removed: the key is matched explicitly. */
    private static function query(string $model)
    {
        return $model::query()->withoutGlobalScopes();
    }

    /**
     * SQLSTATE 23000 covers every integrity violation (FKs included) — only
     * treat a unique-index collision on OUR column as a replay.
     */
    private static function isDuplicateKey(QueryException $e): bool
    {
        // MySQL names the index ("…_client_request_unique"); SQLite names the
        // columns ("…client_request_id") — both contain this stem.
        $message = $e->getMessage();

        return str_contains($message, 'client_request')
            && (str_contains($message, 'Duplicate entry') || str_contains($message, 'UNIQUE constraint failed'));
    }
}
