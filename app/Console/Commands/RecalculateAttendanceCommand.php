<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Services\Attendance\AttendanceCalculationEngine;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Session;

class RecalculateAttendanceCommand extends Command
{
    protected $signature = 'attendance:recalculate {--date= : Specific date (Y-m-d)} {--days=1 : Number of days to recalculate}';

    protected $description = 'Recalculate attendance daily summaries for all employees';

    public function handle(AttendanceCalculationEngine $engine): int
    {
        $dateStr = $this->option('date');
        $days = (int) $this->option('days');

        // "Yesterday" is per company — each tenant's local calendar decides
        // which work date is being recomputed (an explicit --date applies
        // identically to every company).
        $companies = Company::where('is_active', true)->get();

        if ($companies->isEmpty()) {
            $this->info('No active companies found.');
            return self::SUCCESS;
        }

        foreach ($companies as $company) {
            $timezone = $company->timezone ?: config('app.timezone', 'UTC');
            $startDate = $dateStr
                ? Carbon::parse($dateStr)
                : Carbon::now($timezone)->subDay()->startOfDay();
            $endDate = (clone $startDate)->addDays($days - 1);

            $employees = Employee::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('status', 'active')
                ->get();

            if ($employees->isEmpty()) {
                continue;
            }

            $this->info("Company {$company->name} ({$timezone}): {$startDate->toDateString()} → {$endDate->toDateString()}, {$employees->count()} employee(s)");

            $engine->calculateForDateRange($employees, $startDate->copy(), $endDate);
        }

        $this->info('Attendance recalculation completed.');
        return self::SUCCESS;
    }
}
