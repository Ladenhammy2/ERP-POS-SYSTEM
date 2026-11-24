<?php

namespace App\Console\Commands;

use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Models\HRMbot\Deduction;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\Payslip;
use App\Services\HRMbot\PayslipSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class BackfillAdvanceSalaryDeductionsCommand extends Command
{
    protected $signature = 'advance-salary:backfill';

    protected $description = 'Backfill advance salary deductions: fix NULL company_id, create missing EmployeeDeduction records, and sync payslips';

    public function handle(PayslipSyncService $syncService): int
    {
        $this->info(__('Backfilling advance salary deductions...'));
        $this->newLine();

        // ────────────────────────────────────────────────
        // Step 1: Ensure the ADVANCE_SALARY Deduction master record exists for each company
        // ────────────────────────────────────────────────
        $approvedRequests = AdvanceSalaryRequest::where('status', 'approved')
            ->with(['employee'])
            ->get();

        if ($approvedRequests->isEmpty()) {
            $this->warn(__('No approved advance salary requests found. Nothing to backfill.'));
            return self::SUCCESS;
        }

        $this->info(__('Found :p1 approved advance salary request(s).', ['p1' => $approvedRequests->count()]));

        // Group by company to ensure deduction master records exist
        $companyIds = $approvedRequests->pluck('company_id')->unique();
        $deductionMap = [];

        foreach ($companyIds as $companyId) {
            $deduction = Deduction::firstOrCreate(
                [
                    'company_id' => $companyId,
                    'code' => 'ADVANCE_SALARY',
                ],
                [
                    'name' => 'Advance Salary',
                    'description' => 'Deduction for approved advance salary requests',
                    'type' => 'fixed',
                    'amount' => 0,
                    'currency_code' => 'USD',
                    'calculation_base' => 'basic_salary',
                    'is_recurring' => false,
                    'is_pretax' => false,
                    'status' => 'active',
                ]
            );
            $deductionMap[$companyId] = $deduction->id;
        }

        $this->info(__('Step 1 complete: Ensured ') . count($deductionMap) . " ADVANCE_SALARY deduction master record(s) exist.");

        // ────────────────────────────────────────────────
        // Step 2: Fix NULL company_id on existing EmployeeDeduction records
        // ────────────────────────────────────────────────
        $fixedCompanyId = 0;
        $advDeductions = EmployeeDeduction::whereHas('deduction', fn($q) => $q->where('code', 'ADVANCE_SALARY'))
            ->get();

        foreach ($advDeductions as $ed) {
            if ($ed->company_id === null) {
                $employee = $ed->employee;
                if ($employee && $employee->company_id) {
                    $ed->company_id = $employee->company_id;
                    $ed->save();
                    $fixedCompanyId++;
                }
            }
        }

        $this->info(__('Step 2 complete: Fixed NULL company_id on :p1 EmployeeDeduction record(s).', ['p1' => $fixedCompanyId]));

        // ────────────────────────────────────────────────
        // Step 3: Create missing EmployeeDeduction records for approved requests
        // ────────────────────────────────────────────────
        $created = 0;
        $alreadyExisted = 0;

        foreach ($approvedRequests as $advRequest) {
            $deductionId = $deductionMap[$advRequest->company_id] ?? null;
            if (!$deductionId) {
                $this->warn(__('  Skipping request #:p1: no deduction master record for company :p2', ['p1' => $advRequest->id, 'p2' => $advRequest->company_id]));
                continue;
            }

            $requestedMonth = $advRequest->requested_month;
            $startDate = Carbon::parse("{$requestedMonth}-01")->startOfDay();
            $endDate = $startDate->copy()->endOfMonth();

            // Check if an EmployeeDeduction already exists for this request
            $existing = EmployeeDeduction::where('employee_id', $advRequest->employee_id)
                ->where('deduction_id', $deductionId)
                ->where('start_date', $startDate->toDateString())
                ->where('amount', $advRequest->amount)
                ->exists();

            if ($existing) {
                $alreadyExisted++;
                continue;
            }

            EmployeeDeduction::create([
                'employee_id' => $advRequest->employee_id,
                'deduction_id' => $deductionId,
                'company_id' => $advRequest->company_id,
                'amount' => $advRequest->amount,
                'currency_code' => $advRequest->currency_code,
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'notes' => "Advance salary request #{$advRequest->id} - {$advRequest->reason}",
            ]);
            $created++;
        }

        $this->info(__('Step 3 complete: Created :p1 missing EmployeeDeduction record(s), :p2 already existed.', ['p1' => $created, 'p2' => $alreadyExisted]));

        // ────────────────────────────────────────────────
        // Step 4: Sync payslips for affected employees
        // ────────────────────────────────────────────────
        $employeeIds = $approvedRequests->pluck('employee_id')->unique();
        $syncedDraft = 0;
        $skippedNonDraft = 0;

        foreach ($employeeIds as $employeeId) {
            // Count draft vs non-draft payslips
            $draftCount = Payslip::where('employee_id', $employeeId)->where('status', 'draft')->count();
            $nonDraftCount = Payslip::where('employee_id', $employeeId)->where('status', '!=', 'draft')->count();

            if ($draftCount > 0) {
                $synced = $syncService->syncForEmployee($employeeId);
                $syncedDraft += $synced;
            }

            if ($nonDraftCount > 0) {
                $skippedNonDraft += $nonDraftCount;
            }
        }

        $this->info(__('Step 4 complete: Synced :p1 draft payslip(s).', ['p1' => $syncedDraft]));

        if ($skippedNonDraft > 0) {
            $this->newLine();
            $this->warn(__('WARNING: :p1 non-draft (approved/paid) payslip(s) were NOT updated.', ['p1' => $skippedNonDraft]));
            $this->warn(__('  The sync service only updates draft payslips. Approved/paid payslips are frozen snapshots.'));
            $this->warn(__('  If you need to add the advance salary deduction to a paid payslip, you must manually:'));
            $this->warn(__('    1. Change the payslip status back to \'draft\''));
            $this->warn(__('    2. Run: php artisan advance-salary:backfill'));
            $this->warn(__('    3. Re-approve the payslip'));
        }

        // ────────────────────────────────────────────────
        // Summary
        // ────────────────────────────────────────────────
        $this->newLine();
        $this->info(__('Backfill summary:'));
        $this->table(
            ['Step', 'Description', 'Records affected'],
            [
                ['1', 'Ensured ADVANCE_SALARY deduction master records', count($deductionMap)],
                ['2', 'Fixed NULL company_id on EmployeeDeduction records', $fixedCompanyId],
                ['3', 'Created missing EmployeeDeduction records', $created],
                ['4', 'Synced draft payslips', $syncedDraft],
            ]
        );

        return self::SUCCESS;
    }
}
