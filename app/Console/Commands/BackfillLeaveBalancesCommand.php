<?php

namespace App\Console\Commands;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\LeaveType;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillLeaveBalancesCommand extends Command
{
    protected $signature = 'leave:backfill {--year= : Backfill for a specific year (defaults to current year)}';

    protected $description = 'Backfill leave balances: create missing records, fix 0-allocations, and recalculate used_days from approved requests';

    public function handle(): int
    {
        $year = (int) ($this->option('year') ?? now()->year);

        $this->info(__('Backfilling leave balances for year :p1...', ['p1' => $year]));
        $this->newLine();

        // ────────────────────────────────────────────────
        // Step 1: Create missing leave balance records
        // ────────────────────────────────────────────────
        $leaveTypes = LeaveType::where('status', 'active')->get();
        $employees = Employee::where('status', 'active')->get();

        if ($leaveTypes->isEmpty()) {
            $this->warn(__('No active leave types found. Nothing to backfill.'));
            return self::SUCCESS;
        }

        if ($employees->isEmpty()) {
            $this->warn(__('No active employees found. Nothing to backfill.'));
            return self::SUCCESS;
        }

        $this->info(__('Found :p1 active employees and :p2 active leave types.', ['p1' => $employees->count(), 'p2' => $leaveTypes->count()]));

        $created = 0;
        $bar = $this->output->createProgressBar($employees->count());
        $bar->start();

        foreach ($employees as $employee) {
            foreach ($leaveTypes as $leaveType) {
                // Only match leave types in the same company
                if ($leaveType->company_id !== $employee->company_id) {
                    continue;
                }

                $exists = LeaveBalance::where('employee_id', $employee->id)
                    ->where('leave_type_id', $leaveType->id)
                    ->where('year', $year)
                    ->exists();

                if (!$exists) {
                    LeaveBalance::create([
                        'employee_id' => $employee->id,
                        'leave_type_id' => $leaveType->id,
                        'company_id' => $employee->company_id,
                        'year' => $year,
                        'allocated_days' => (float) $leaveType->default_days,
                        'used_days' => 0,
                        'carried_forward_days' => 0,
                    ]);
                    $created++;
                }
            }
            $bar->advance();
        }
        $bar->finish();
        $this->newLine(2);
        $this->info(__('Step 1 complete: Created :p1 missing leave balance record(s).', ['p1' => $created]));

        // ────────────────────────────────────────────────
        // Step 2: Fix 0-allocation records
        // ────────────────────────────────────────────────
        $allBalances = LeaveBalance::where('year', $year)->get();
        $fixedAllocations = 0;

        foreach ($allBalances as $balance) {
            $leaveType = $leaveTypes->firstWhere('id', $balance->leave_type_id);
            if (!$leaveType) {
                continue;
            }

            $defaultDays = (float) $leaveType->default_days;
            if ((float) $balance->allocated_days === 0.0 && $defaultDays > 0) {
                $balance->allocated_days = $defaultDays;
                $balance->save();
                $fixedAllocations++;
            }
        }

        $this->info(__('Step 2 complete: Fixed :p1 zero-allocation record(s) with leave type default days.', ['p1' => $fixedAllocations]));

        // ────────────────────────────────────────────────
        // Step 3: Recalculate used_days from approved leave requests
        // ────────────────────────────────────────────────
        $approvedRequests = LeaveRequest::where('status', 'approved')
            ->whereYear('start_date', $year)
            ->get();

        // Group by employee_id + leave_type_id
        $grouped = $approvedRequests->groupBy(function ($r) {
            return $r->employee_id . '_' . $r->leave_type_id;
        });

        $recalculated = 0;
        foreach ($allBalances as $balance) {
            $key = $balance->employee_id . '_' . $balance->leave_type_id;
            $approvedDays = isset($grouped[$key])
                ? (float) $grouped[$key]->sum('total_days')
                : 0.0;

            if ((float) $balance->used_days !== $approvedDays) {
                $balance->used_days = $approvedDays;
                $balance->save();
                $recalculated++;
            }
        }

        $this->info(__('Step 3 complete: Recalculated used_days on :p1 balance record(s) from :p2 approved leave request(s).', ['p1' => $recalculated, 'p2' => $approvedRequests->count()]));

        // ────────────────────────────────────────────────
        // Summary
        // ────────────────────────────────────────────────
        $this->newLine();
        $this->info(__('Backfill summary:'));
        $this->table(
            ['Step', 'Description', 'Records affected'],
            [
                ['1', 'Created missing balance records', $created],
                ['2', 'Fixed zero-allocation records', $fixedAllocations],
                ['3', 'Recalculated used_days from approved requests', $recalculated],
            ]
        );

        return self::SUCCESS;
    }
}
