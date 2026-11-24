<?php

namespace App\Services\HRMbot;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeDocument;
use App\Models\HRMbot\Holiday;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\Meeting;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\User;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * One scheduling read-model: every module owns its dates, this service
 * only READS them and normalises to [layer, date, label, detail]. A change
 * in Leave, Attendance, Payroll or Documents appears in the calendar with
 * no copying. Used by the assistant's my_schedule and reusable by a future
 * calendar page.
 */
class CalendarFeedService
{
    public function __construct(private WorkingDayService $workingDays) {}

    /**
     * @return array<int, array{layer:string, date:string, label:string, detail:string}>
     *   Ordered by date. Sensitive items are already masked: leave is the
     *   generic word "Leave", never a type; document expiries are own-only.
     */
    public function for(User $user, Carbon $from, Carbon $to): array
    {
        $from = $from->copy()->startOfDay();
        $to = $to->copy()->endOfDay();
        $items = [];
        $emp = Employee::withoutGlobalScope('branch')->where('user_id', $user->id)->first();

        // Meetings — the only layer the calendar module owns.
        Meeting::with('organizer:id,name')
            ->whereBetween('meeting_date', [$from->toDateString(), $to->toDateString()])
            ->where(fn ($q) => $q->where('organizer_user_id', $user->id)
                ->orWhereHas('attendees', fn ($q2) => $q2->where('users.id', $user->id)))
            ->whereNotIn('status', ['cancelled'])
            ->get()->each(function ($m) use (&$items) {
                $items[] = [
                    'layer' => 'meeting',
                    'date' => $m->meeting_date->toDateString(),
                    'label' => strip_tags((string) $m->title),
                    'detail' => substr((string) $m->start_time, 0, 5) . '–' . substr((string) $m->end_time, 0, 5)
                        . ($m->location ? ' · ' . strip_tags((string) $m->location) : ''),
                ];
            });

        // Holidays / closures — read for everyone.
        Holiday::active()->whereBetween('holiday_date', [$from->toDateString(), $to->toDateString()])
            ->get()->each(function ($h) use (&$items) {
                $items[] = [
                    'layer' => 'holiday', 'date' => $h->holiday_date->toDateString(),
                    'label' => $h->name, 'detail' => $h->is_recurring ? 'every year' : 'holiday',
                ];
            });

        // Own approved leave — generic label, never a leave type.
        if ($emp) {
            LeaveRequest::withoutGlobalScope('branch')->where('employee_id', $emp->id)
                ->where('status', 'approved')
                ->where('start_date', '<=', $to->toDateString())->where('end_date', '>=', $from->toDateString())
                ->get(['start_date', 'end_date'])->each(function ($l) use (&$items, $from, $to) {
                    foreach (CarbonPeriod::create(max($l->start_date, $from), min($l->end_date, $to)) as $d) {
                        $items[] = ['layer' => 'leave', 'date' => $d->toDateString(), 'label' => __('Leave'), 'detail' => 'approved'];
                    }
                });

            // Rest days — days the employee isn't rostered (shift-aware).
            foreach (CarbonPeriod::create($from, $to) as $d) {
                if (! $this->workingDays->isWorkingDay($emp, $d)) {
                    $items[] = ['layer' => 'rest_day', 'date' => $d->toDateString(), 'label' => __('Rest day'), 'detail' => 'not scheduled'];
                }
            }

            // Own document expiries — the expiry lives on the current
            // version; reminders for the owner only.
            if ($emp->id) {
                EmployeeDocument::withoutGlobalScope('branch')
                    ->where('employee_id', $emp->id)
                    ->whereNotNull('current_version_id')
                    ->whereNotIn('status', ['rejected', 'archived'])
                    ->with('currentVersion:id,employee_document_id,expiry_date', 'documentType:id,name')
                    ->get()
                    ->filter(fn ($doc) => $doc->currentVersion?->expiry_date
                        && $doc->currentVersion->expiry_date->between($from, $to))
                    ->each(function ($doc) use (&$items) {
                        $items[] = [
                            'layer' => 'document_expiry',
                            'date' => $doc->currentVersion->expiry_date->toDateString(),
                            'label' => ($doc->documentType?->name ?? 'Document') . ' expires',
                            'detail' => 'renew in Documents',
                        ];
                    });
            }
        }

        // Payroll periods — read-only ranges; the schema has no pay-date
        // field, so the period itself is the item.
        PayrollPeriod::where('start_date', '<=', $to->toDateString())
            ->where('end_date', '>=', $from->toDateString())
            ->get()->each(function ($p) use (&$items) {
                $items[] = [
                    'layer' => 'payroll', 'date' => $p->start_date->toDateString(),
                    'label' => __('Payroll period'), 'detail' => $p->start_date->toDateString() . ' → ' . $p->end_date->toDateString(),
                ];
            });

        usort($items, fn ($a, $b) => $a['date'] <=> $b['date']);

        return $items;
    }
}
