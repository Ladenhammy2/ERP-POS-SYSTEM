<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\User;
use App\Models\POSbot\Customer;
use App\Models\POSbot\ProformaItem;
use App\Models\POSbot\Sale;

class Proforma extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'proformas';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'proforma_number',
        'customer_id',
        'sales_person_id',
        'proforma_date',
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
        'payment_terms',
        'expected_ship_date',
        'notes',
        'converted_sale_id',
        'created_by',
    ];

    protected $casts = [
        'proforma_date' => 'date:Y-m-d',
        'valid_until' => 'date:Y-m-d',
        'expected_ship_date' => 'date:Y-m-d',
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
        return $this->hasMany(ProformaItem::class, 'proforma_id');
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

    public static function generateProformaNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "PRO-".now()->year."-";
        $key = 'posbot.proforma:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'proforma_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    public static function peekProformaNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "PRO-".now()->year."-";
        $key = 'posbot.proforma:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::peekForColumn($key, (new static)->getTable(), 'proforma_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
