<?php

namespace App\Console\Commands;

use App\Models\Company;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\WeeklyPlan;
use App\Models\Role;
use App\Models\User;
use App\Notifications\WeeklyPlanStatusNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Daily weekly-plan jobs — missing-plan reminders for employees with no
 * plan covering the current Mon–Sun week, and stale-review flags for
 * items waiting >3 days. Idempotent: a dedupe key in each notification's
 * data prevents repeats, so the job is safe to re-run.
 */
class RemindWeeklyPlansCommand extends Command
{
    protected $signature = 'weekly-plans:remind';
    protected $description = 'Remind employees with no plan for the current week; flag stale review items to approvers.';

    private function alreadySent(string $dedupeKey): bool
    {
        return DB::table('notifications')
            ->where('type', WeeklyPlanStatusNotification::class)
            ->where('data', 'like', '%"dedupe_key":"' . $dedupeKey . '"%')
            ->exists();
    }

    public function handle(): int
    {
        $reminded = 0; $stale = 0;
        $weekStart = now()->startOfWeek(Carbon::MONDAY)->toDateString();
        $weekEnd = now()->endOfWeek(Carbon::SUNDAY)->toDateString();
        $weekLabel = now()->startOfWeek(Carbon::MONDAY)->format('j M') . ' → ' . now()->endOfWeek(Carbon::SUNDAY)->format('j M Y');

        foreach (Company::withoutGlobalScopes()->where('is_active', true)->get() as $company) {
            // 1. Employees with no plan covering this week → reminder.
            $without = Employee::withoutGlobalScopes()
                ->where('company_id', $company->id)
                ->where('status', 'active')->whereNotNull('user_id')
                ->whereNotIn('id', WeeklyPlan::withoutGlobalScopes()
                    ->where('company_id', $company->id)
                    ->where('week_start_date', '<=', $weekEnd)
                    ->where('week_end_date', '>=', $weekStart)
                    ->pluck('employee_id'))
                ->get();

            foreach ($without as $emp) {
                $key = "wp:remind:{$emp->id}:{$weekStart}";
                if ($this->alreadySent($key)) {
                    continue;
                }
                $emp->user?->notify(new WeeklyPlanStatusNotification(
                    0, $weekLabel, $emp->name ?? 'Employee', 'reminder', null, $company->id, $key
                ));
                $reminded++;
            }

            // Approvers for this company — shared by the handover and
            // stale passes below (admins hold every tenant code via the
            // bypass, so the code is included alongside pivot grants).
            $roleCodes = Role::where('status', 'active')
                ->where(fn ($q) => $q->where('code', 'admin')
                    ->orWhereHas('permissions', fn ($p) => $p->where('code', 'weekly_plan.approve')->where('permissions.status', 'active')))
                ->pluck('code');
            $reviewers = $roleCodes->isEmpty() ? collect() :
                User::whereIn('role', $roleCodes)
                    ->whereHas('companies', fn ($q) => $q->where('companies.id', $company->id))->get();

            // 2. Open plans belonging to now-inactive employees → approvers
            // (leaver/long-leave handover flag — the plan needs a decision).
            $orphans = WeeklyPlan::withoutGlobalScopes()->with('employee.user')
                ->where('company_id', $company->id)
                ->whereNotIn('status', ['completed'])
                ->whereHas('employee', fn ($q) => $q->withoutGlobalScopes()->where('status', '!=', 'active'))
                ->get();
            foreach ($orphans as $plan) {
                $key = 'wp:handover:' . $plan->id;
                if ($this->alreadySent($key)) {
                    continue;
                }
                $planWeek = ($plan->week_start_date?->format('j M') ?? '?') . ' → ' . ($plan->week_end_date?->format('j M Y') ?? '?');
                foreach ($reviewers as $reviewer) {
                    $reviewer->notify(new WeeklyPlanStatusNotification(
                        $plan->id, $planWeek, $plan->employee?->name ?? 'Employee',
                        'handover', null, $company->id, $key
                    ));
                }
                $stale++;
            }

            // 3. Plans waiting in a review queue >3 days → approvers.
            $stalePlans = WeeklyPlan::withoutGlobalScopes()->with('employee.user')
                ->where('company_id', $company->id)
                ->whereIn('status', ['plan_pending', 'execution_pending'])
                ->where(function ($q) {
                    $cut = now()->subDays(3);
                    $q->where(fn ($w) => $w->where('status', 'plan_pending')->where('plan_submitted_at', '<', $cut))
                      ->orWhere(fn ($w) => $w->where('status', 'execution_pending')->where('execution_submitted_at', '<', $cut));
                })->get();

            foreach ($stalePlans as $plan) {
                $key = 'wp:stale:' . $plan->id . ':' . now()->toDateString();
                if ($this->alreadySent($key)) {
                    continue;
                }
                foreach ($reviewers as $reviewer) {
                    $reviewer->notify(new WeeklyPlanStatusNotification(
                        $plan->id, $weekLabel, $plan->employee?->name ?? 'Employee',
                        'stale', null, $company->id, $key
                    ));
                }
                $stale++;
            }
        }

        $this->info(__('weekly-plans:remind — :p1 missing-plan reminder(s), :p2 stale flag(s).', ['p1' => $reminded, 'p2' => $stale]));
        return self::SUCCESS;
    }
}
