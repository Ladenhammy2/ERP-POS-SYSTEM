<?php

namespace App\Support;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Atomic document-number allocator backed by the `number_sequences` table.
 *
 * The previous "read max, add one" generators race under concurrency: two
 * terminals checking out in the same second compute the same number and the
 * second insert dies on the unique index with a 500. Here the counter row is
 * read and bumped under an InnoDB row lock — two allocators can never
 * receive the same number.
 *
 * On first use for a key the counter is seeded from the existing table so
 * numbering continues where the legacy generator left off. Allocated numbers
 * are never reused (gaps can occur on rollback) — the correct behavior for
 * financial document numbers.
 */
final class NumberSequence
{
    /**
     * Allocate the next number for $key. $seed runs only when no counter row
     * exists yet and must return the highest already-issued number (0 if none).
     *
     * The increment runs under SELECT ... FOR UPDATE on the counter row:
     * concurrent allocators serialize on the row lock and each sees the
     * other's committed value, so no two calls ever return the same number.
     * When the caller is already inside a transaction the lock is held until
     * that transaction commits — correct, and short either way.
     */
    public static function next(string $key, callable $seed): int
    {
        $id = static::sequenceId($key, $seed);

        return (int) DB::transaction(function () use ($id) {
            $current = (int) DB::table('number_sequences')
                ->where('id', $id)
                ->lockForUpdate()
                ->value('value');

            $next = $current + 1;
            DB::table('number_sequences')->where('id', $id)->update([
                'value' => $next,
                'updated_at' => now(),
            ]);

            return $next;
        });
    }

    /**
     * Allocate the next number for rows whose $column values look like
     * "{prefix}{number}". Seeds from the max numeric suffix already present
     * in $table. Extra $constraints narrow the seed query (e.g. per-company
     * codes).
     *
     * @param  array<string, mixed>  $constraints
     */
    public static function nextForColumn(
        string $key,
        string $table,
        string $column,
        string $prefix,
        array $constraints = []
    ): int {
        return static::next($key, static::seedForColumn($table, $column, $prefix, $constraints));
    }

    /**
     * Read the next number WITHOUT allocating it — for form previews so the
     * displayed number does not burn a sequence slot.
     */
    public static function peek(string $key, callable $seed): int
    {
        $value = DB::table('number_sequences')->where('name', $key)->value('value');
        return (int) ($value ?? $seed()) + 1;
    }

    /** peek() for "{prefix}{number}" columns. */
    public static function peekForColumn(
        string $key,
        string $table,
        string $column,
        string $prefix,
        array $constraints = []
    ): int {
        return static::peek($key, static::seedForColumn($table, $column, $prefix, $constraints));
    }

    /**
     * Seed callable for rows whose $column values look like "{prefix}{number}"
     * — returns the max numeric suffix already present in $table.
     *
     * @param  array<string, mixed>  $constraints
     */
    public static function seedForColumn(
        string $table,
        string $column,
        string $prefix,
        array $constraints = []
    ): callable {
        return function () use ($table, $column, $prefix, $constraints) {
            $query = DB::table($table)->where($column, 'like', $prefix.'%');

            foreach ($constraints as $field => $value) {
                $query->where($field, $value);
            }

            $max = $query->value(DB::raw(
                'MAX(CAST(SUBSTRING('.$column.', '.(strlen($prefix) + 1).') AS UNSIGNED))'
            ));

            return (int) ($max ?? 0);
        };
    }

    /**
     * Raise the column-based counter to at least $floor — used when callers
     * write numbers that bypass the allocator (e.g. explicit import codes).
     *
     * @param  array<string, mixed>  $constraints
     */
    public static function bumpForColumn(
        string $key,
        string $table,
        string $column,
        string $prefix,
        array $constraints,
        int $floor
    ): void {
        static::bump($key, $floor, static::seedForColumn($table, $column, $prefix, $constraints));
    }

    /**
     * Atomically reserve a block of $count consecutive numbers and return the
     * first one. Used by batch imports that need many codes in one pass.
     */
    public static function reserve(string $key, int $count, callable $seed): int
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('reserve() count must be >= 1');
        }

        $id = static::sequenceId($key, $seed);

        return (int) DB::transaction(function () use ($id, $count) {
            $current = (int) DB::table('number_sequences')
                ->where('id', $id)
                ->lockForUpdate()
                ->value('value');

            DB::table('number_sequences')->where('id', $id)->update([
                'value' => $current + $count,
                'updated_at' => now(),
            ]);

            return $current + 1;
        });
    }

    /**
     * Raise the counter to at least $floor (no-op if already ahead). Used to
     * skip over numbers that were written outside the allocator, e.g. codes
     * explicitly provided in an import file.
     */
    public static function bump(string $key, int $floor, callable $seed): void
    {
        $id = static::sequenceId($key, $seed);

        DB::table('number_sequences')
            ->where('id', $id)
            ->where('value', '<', $floor)
            ->update(['value' => $floor, 'updated_at' => now()]);
    }

    private static function sequenceId(string $key, callable $seed): int
    {
        $id = DB::table('number_sequences')->where('name', $key)->value('id');
        if ($id !== null) {
            return (int) $id;
        }

        try {
            return (int) DB::table('number_sequences')->insertGetId([
                'name' => $key,
                'value' => max(0, (int) $seed()),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (QueryException $e) {
            // Lost the create race — the winner's row is visible now.
            if (! static::isDuplicateKey($e)) {
                throw $e;
            }

            return (int) DB::table('number_sequences')->where('name', $key)->value('id');
        }
    }

    private static function isDuplicateKey(QueryException $e): bool
    {
        return $e->getCode() === '23000' || str_contains($e->getMessage(), 'Duplicate entry');
    }
}
