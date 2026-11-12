<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\User;
use App\Models\POSbot\Supplier;
use App\Models\POSbot\PurchaseOrderItem;
use App\Models\POSbot\GoodsReceivedNote;
use App\Models\POSbot\PurchasePayment;
use Illuminate\Support\Facades\DB;

class PurchaseOrder extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'purchase_orders';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'po_number',
        'supplier_id',
        'status',
        'order_date',
        'expected_date',
        'due_date',
        'notes',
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
        'grand_total',
        'shipping_address',
        'shipping_charges',
        'shipping_status',
        'delivered_to',
        'delivery_person',
        'shipping_document',
        'payment_status',
        'total_paid',
        'balance_due',
        'created_by',
    ];

    protected $casts = [
        'order_date' => 'date:Y-m-d',
        'expected_date' => 'date:Y-m-d',
        'due_date' => 'date:Y-m-d',
        'gross_subtotal' => 'decimal:4',
        'discount_total' => 'decimal:4',
        'invoice_discount_value' => 'decimal:4',
        'invoice_discount_amount' => 'decimal:4',
        'net_subtotal' => 'decimal:4',
        'tax_total' => 'decimal:4',
        'order_tax_rate' => 'decimal:4',
        'order_tax_amount' => 'decimal:4',
        'grand_total' => 'decimal:4',
        'shipping_charges' => 'decimal:4',
        'total_paid' => 'decimal:4',
        'balance_due' => 'decimal:4',
    ];

    protected $appends = ['received_grand_total', 'remaining_grand_total', 'received_balance_due', 'payment_methods'];

    public function getReceivedGrandTotalAttribute(): float
    {
        $total = 0;
        foreach ($this->items as $item) {
            $ordered = (float) $item->ordered_qty;
            $received = (float) $item->received_qty;
            if ($ordered <= 0) continue;
            $ratio = min(1, $received / $ordered);
            $total += (float) $item->line_total * $ratio;
        }
        return round($total, 4);
    }

    public function getRemainingGrandTotalAttribute(): float
    {
        return round((float) $this->grand_total - $this->getReceivedGrandTotalAttribute(), 4);
    }

    /**
     * Balance due based on received value only (capped at 0).
     * For partially received POs, this is received_grand_total - total_paid.
     */
    public function getReceivedBalanceDueAttribute(): float
    {
        return round(max(0, (float) $this->getReceivedGrandTotalAttribute() - (float) $this->total_paid), 4);
    }

    /**
     * Scope to purchase orders that have at least one received line item.
     */
    public function scopeReceived($query)
    {
        return $query->whereHas('items', fn ($q) => $q->where('received_qty', '>', 0));
    }

    /**
     * Sum of received line totals across a query (prorated by received ratio).
     * Use this instead of SUM(grand_total) for purchase value aggregates.
     */
    public static function receivedMetricsForIds($poIds)
    {
        if (is_array($poIds) && empty($poIds)) {
            return collect();
        }

        return DB::table('purchase_orders')
            ->leftJoin('purchase_order_items', 'purchase_orders.id', '=', 'purchase_order_items.purchase_order_id')
            ->whereIn('purchase_orders.id', $poIds)
            ->whereNull('purchase_orders.deleted_at')
            ->select(
                'purchase_orders.id',
                'purchase_orders.supplier_id',
                'purchase_orders.branch_id',
                'purchase_orders.created_by',
                'purchase_orders.order_date',
                'purchase_orders.total_paid',
                'purchase_orders.grand_total',
                'purchase_orders.net_subtotal',
                'purchase_orders.tax_total',
                DB::raw('COALESCE(SUM(CASE WHEN purchase_order_items.received_qty > 0 THEN purchase_order_items.line_total * CASE WHEN purchase_order_items.received_qty >= purchase_order_items.ordered_qty THEN 1 ELSE purchase_order_items.received_qty * 1.0 / NULLIF(purchase_order_items.ordered_qty, 0) END ELSE 0 END), 0) as received_line_base')
            )
            ->groupBy(
                'purchase_orders.id',
                'purchase_orders.supplier_id',
                'purchase_orders.branch_id',
                'purchase_orders.created_by',
                'purchase_orders.order_date',
                'purchase_orders.total_paid',
                'purchase_orders.grand_total',
                'purchase_orders.net_subtotal',
                'purchase_orders.tax_total'
            )
            ->get()
            ->map(function ($row) {
                // The payable follows grand_total, not the pre-discount line
                // sum: received lines are prorated, then scaled by the
                // header-adjustment factor so invoice discounts, order tax
                // and shipping are all reflected in what is actually owed.
                // Without it a discounted PO could never reach PAID status
                // and AP carried a phantom balance.
                $lineGrandTotal = (float) ($row->net_subtotal ?? 0) + (float) ($row->tax_total ?? 0);
                // lineGrandTotal = 0 means legacy rows with no header
                // breakdown — keep the pre-fix line-sum basis (factor 1).
                $factor = $lineGrandTotal > 0 ? (float) $row->grand_total / $lineGrandTotal : 1;
                $receivedGrandTotal = round((float) ($row->received_line_base ?? 0) * $factor, 4);
                $totalPaid = (float) ($row->total_paid ?? 0);
                $row->received_grand_total = $receivedGrandTotal;
                $row->received_balance_due = max(0, round($receivedGrandTotal - $totalPaid, 4));
                $row->payment_status = self::paymentStatusFor($receivedGrandTotal, $totalPaid);
                return $row;
            })
            ->keyBy('id');
    }

    public static function receivedMetricsForQuery($query)
    {
        // Pass the filtered query as a subquery instead of materializing ids —
        // large filtered sets no longer produce giant IN (...) literals.
        return self::receivedMetricsForIds((clone $query)->select('purchase_orders.id'));
    }

    public static function paymentStatusFor(float $payableTotal, float $totalPaid): string
    {
        if ($totalPaid <= 0) {
            return 'UNPAID';
        }

        if ($payableTotal <= 0 || $totalPaid >= $payableTotal) {
            return 'PAID';
        }

        return 'PARTIALLY_PAID';
    }

    public static function sumReceivedValue($query): float
    {
        return (float) self::receivedMetricsForQuery($query)->sum('received_grand_total');
    }

    public static function sumReceivedBalanceDue($query): float
    {
        return (float) self::receivedMetricsForQuery($query)->sum('received_balance_due');
    }

    public static function receivedValueFor(int $poId): float
    {
        return (float) (self::receivedMetricsForIds([$poId])->get($poId)?->received_grand_total ?? 0);
    }

    public static function receivedBalanceDueFor(int $poId): float
    {
        return (float) (self::receivedMetricsForIds([$poId])->get($poId)?->received_balance_due ?? 0);
    }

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
        return $this->hasMany(PurchaseOrderItem::class, 'purchase_order_id');
    }

    public function grns()
    {
        return $this->hasMany(GoodsReceivedNote::class, 'purchase_order_id');
    }

    public function payments()
    {
        return $this->hasMany(PurchasePayment::class, 'purchase_order_id');
    }

    public function supplier()
    {
        return $this->belongsTo(Supplier::class);
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function generatePoNumber(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "PO-".now()->year."-";
        $key = 'posbot.purchase_order:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'po_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 4, '0', STR_PAD_LEFT);
    }
}
