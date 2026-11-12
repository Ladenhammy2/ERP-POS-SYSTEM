<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\POSbot\Product;

class ProductBatch extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'product_batches';

    protected $fillable = [
        'company_id',
        'branch_id',
        'product_id',
        'batch_number',
        'mfg_date',
        'expiry_date',
        'initial_quantity',
        'current_quantity',
        'unit_cost',
    ];

    protected $casts = [
        'mfg_date' => 'date:Y-m-d',
        'expiry_date' => 'date:Y-m-d',
        'initial_quantity' => 'decimal:4',
        'current_quantity' => 'decimal:4',
        'unit_cost' => 'decimal:4',
    ];

    /**
     * Derived lifecycle status — a batch's truth lives in its quantity
     * and expiry date, so status is computed, never stored (a stored copy
     * would drift as expiry passes). DEPLETED when empty, EXPIRED when
     * holding stock past its date, otherwise ACTIVE.
     */
    public function getStatusAttribute(): string
    {
        if ((float) $this->current_quantity <= 0) {
            return 'DEPLETED';
        }

        if (\App\Support\BatchExpiryPolicy::isExpired($this)) {
            return 'EXPIRED';
        }

        return 'ACTIVE';
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Atomic increment — a single UPDATE computes the new value under the
     * row lock, so concurrent movements can't lose each other's adds.
     */
    public function addQuantity(float $qty): self
    {
        DB::table($this->getTable())->where('id', $this->id)->update([
            'current_quantity' => DB::raw('current_quantity + '.(float) $qty),
            'updated_at' => now(),
        ]);

        return $this->refresh();
    }

    /**
     * Atomic guarded decrement — the WHERE clause is re-evaluated while the
     * row lock is held, so when two checkouts race for the last unit in a
     * batch the second one gets 0 rows affected instead of overselling.
     *
     * On success the model is refreshed with post-deduction values.
     */
    public function subtractQuantityIfAvailable(float $qty): bool
    {
        $affected = DB::table($this->getTable())
            ->where('id', $this->id)
            ->where('current_quantity', '>=', $qty)
            ->update([
                'current_quantity' => DB::raw('current_quantity - '.(float) $qty),
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            return false;
        }

        $this->refresh();

        return true;
    }

    /**
     * Unguarded decrement — may take the balance negative. Used ONLY by the
     * offline-sync path: a sale physically completed while offline must
     * still post its stock truth on replay (goods left the shelf), and the
     * negative remainder is surfaced as an oversell warning for review.
     * Never call from normal sale paths — they must reject empty stock.
     */
    public function subtractQuantityUnchecked(float $qty): void
    {
        DB::table($this->getTable())->where('id', $this->id)->update([
            'current_quantity' => DB::raw('current_quantity - '.(float) $qty),
            'updated_at' => now(),
        ]);

        $this->refresh();
    }
}
