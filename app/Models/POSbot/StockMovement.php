<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\BelongsToCompany;
use App\Models\Branch;
use App\Models\User;

class StockMovement extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'stock_movements';

    protected $fillable = [
        'company_id',
        'branch_id',
        'product_id',
        'batch_id',
        'movement_type',
        'reference_no',
        'reference_type',
        'party_name',
        'original_qty',
        'quantity_delta',
        'new_qty',
        'unit_cost',
        'user_id',
        'user_name',
        'notes',
    ];

    protected $casts = [
        'original_qty' => 'decimal:4',
        'quantity_delta' => 'decimal:4',
        'new_qty' => 'decimal:4',
        'unit_cost' => 'decimal:4',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function batch(): BelongsTo
    {
        return $this->belongsTo(ProductBatch::class, 'batch_id');
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeForProduct($query, int $productId)
    {
        return $query->where('product_id', $productId);
    }

    public function scopeForBranch($query, $branchId)
    {
        return $query->where('branch_id', $branchId);
    }

    public function scopeByType($query, string $type)
    {
        return $query->where('movement_type', $type);
    }

    public function scopeDateRange($query, ?string $start, ?string $end)
    {
        if ($start) {
            $query->whereDate('created_at', '>=', $start);
        }
        if ($end) {
            $query->whereDate('created_at', '<=', $end);
        }
        return $query;
    }

    public static function log(array $data): self
    {
        return self::create(array_merge([
            'company_id' => session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => auth()->id(),
            'user_name' => auth()->user()?->name,
        ], $data));
    }
}
