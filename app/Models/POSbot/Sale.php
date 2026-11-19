<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\User;
use App\Models\POSbot\Customer;
use App\Models\POSbot\SaleItem;
use App\Models\POSbot\SalePayment;
use App\Models\POSbot\SalesReturn;
use App\Models\POSbot\SaleRefund;

class Sale extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    /**
     * Sale statuses that still count as live invoices — a returned sale is
     * still a sale (its revenue nets through sales_returns rows), so every
     * "is this a real sale" filter must use this list, not 'COMPLETED'.
     */
    public const LIVE_STATUSES = ['COMPLETED', 'PARTIALLY_RETURNED', 'FULLY_RETURNED'];

    protected $table = 'sales';

    protected $fillable = [
        'client_request_id',
        'offline_ref',
        'source',
        'occurred_at',
        'company_id',
        'branch_id',
        'register_id',
        'invoice_no',
        'customer_id',
        'sales_person_id',
        'sale_date',
        'due_date',
        'price_type',
        'status',
        'payment_status',
        'gross_subtotal',
        'discount_total',
        'invoice_discount_type',
        'invoice_discount_value',
        'invoice_discount_amount',
        'net_subtotal',
        'tax_total',
        'order_tax_rate',
        'order_tax_rate_id',
        'order_tax_amount',
        'shipping_charges',
        'grand_total',
        'amount_paid',
        'balance_due',
        'loyalty_points_earned',
        'loyalty_points_redeemed',
        'loyalty_discount_amount',
        'promotions_discount_amount',
        'total_returned_amount',
        'notes',
        'shipping_address',
        'shipping_status',
        'delivered_to',
        'delivery_person',
        'shipping_document',
        'created_by',
    ];

    protected $casts = [
        'sale_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'occurred_at' => 'datetime',
        'gross_subtotal' => 'decimal:4',
        'discount_total' => 'decimal:4',
        'invoice_discount_value' => 'decimal:4',
        'invoice_discount_amount' => 'decimal:4',
        'net_subtotal' => 'decimal:4',
        'tax_total' => 'decimal:4',
        'order_tax_rate' => 'decimal:4',
        'order_tax_amount' => 'decimal:4',
        'shipping_charges' => 'decimal:4',
        'grand_total' => 'decimal:4',
        'amount_paid' => 'decimal:4',
        'balance_due' => 'decimal:4',
        'total_returned_amount' => 'decimal:4',
    ];

    protected $appends = ['payment_methods'];

    public function getPaymentMethodsAttribute(): array
    {
        return $this->payments
            ->pluck('payment_method')
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    public function items()
    {
        return $this->hasMany(SaleItem::class, 'sale_id');
    }

    public function payments()
    {
        return $this->hasMany(SalePayment::class, 'sale_id');
    }

    public function salesReturns()
    {
        return $this->hasMany(SalesReturn::class, 'original_sale_id');
    }

    public function refunds()
    {
        return $this->hasMany(SaleRefund::class, 'original_sale_id');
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

    public static function generateInvoiceNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "INV-".now()->year."-";
        $key = 'posbot.sale.invoice:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'invoice_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    public static function peekInvoiceNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "INV-".now()->year."-";
        $key = 'posbot.sale.invoice:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::peekForColumn($key, (new static)->getTable(), 'invoice_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    public static function generateDraftNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "DRT-".now()->year."-";
        $key = 'posbot.sale.draft:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'invoice_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    public static function peekDraftNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "DRT-".now()->year."-";
        $key = 'posbot.sale.draft:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::peekForColumn($key, (new static)->getTable(), 'invoice_no', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
