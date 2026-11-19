<?php

namespace App\Models\HRMbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Validation\ValidationException;
use App\Models\BelongsToCompany;
use App\Models\HRMbot\Employee;

class EmployeeAllowance extends Pivot
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        return false;
    }

    protected static function booted(): void
    {
        // Persistence-layer backstop: no write path (form, assistant,
        // import, replay) may store an overlapping same-employee /
        // same-type assignment — the controller check stays the friendly
        // first line, this is the guarantee.
        static::saving(function (EmployeeAllowance $ea) {
            if (! $ea->employee_id || ! $ea->allowance_id) {
                return;
            }
            $start = self::dateValue($ea->start_date);
            $end = self::dateValue($ea->end_date);

            $query = static::withoutGlobalScopes()
                ->where('employee_id', $ea->employee_id)
                ->where('allowance_id', $ea->allowance_id)
                ->when($ea->company_id, fn ($q) => $q->where('company_id', $ea->company_id))
                ->when($ea->exists, fn ($q) => $q->where('id', '!=', $ea->id));

            // Two nullable intervals overlap unless one ends strictly
            // before the other starts — same rule the controller uses.
            $query->whereRaw('
                NOT (
                    (employee_allowance.end_date IS NOT NULL AND ? IS NOT NULL AND employee_allowance.end_date < ?)
                    OR
                    (employee_allowance.start_date IS NOT NULL AND ? IS NOT NULL AND employee_allowance.start_date > ?)
                )
            ', [$start, $start, $end, $end]);

            if ($query->exists()) {
                throw ValidationException::withMessages([
                    'allowance_id' => 'This employee already has an overlapping allowance assignment.',
                ]);
            }
        });
    }

    private static function dateValue($value): ?string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : $value;
    }

    protected $table = 'employee_allowance';

    protected $fillable = [
        'employee_id',
        'allowance_id',
        'company_id',
        'branch_id',
        'amount',
        'currency_code',
        'start_date',
        'end_date',
        'recurrence_type',
        'recurrence_months',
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

    public function allowance(): BelongsTo
    {
        return $this->belongsTo(Allowance::class);
    }
}
