<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\POSbot\Product;
use App\Models\POSbot\ProductBatch;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalesReturn;

class SalesReturnItem extends Model
{
    protected $table = 'sales_return_items';

    protected $fillable = [
        'sales_return_id',
        'original_sale_item_id',
        'product_id',
        'batch_id',
        'quantity',
        'unit_price',
        'unit_cost',
        'discount_type',
        'discount_value',
        'discount_amount',
        'invoice_discount_share',
        'tax_rate',
        'tax_rate_id',
        'tax_amount',
        'order_tax_share',
        'net_base',
        'line_total',
        'return_condition',
    ];

    protected $casts = [
        'quantity' => 'decimal:4',
        'unit_price' => 'decimal:4',
        'unit_cost' => 'decimal:4',
        'discount_value' => 'decimal:4',
        'discount_amount' => 'decimal:4',
        'invoice_discount_share' => 'decimal:4',
        'tax_rate' => 'decimal:4',
        'tax_amount' => 'decimal:4',
        'order_tax_share' => 'decimal:4',
        'net_base' => 'decimal:4',
        'line_total' => 'decimal:4',
    ];

    public function salesReturn()
    {
        return $this->belongsTo(SalesReturn::class, 'sales_return_id');
    }

    public function originalSaleItem()
    {
        return $this->belongsTo(SaleItem::class, 'original_sale_item_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function batch()
    {
        return $this->belongsTo(ProductBatch::class, 'batch_id');
    }
}
