<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\User;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\GoodsReceivedNoteItem;
use App\Models\POSbot\PurchasePayment;

class GoodsReceivedNote extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'goods_received_notes';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'grn_number',
        'purchase_order_id',
        'supplier_id',
        'supplier_invoice_no',
        'received_date',
        'total_gross_amount',
        'total_discount_amount',
        'total_net_amount',
        'notes',
        'received_by',
    ];

    protected $casts = [
        'received_date' => 'date:Y-m-d',
        'total_gross_amount' => 'decimal:4',
        'total_discount_amount' => 'decimal:4',
        'total_net_amount' => 'decimal:4',
    ];

    public function items()
    {
        return $this->hasMany(GoodsReceivedNoteItem::class, 'goods_received_note_id');
    }

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function receiver()
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    public function payments()
    {
        return $this->hasMany(PurchasePayment::class, 'goods_received_note_id');
    }

    public static function generateGrnNumber(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "GRN-".now()->year."-";
        $key = 'posbot.grn:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'grn_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    public static function peekGrnNumber(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "GRN-".now()->year."-";
        $key = 'posbot.grn:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::peekForColumn($key, (new static)->getTable(), 'grn_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 4, '0', STR_PAD_LEFT);
    }
}
