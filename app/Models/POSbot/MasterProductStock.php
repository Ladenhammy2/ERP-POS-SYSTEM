<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use App\Models\BelongsToCompany;
use App\Models\POSbot\Product;

class MasterProductStock extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'master_product_stocks';

    protected $fillable = [
        'company_id',
        'branch_id',
        'branch_key',
        'product_id',
        'quantity',
        'reserved_quantity',
        'available_quantity',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'reserved_quantity' => 'decimal:4',
        'available_quantity' => 'decimal:4',
    ];

    /**
     * Keep branch_key in sync with branch_id so the unique index works
     * for NULL branch_id (company-level stock). branch_key = COALESCE(branch_id, 0).
     */
    protected static function booted(): void
    {
        static::saving(function (self $stock) {
            $stock->branch_key = $stock->branch_id ?? 0;
        });
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public static function getOrCreateForProduct(int $productId, ?int $branchId = null): self
    {
        $branchId = $branchId ?? session('current_branch_id');
        $companyId = session('current_company_id');

        return self::firstOrCreateResolvingRace(
            [
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'product_id' => $productId,
            ],
            [
                'quantity' => 0,
                'reserved_quantity' => 0,
                'available_quantity' => 0,
            ]
        );
    }

    /**
     * Get or create master stock explicitly at company level (branch_id = NULL).
     * Use this when the location is the company itself, not a branch.
     */
    public static function getOrCreateForCompanyLevel(int $productId, int $companyId): self
    {
        return self::firstOrCreateResolvingRace(
            [
                'company_id' => $companyId,
                'branch_id' => null,
                'product_id' => $productId,
            ],
            [
                'quantity' => 0,
                'reserved_quantity' => 0,
                'available_quantity' => 0,
            ]
        );
    }

    /**
     * Resolve master stock for a location: 0 = company-level (null branch), >0 = branch.
     */
    public static function getOrCreateForLocation(int $productId, int $locationId, int $companyId): self
    {
        if ($locationId === 0) {
            return self::getOrCreateForCompanyLevel($productId, $companyId);
        }
        return self::firstOrCreateResolvingRace(
            [
                'company_id' => $companyId,
                'branch_id' => $locationId,
                'product_id' => $productId,
            ],
            [
                'quantity' => 0,
                'reserved_quantity' => 0,
                'available_quantity' => 0,
            ]
        );
    }

    /**
     * firstOrCreate races when two requests create the same stock row —
     * the unique index makes the loser throw a QueryException. Catch it
     * and re-read: the row now exists.
     */
    private static function firstOrCreateResolvingRace(array $attributes, array $values): self
    {
        try {
            return self::withoutGlobalScope('branch')->firstOrCreate($attributes, $values);
        } catch (QueryException $e) {
            $existing = self::withoutGlobalScope('branch')->where($attributes)->first();
            if ($existing) {
                return $existing;
            }
            throw $e;
        }
    }

    /**
     * Atomic increment — a single UPDATE computes the new value under the
     * row lock, so concurrent stock movements can't lose each other's adds.
     */
    public function addQuantity(float $qty): self
    {
        DB::table($this->getTable())->where('id', $this->id)->update([
            'quantity' => DB::raw('quantity + '.(float) $qty),
            'updated_at' => now(),
        ]);
        DB::table($this->getTable())->where('id', $this->id)->update([
            'available_quantity' => DB::raw('quantity - reserved_quantity'),
        ]);

        return $this->refresh();
    }

    /**
     * Atomic decrement clamped at zero — same never-negative semantics as
     * before. Sale paths use subtractQuantityIfAvailable() instead so an
     * empty shelf rejects the sale rather than silently clamping.
     */
    public function subtractQuantity(float $qty): self
    {
        $decrement = (float) $qty;
        DB::table($this->getTable())->where('id', $this->id)->update([
            // CASE — not MAX()/GREATEST() — so it works on MySQL and SQLite.
            'quantity' => DB::raw("CASE WHEN quantity - {$decrement} < 0 THEN 0 ELSE quantity - {$decrement} END"),
            'updated_at' => now(),
        ]);
        DB::table($this->getTable())->where('id', $this->id)->update([
            'available_quantity' => DB::raw('quantity - reserved_quantity'),
        ]);

        return $this->refresh();
    }

    /**
     * Atomic guarded decrement — the WHERE clause is re-evaluated by MySQL
     * while the row lock is held, so when two checkouts race for the last
     * unit the second one gets 0 rows affected instead of overselling.
     *
     * On success the model is refreshed: `quantity`/`available_quantity`
     * then reflect the post-deduction values.
     */
    public function subtractQuantityIfAvailable(float $qty): bool
    {
        $affected = DB::table($this->getTable())
            ->where('id', $this->id)
            ->where('quantity', '>=', $qty)
            ->update([
                'quantity' => DB::raw('quantity - '.(float) $qty),
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            return false;
        }

        DB::table($this->getTable())->where('id', $this->id)->update([
            'available_quantity' => DB::raw('quantity - reserved_quantity'),
        ]);

        $this->refresh();

        return true;
    }

    /**
     * Unguarded decrement — may take quantity (and therefore
     * available_quantity) negative. Used ONLY by the offline-sync path: a
     * sale physically completed while offline must still post its stock
     * truth on replay, and the negative remainder is surfaced as an
     * oversell warning. Normal sale paths must keep using
     * subtractQuantityIfAvailable() so an empty shelf rejects the sale.
     */
    public function subtractQuantityUnchecked(float $qty): void
    {
        DB::table($this->getTable())->where('id', $this->id)->update([
            'quantity' => DB::raw('quantity - '.(float) $qty),
            'updated_at' => now(),
        ]);
        DB::table($this->getTable())->where('id', $this->id)->update([
            'available_quantity' => DB::raw('quantity - reserved_quantity'),
        ]);

        $this->refresh();
    }

    /**
     * Atomic stock reservation — one guarded UPDATE checks `available >= qty`
     * under the row lock, so two concurrent allocations can't both win the
     * last unit. Returns false when not enough unreserved stock is free.
     *
     * Used by the Repair module: parts marked `allocated` hold stock so a
     * POS sale can't sell the unit a technician already fitted.
     */
    public function reserve(float $qty): bool
    {
        $affected = DB::table($this->getTable())
            ->where('id', $this->id)
            ->where('available_quantity', '>=', $qty)
            ->update([
                'reserved_quantity' => DB::raw('reserved_quantity + '.(float) $qty),
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            return false;
        }

        DB::table($this->getTable())->where('id', $this->id)->update([
            'available_quantity' => DB::raw('quantity - reserved_quantity'),
        ]);

        $this->refresh();

        return true;
    }

    /**
     * Release a reservation, clamped at zero (a double-release must never
     * push `reserved_quantity` negative — the clamp absorbs retry races).
     */
    public function releaseReservation(float $qty): self
    {
        $release = (float) $qty;
        DB::table($this->getTable())->where('id', $this->id)->update([
            'reserved_quantity' => DB::raw("CASE WHEN reserved_quantity - {$release} < 0 THEN 0 ELSE reserved_quantity - {$release} END"),
            'updated_at' => now(),
        ]);
        DB::table($this->getTable())->where('id', $this->id)->update([
            'available_quantity' => DB::raw('quantity - reserved_quantity'),
        ]);

        return $this->refresh();
    }
}
