<?php

namespace App\Models\HRMbot;

use App\Models\HRMbot\Employee;


use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Validation\ValidationException;
use App\Models\BelongsToCompany;

class EmployeeDeduction extends Pivot
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected static function booted(): void
    {
        // Persistence-layer backstop: no write path may store an
        // overlapping same-employee / same-type deduction assignment —
        // same rule the controller validates with.
        static::saving(function (EmployeeDeduction $ed) {
            if (! $ed->employee_id || ! $ed->deduction_id) {
                return;
            }
            $start = self::dateValue($ed->start_date);
            $end = self::dateValue($ed->end_date);

            $query = static::withoutGlobalScopes()
                ->where('employee_id', $ed->employee_id)
                ->where('deduction_id', $ed->deduction_id)
                ->when($ed->company_id, fn ($q) => $q->where('company_id', $ed->company_id))
                ->when($ed->exists, fn ($q) => $q->where('id', '!=', $ed->id));

            $query->whereRaw('
                NOT (
                    (employee_deduction.end_date IS NOT NULL AND ? IS NOT NULL AND employee_deduction.end_date < ?)
                    OR
                    (employee_deduction.start_date IS NOT NULL AND ? IS NOT NULL AND employee_deduction.start_date > ?)
                )
            ', [$start, $start, $end, $end]);

            if ($query->exists()) {
                throw ValidationException::withMessages([
                    'deduction_id' => 'This employee already has an overlapping deduction assignment.',
                ]);
            }
        });
    }

    private static function dateValue($value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
    }

    protected $table = 'employee_deduction';

    protected $fillable = [
        'employee_id',
        'deduction_id',
        'company_id',
        'branch_id',
        'amount',
        'currency_code',
        'start_date',
        'end_date',
        'notes',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'start_date' => 'date:Y-m-d',
        'end_date' => 'date:Y-m-d',
    ];

    public $incrementing = true;

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    public function deduction(): BelongsTo
    {
        return $this->belongsTo(Deduction::class);
    }
}