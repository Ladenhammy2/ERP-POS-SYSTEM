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
