<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\User;
use App\Models\POSbot\PurchaseOrder;
use App\Models\POSbot\GoodsReceivedNote;

class PurchasePayment extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'purchase_payments';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'payment_no',
        'purchase_order_id',
        'goods_received_note_id',
        'register_id',
        'payment_date',
        'amount',
        'payment_method',
        'payment_account_id',
        'reference_no',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'payment_date' => 'date:Y-m-d',
        'amount' => 'decimal:4',
    ];

    public function purchaseOrder()
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'payment_account_id');
    }

    public function goodsReceivedNote()
    {
        return $this->belongsTo(GoodsReceivedNote::class, 'goods_received_note_id');
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function generatePaymentNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "PAY-".now()->year."-";
        $key = 'posbot.purchase_payment:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'payment_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 4, '0', STR_PAD_LEFT);
    }
}
