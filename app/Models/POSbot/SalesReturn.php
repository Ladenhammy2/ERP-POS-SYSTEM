<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\User;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\POSbot\SalesReturnItem;
use App\Models\POSbot\SaleRefund;

class SalesReturn extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'sales_returns';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'return_number',
        'original_sale_id',
        'customer_id',
        'return_date',
        'gross_subtotal',
        'discount_total',
        'invoice_discount_total',
        'net_subtotal',
        'tax_total',
        'order_tax_total',
        'return_total',
        'refund_amount',
        'refund_method',
        'payment_account_id',
        'refund_reference_no',
        'new_due',
        'reason',
        'status',
        'notes',
        'created_by',
    ];

    protected $casts = [
        'return_date' => 'date:Y-m-d',
        'gross_subtotal' => 'decimal:4',
        'discount_total' => 'decimal:4',
        'invoice_discount_total' => 'decimal:4',
        'net_subtotal' => 'decimal:4',
        'tax_total' => 'decimal:4',
        'order_tax_total' => 'decimal:4',
        'return_total' => 'decimal:4',
        'refund_amount' => 'decimal:4',
        'new_due' => 'decimal:4',
    ];

    public function items()
    {
        return $this->hasMany(SalesReturnItem::class, 'sales_return_id');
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

    public function paymentAccount()
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'payment_account_id');
    }

    public function refund()
    {
        return $this->hasOne(SaleRefund::class, 'sales_return_id');
    }

    public static function generateReturnNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "SR-".now()->year."-";
        $key = 'posbot.sales_return:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'return_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
