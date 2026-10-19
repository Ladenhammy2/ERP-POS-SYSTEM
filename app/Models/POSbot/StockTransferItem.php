<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\StockTransfer;

class StockTransferItem extends Model
{
    protected $table = 'stock_transfer_items';

    protected $fillable = [
        'stock_transfer_id',
        'product_id',
        'source_batch_id',
        'quantity_transferred',
        'quantity_received',
        'unit_cost',
        'total_value',
        'batch_number',
        'mfg_date',
        'expiry_date',
    ];

    protected $casts = [
        'quantity_transferred' => 'decimal:4',
        'quantity_received' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'total_value' => 'decimal:4',
        'mfg_date' => 'date:Y-m-d',
        'expiry_date' => 'date:Y-m-d',
    ];

    public function stockTransfer()
    {
        return $this->belongsTo(StockTransfer::class, 'stock_transfer_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function sourceBatch()
    {
        return $this->belongsTo(ProductBatch::class, 'source_batch_id');
    }

    /**
     * Per-batch attribution — which source lots supply this line and how
     * much of each has been received. Empty for legacy single-batch rows
     * (their batch lives on source_batch_id/batch_number).
     */
    public function batchSplits()
    {
        return $this->hasMany(StockTransferItemBatch::class, 'stock_transfer_item_id');
    }
}
