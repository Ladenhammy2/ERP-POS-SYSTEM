<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\POSbot\Product;

class OpeningStockItem extends Model
{
    protected $table = 'opening_stock_items';

    protected $fillable = [
        'opening_stock_header_id',
        'product_id',
        'batch_number',
        'mfg_date',
        'expiry_date',
        'quantity',
        'unit_cost',
        'subtotal',
        'notes',
    ];

    protected $casts = [
        'mfg_date' => 'date:Y-m-d',
        'expiry_date' => 'date:Y-m-d',
        'quantity' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'subtotal' => 'decimal:4',
    ];

    public function header()
    {
        return $this->belongsTo(OpeningStockHeader::class, 'opening_stock_header_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
