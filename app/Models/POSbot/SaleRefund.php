<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\User;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalesReturn;

class SaleRefund extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'sale_refunds';

    protected $fillable = [
        'company_id',
        'branch_id',
        'refund_no',
        'payment_account_id',
        'sales_return_id',
        'register_id',
        'original_sale_id',
        'customer_id',
        'refund_date',
        'amount',
        'payment_method',
        'status',
        'paid_at',
        'reference_no',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'refund_date' => 'date:Y-m-d',
        'paid_at' => 'datetime',
        'amount' => 'decimal:4',
    ];

    public function salesReturn()
    {
        return $this->belongsTo(SalesReturn::class, 'sales_return_id');
    }

    public function register()
    {
        return $this->belongsTo(PosRegister::class, 'register_id');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'payment_account_id');
    }

    public function originalSale()
    {
        return $this->belongsTo(Sale::class, 'original_sale_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function generateRefundNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "RF-".now()->year."-";
        $key = 'posbot.sale_refund:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'refund_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
