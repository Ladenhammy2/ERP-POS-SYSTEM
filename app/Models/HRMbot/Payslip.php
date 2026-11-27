<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;
use App\Models\Company;
use App\Models\HRMbot\PayrollPeriod;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payslip extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'employee_id',
        'payroll_period_id',
        'payslip_number',
        'basic_salary',
        'currency_code',
        'basic_salary_2',
        'currency_code_2',
        'total_allowances',
        'total_allowances_2',
        'total_deductions',
        'total_deductions_2',
        'tax_amount',
        'tax_amount_2',
        'gross_pay',
        'gross_pay_2',
        'net_pay',
        'net_pay_2',
        'pay_date',
        'payment_method',
        'payment_account_id',
        'payment_account_id_2',
        'fx_rate',
        'status',
        'notes',
        'generated_at',
        'created_by',
    ];

    protected $casts = [
        'basic_salary' => 'decimal:2',
        'basic_salary_2' => 'decimal:2',
        'total_allowances' => 'decimal:2',
        'total_allowances_2' => 'decimal:2',
        'total_deductions' => 'decimal:2',
        'total_deductions_2' => 'decimal:2',
        'tax_amount' => 'decimal:2',
        'tax_amount_2' => 'decimal:2',
        'gross_pay' => 'decimal:2',
        'gross_pay_2' => 'decimal:2',
        'net_pay' => 'decimal:2',
        'net_pay_2' => 'decimal:2',
        'fx_rate' => 'decimal:8',
        'pay_date' => 'date:Y-m-d',
        'generated_at' => 'datetime',
    ];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function payrollPeriod(): BelongsTo
    {
        // Historical payslips keep their period label even after the period
        // is closed (soft-deleted), otherwise a payroll close would silently
        // blank the period column in every payslip list.
        return $this->belongsTo(PayrollPeriod::class)->withTrashed();
    }

    public function paymentAccount(): BelongsTo
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'payment_account_id');
    }

    public function paymentAccount2(): BelongsTo
    {
        return $this->belongsTo(\Modules\Accounting\Models\Account::class, 'payment_account_id_2');
    }

    public function items(): HasMany
    {
        return $this->hasMany(PayslipItem::class);
    }

    public function allowances(): HasMany
    {
        return $this->hasMany(PayslipItem::class)->where('type', 'allowance');
    }

    public function deductions(): HasMany
    {
        return $this->hasMany(PayslipItem::class)->where('type', 'deduction');
    }

    public function recalculate(): void
    {
        $currency1 = $this->currency_code;
        $currency2 = $this->currency_code_2;

        $this->total_allowances = $this->items()
            ->where('type', 'allowance')
            ->where('currency_code', $currency1)
            ->sum('amount');
        $this->total_allowances_2 = $currency2
            ? $this->items()->where('type', 'allowance')->where('currency_code', $currency2)->sum('amount')
            : 0;

        $this->total_deductions = $this->items()
            ->where('type', 'deduction')
            ->where('currency_code', $currency1)
            ->sum('amount');
        $this->total_deductions_2 = $currency2
            ? $this->items()->where('type', 'deduction')->where('currency_code', $currency2)->sum('amount')
            : 0;

        $this->gross_pay = $this->basic_salary + $this->total_allowances;
        $this->gross_pay_2 = $this->basic_salary_2 + $this->total_allowances_2;

        $this->net_pay = $this->gross_pay - $this->total_deductions - $this->tax_amount;
        $this->net_pay_2 = $this->gross_pay_2 - $this->total_deductions_2 - $this->tax_amount_2;

        $this->save();
    }
}
