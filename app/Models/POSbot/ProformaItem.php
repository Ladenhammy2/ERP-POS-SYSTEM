<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\POSbot\Product;
use App\Models\POSbot\Proforma;

class ProformaItem extends Model
{
    protected $table = 'proforma_items';

    protected $fillable = [
        'proforma_id',
        'product_id',
        'quantity',
        'unit_price',
        'discount_type',
        'discount_value',
        'discount_amount',
        'tax_rate',
        'tax_rate_id',
        'tax_amount',
        'net_base',
        'line_total',
        'notes',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'unit_price' => 'decimal:4',
        'discount_value' => 'decimal:4',
        'discount_amount' => 'decimal:4',
        'tax_rate' => 'decimal:4',
        'tax_amount' => 'decimal:4',
        'net_base' => 'decimal:4',
        'line_total' => 'decimal:4',
    ];

    public function proforma()
    {
        return $this->belongsTo(Proforma::class, 'proforma_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
