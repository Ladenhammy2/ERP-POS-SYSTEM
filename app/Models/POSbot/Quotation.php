<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\User;
use App\Models\POSbot\Customer;
use App\Models\POSbot\QuotationItem;
use App\Models\POSbot\Sale;

class Quotation extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'quotations';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'quote_number',
        'customer_id',
        'sales_person_id',
        'quote_date',
        'valid_until',
        'status',
        'gross_subtotal',
        'discount_total',
        'invoice_discount_type',
        'invoice_discount_value',
        'invoice_discount_amount',
        'net_subtotal',
        'tax_total',
        'order_tax_rate',
        'order_tax_amount',
        'grand_total',
        'notes',
        'converted_sale_id',
        'created_by',
    ];

    protected $casts = [
        'quote_date' => 'date:Y-m-d',
        'valid_until' => 'date:Y-m-d',
        'gross_subtotal' => 'decimal:4',
        'discount_total' => 'decimal:4',
        'invoice_discount_value' => 'decimal:4',
        'invoice_discount_amount' => 'decimal:4',
        'net_subtotal' => 'decimal:4',
        'tax_total' => 'decimal:4',
        'order_tax_rate' => 'decimal:4',
        'order_tax_amount' => 'decimal:4',
        'grand_total' => 'decimal:4',
    ];

    public function items()
    {
        return $this->hasMany(QuotationItem::class, 'quotation_id');
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function salesPerson()
    {
        return $this->belongsTo(User::class, 'sales_person_id');
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function convertedSale()
    {
        return $this->belongsTo(Sale::class, 'converted_sale_id');
    }

    public static function generateQuoteNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "QT-".now()->year."-";
        $key = 'posbot.quotation:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'quote_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    public static function peekQuoteNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "QT-".now()->year."-";
        $key = 'posbot.quotation:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::peekForColumn($key, (new static)->getTable(), 'quote_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
