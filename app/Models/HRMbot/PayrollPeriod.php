<?php

namespace App\Models\HRMbot;

use App\Models\BelongsToCompany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class PayrollPeriod extends Model
{
    use HasFactory, BelongsToCompany, SoftDeletes;

    // Payroll periods are a shared calendar construct: a company-level
    // (NULL branch_id) period must be visible to every branch so that all
    // employees can be paid in the same window. Branch-owned periods are
    // still restricted to their branch.
    protected static function branchScopeIncludesSharedRows(): bool
    {
        return true;
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'name',
        'start_date',
        'end_date',
        'status',
    ];

    protected $casts = [
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
        'status' => 'string',
    ];

    public function payslips()
    {
        return $this->hasMany(Payslip::class, 'payroll_period_id');
    }
}
