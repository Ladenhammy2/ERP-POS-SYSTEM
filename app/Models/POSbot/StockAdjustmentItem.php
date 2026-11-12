<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;

class StockAdjustmentItem extends Model
{
    protected $table = 'stock_adjustment_items';

    protected $fillable = [
        'stock_adjustment_header_id',
        'product_id',
        'batch_id',
        'direction',
        'current_quantity',
        'adjusted_quantity',
        'new_quantity',
        'reason',
        'notes',
    ];

    protected $casts = [
        'current_quantity' => 'decimal:4',
        'adjusted_quantity' => 'decimal:4',
        'new_quantity' => 'decimal:4',
    ];

    protected $appends = ['unit_cost', 'line_value'];

    /**
     * Cost basis used to value this line — the bound batch's own intake
     * cost when one is named, otherwise the product's current cost.
     * Same rule the P&L report applies to adjustment write-offs.
     */
    public function getUnitCostAttribute(): float
    {
        return (float) ($this->batch?->unit_cost ?? $this->product?->cost_price ?? 0);
    }

    public function getLineValueAttribute(): float
    {
        return (float) $this->adjusted_quantity * $this->unit_cost;
    }

    public function header()
    {
        return $this->belongsTo(StockAdjustmentHeader::class, 'stock_adjustment_header_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function batch()
    {
        return $this->belongsTo(ProductBatch::class);
    }
}
