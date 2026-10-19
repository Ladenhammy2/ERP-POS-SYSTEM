<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\User;
use App\Models\Branch;
use App\Models\POSbot\Sale;

class SalePayment extends Model
{
    use BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'sale_payments';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'payment_no',
        'sale_id',
        'payment_date',
        'amount',
        'tendered_amount',
        'change_given',
        'payment_method',
        'payment_account_id',
        'reference_no',
        'notes',
        'created_by',
        'collected_by',
    ];

    protected $casts = [
        'payment_date' => 'date:Y-m-d',
        'amount' => 'decimal:4',
        'tendered_amount' => 'decimal:4',
        'change_given' => 'decimal:4',
    ];

    public function sale()
    {
        return $this->belongsTo(Sale::class, 'sale_id');
    }

    public function paymentAccount()
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'payment_account_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function collector()
    {
        return $this->belongsTo(User::class, 'collected_by');
    }

    public static function generatePaymentNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "SP-".now()->year."-";
        $key = 'posbot.sale_payment:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'payment_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
