<?php

namespace App\Models\POSbot;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Models\BelongsToCompany;
use App\Support\NumberSequence;
use App\Models\Branch;
use App\Models\User;
use App\Models\POSbot\ExpenseCategory;
use App\Models\POSbot\ExpensePayment;
use App\Models\POSbot\ExpenseAttachment;
use App\Models\POSbot\Supplier;

class Expense extends Model
{
    use BelongsToCompany, SoftDeletes;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $table = 'expenses';

    protected $fillable = [
        'client_request_id',
        'company_id',
        'branch_id',
        'expense_number',
        'expense_date',
        'category_id',
        'category',
        'payee_name',
        'supplier_id',
        'description',
        'reference_no',
        'amount',
        'amount_paid',
        'balance_due',
        'status',
        'payment_status',
        'notes',
        'created_by',
        'approved_by',
        'approved_at',
        'rejection_reason',
        'cancelled_by',
        'cancelled_at',
        'cancellation_reason',
    ];

    protected $casts = [
        'expense_date' => 'date:Y-m-d',
        'amount' => 'decimal:4',
        'amount_paid' => 'decimal:4',
        'balance_due' => 'decimal:4',
        'approved_at' => 'datetime',
        'cancelled_at' => 'datetime',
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

    public function payments()
    {
        return $this->hasMany(ExpensePayment::class, 'expense_id');
    }

    public function attachments()
    {
        return $this->hasMany(ExpenseAttachment::class, 'expense_id');
    }

    public function category()
    {
        return $this->belongsTo(ExpenseCategory::class, 'category_id');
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

    public function approver()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function canceller()
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Recompute amount_paid, balance_due, and payment_status
     * from the sum of related payments.
     */
    public function recomputePaymentStatus(): void
    {
        $totalPaid = (float) $this->payments()->sum('amount');
        $amount = (float) $this->amount;
        $balance = $amount - $totalPaid;

        if ($totalPaid <= 0) {
            $paymentStatus = 'UNPAID';
        } elseif ($balance > 0.0001) {
            $paymentStatus = 'PARTIALLY_PAID';
        } else {
            $paymentStatus = 'PAID';
        }

        $this->update([
            'amount_paid' => $totalPaid,
            'balance_due' => max(0, $balance),
            'payment_status' => $paymentStatus,
        ]);
    }

    public static function generateExpenseNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "EXP-".now()->year."-";
        $key = 'posbot.expense:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::nextForColumn($key, (new static)->getTable(), 'expense_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }

    public static function peekExpenseNo(?int $companyId = null): string
    {
        $companyId = $companyId ?? session('current_company_id');
        $prefix = "EXP-".now()->year."-";
        $key = 'posbot.expense:'.$prefix.($companyId ? 'c'.$companyId.':' : '');
        $next = NumberSequence::peekForColumn($key, (new static)->getTable(), 'expense_number', $prefix, $companyId ? ['company_id' => $companyId] : []);

        return $prefix.str_pad($next, 5, '0', STR_PAD_LEFT);
    }
}
