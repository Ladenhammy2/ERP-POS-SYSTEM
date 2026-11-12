<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\POSbot\Product;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\GoodsReceivedNote;

class GoodsReceivedNoteItem extends Model
{
    protected $table = 'goods_received_note_items';

    protected $fillable = [
        'goods_received_note_id',
        'po_item_id',
        'product_id',
        'quantity_received',
        'gross_unit_cost',
        'discount_type',
        'discount_value',
        'discount_amount',
        'invoice_discount_share',
        'order_tax_share',
        'shipping_share',
        'net_unit_cost',
        'batch_no',
        'mfg_date',
        'expiry_date',
    ];

    protected $casts = [
        'quantity_received' => 'decimal:4',
        'gross_unit_cost' => 'decimal:4',
        'discount_value' => 'decimal:4',
        'discount_amount' => 'decimal:4',
        'invoice_discount_share' => 'decimal:4',
        'order_tax_share' => 'decimal:4',
        'shipping_share' => 'decimal:4',
        'net_unit_cost' => 'decimal:4',
        'mfg_date' => 'date:Y-m-d',
        'expiry_date' => 'date:Y-m-d',
    ];

    public function goodsReceivedNote()
    {
        return $this->belongsTo(GoodsReceivedNote::class, 'goods_received_note_id');
    }

    public function poItem()
    {
        return $this->belongsTo(PurchaseOrderItem::class, 'po_item_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
