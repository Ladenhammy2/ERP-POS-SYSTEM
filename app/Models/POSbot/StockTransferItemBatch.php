<?php

namespace App\Models\POSbot;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

class StockTransferItemBatch extends Model
{
    use BelongsToCompany;

    protected $table = 'stock_transfer_item_batches';

    protected $fillable = [
        'company_id',
        'stock_transfer_item_id',
        'source_batch_id',
        'batch_number',
        'mfg_date',
        'expiry_date',
        'quantity',
        'quantity_received',
        'unit_cost',
    ];

    protected $casts = [
        'mfg_date' => 'date:Y-m-d',
        'expiry_date' => 'date:Y-m-d',
        'quantity' => 'decimal:4',
        'quantity_received' => 'decimal:4',
        'unit_cost' => 'decimal:4',
    ];

    public function stockTransferItem()
    {
        return $this->belongsTo(StockTransferItem::class, 'stock_transfer_item_id');
    }

    public function sourceBatch()
    {
        return $this->belongsTo(ProductBatch::class, 'source_batch_id');
    }
}
