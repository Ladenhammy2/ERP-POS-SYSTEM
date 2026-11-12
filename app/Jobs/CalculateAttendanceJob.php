<?php

namespace App\Jobs;

use App\Models\HRMbot\AttendanceEvent;
use App\Models\HRMbot\Employee;
use App\Services\Attendance\AttendanceCalculationEngine;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class CalculateAttendanceJob implements ShouldQueue
{
    // scope-exempt: per-employee keyed — the Employee row carries its own company_id; work is bounded to that row.

    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public int $employeeId,
        public string $date
    ) {}

    public function handle(AttendanceCalculationEngine $engine): void
    {
        $employee = Employee::find($this->employeeId);
        if (!$employee) {
            return;
        }

        $engine->calculateForDate($employee, Carbon::parse($this->date));
    }
}
