<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AwardsActivityPoints;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\Payslip;
use App\Models\HRMbot\PayrollPeriod;
use App\Models\HRMbot\LeaveBalance;
use App\Models\HRMbot\LeaveRequest;
use App\Models\HRMbot\LeaveType;
use App\Services\HRMbot\WorkingDayService;
use App\Models\HRMbot\EmployeeAllowance;
use App\Models\HRMbot\EmployeeDeduction;
use App\Models\HRMbot\Deduction;
use App\Models\HRMbot\Meeting;
use App\Models\HRMbot\AdvanceSalaryRequest;
use App\Services\HRMbot\AdvanceSalaryService;
use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityParticipant;
use App\Models\HRMbot\ActivityMedia;
use App\Models\HRMbot\ActivityFeedback;
use App\Models\HRMbot\ActivityBadge;
use App\Models\HRMbot\ActivityUserBadge;
use App\Models\HRMbot\ActivityUserPoint;
use App\Models\HRMbot\AuditLog;
use App\Notifications\ActivityPublishedNotification;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class EmployeeSelfServiceController extends Controller
{
    use AwardsActivityPoints;

    public function __construct(protected WorkingDayService $workingDays) {}

    private function getEmployee(): ?Employee
    {
        return Employee::where('user_id', Auth::id())->first();
    }

    public function profile(): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $employee->load(['department', 'user']);

        return response()->json(['data' => $employee]);
    }

    public function payslips(): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $payslips = Payslip::where('employee_id', $employee->id)
            ->with(['payrollPeriod', 'items'])
            ->orderBy('pay_date', 'desc')
            ->get();

        return response()->json(['data' => $payslips]);
    }

    public function payslipShow($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $payslip = Payslip::where('employee_id', $employee->id)
            ->where('id', $id)
            ->with(['payrollPeriod', 'items'])
            ->first();

        if (!$payslip) {
            return response()->json(['message' => 'Payslip not found.'], 404);
        }

        return response()->json(['data' => $payslip]);
    }

    public function leaveBalances(): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $balances = LeaveBalance::where('employee_id', $employee->id)
            ->with('leaveType')
            ->orderBy('year', 'desc')
            ->get();

        return response()->json(['data' => $balances]);
    }

    public function leaveRequests(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $requests = LeaveRequest::where('employee_id', $employee->id)
            ->with(['leaveType', 'approver'])
            ->when($request->filled('from_date'), fn ($q) => $q->whereDate('end_date', '>=', $request->input('from_date')))
            ->when($request->filled('to_date'), fn ($q) => $q->whereDate('start_date', '<=', $request->input('to_date')))
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['data' => $requests]);
    }

    /**
     * Working-day count for the self-service form's live counter —
     * self-scoped (the logged-in employee), same engine as the submit.
     */
    public function leaveRequestWorkingDays(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $validated = $request->validate([
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'day_part' => ['nullable', Rule::in(['full', 'first_half', 'second_half'])],
        ]);

        $dayPart = $validated['day_part'] ?? 'full';
        $startDate = Carbon::parse($validated['start_date']);
        $endDate = Carbon::parse($validated['end_date']);

        if ($dayPart !== 'full' && !$startDate->isSameDay($endDate)) {
            return response()->json([
                'message' => 'A half-day request must be a single date.',
            ], 422);
        }

        $days = $this->workingDays->workingDaysBetween($employee, $startDate, $endDate);

        return response()->json([
            'data' => [
                'working_days' => $dayPart !== 'full' ? $days / 2 : $days,
                'calendar_days' => (int) $startDate->diffInDays($endDate) + 1,
            ],
        ]);
    }

    public function storeLeaveRequest(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $validated = $request->validate([
            'leave_type_id' => ['required', \App\Support\TenantRule::exists('leave_types')],
            'start_date' => ['required', 'date'],
            'end_date' => ['required', 'date', 'after_or_equal:start_date'],
            'day_part' => ['nullable', Rule::in(['full', 'first_half', 'second_half'])],
            'reason' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);

        $dayPart = $validated['day_part'] ?? 'full';

        $leaveType = LeaveType::findOrFail($validated['leave_type_id']);
        if ($leaveType->status !== 'active') {
            return response()->json([
                'message' => "Leave type \"{$leaveType->name}\" is inactive and cannot be requested.",
            ], 422);
        }

        $startDate = Carbon::parse($validated['start_date']);
        $endDate = Carbon::parse($validated['end_date']);

        if ($dayPart !== 'full' && !$startDate->isSameDay($endDate)) {
            return response()->json([
                'message' => 'A half-day request must be a single date — set Start and End to the same day.',
            ], 422);
        }

        // Split at year boundaries — each segment draws from its own
        // year's balance (same rule as the admin submit).
        $segments = $this->workingDays->splitByYear($employee, $startDate, $endDate);
        if (empty($segments)) {
            return response()->json([
                'message' => 'The selected date range contains no working days for your schedule.',
            ], 422);
        }

        // Check available balance (remaining - pending) per segment year
        foreach ($segments as $segment) {
            $segDays = $dayPart !== 'full' ? $segment['days'] / 2 : $segment['days'];
            $balance = LeaveBalance::where('employee_id', $employee->id)
                ->where('leave_type_id', $validated['leave_type_id'])
                ->where('year', $segment['year'])
                ->first();

            if (!$balance) {
                return response()->json([
                    'message' => sprintf(
                        'No leave balance allocated for this leave type in %d. Please contact HR.',
                        $segment['year'],
                    ),
                ], 422);
            }

            $available = $balance->available_days;
            if ($segDays > $available) {
                return response()->json([
                    'message' => sprintf(
                        'Requested %s days in %d but only %s days available (allocated %s + carried forward %s - used %s - pending %s).',
                        number_format($segDays, 1),
                        $segment['year'],
                        number_format($available, 1),
                        number_format((float) $balance->allocated_days, 1),
                        number_format((float) $balance->carried_forward_days, 1),
                        number_format((float) $balance->used_days, 1),
                        number_format((float) $balance->pending_days, 1),
                    ),
                ], 422);
            }
        }

        $created = \Illuminate\Support\Facades\DB::transaction(function () use ($employee, $validated, $segments, $dayPart) {
            return collect($segments)->map(function ($segment) use ($employee, $validated, $dayPart) {
                $segDays = $dayPart !== 'full' ? $segment['days'] / 2 : $segment['days'];
                $request = LeaveRequest::create([
                    'employee_id' => $employee->id,
                    'leave_type_id' => $validated['leave_type_id'],
                    'branch_id' => $employee->branch_id,
                    'start_date' => $segment['start']->toDateString(),
                    'end_date' => $segment['end']->toDateString(),
                    'total_days' => $segDays,
                    'day_part' => $dayPart,
                    'reason' => $validated['reason'] ?? null,
                    'notes' => $validated['notes'] ?? null,
                    'status' => 'pending',
                ]);

                // Audited the same as an admin submission — inside the
                // transaction so the row and its trail commit or roll
                // back together.
                AuditLog::create([
                    'company_id' => $request->company_id ?? session('current_company_id'),
                    'user_id' => Auth::id(),
                    'module' => 'leave_request',
                    'action' => 'created',
                    'subject_type' => 'LeaveRequest',
                    'subject_id' => $request->id,
                    'subject_name' => $employee->name,
                    'description' => sprintf('Submitted leave request for "%s" via self-service', $employee->name),
                    'new_values' => $request->getAttributes(),
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                return $request;
            });
        });

        $created->each->load(['leaveType', 'approver']);

        return response()->json([
            'message' => $created->count() > 1
                ? sprintf(
                    'Leave request submitted — split into %d year segments (each draws from its own year\'s balance).',
                    $created->count(),
                )
                : 'Leave request submitted successfully',
            'data' => $created->count() === 1 ? $created->first() : $created->values(),
        ], 201);
    }

    public function allowances(): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $allowances = EmployeeAllowance::where('employee_id', $employee->id)
            ->with('allowance')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['data' => $allowances]);
    }

    public function deductions(): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $deductions = EmployeeDeduction::where('employee_id', $employee->id)
            ->with('deduction')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json(['data' => $deductions]);
    }

    public function meetings(Request $request): JsonResponse
    {
        $userId = Auth::id();

        $query = Meeting::where(function ($q) use ($userId) {
            $q->where('organizer_user_id', $userId)
              ->orWhereHas('attendees', function ($q2) use ($userId) {
                  $q2->where('users.id', $userId);
              });
        })->with(['organizer', 'creator', 'updater', 'attendees']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('from')) {
            $query->whereDate('meeting_date', '>=', $request->from);
        }

        if ($request->filled('to')) {
            $query->whereDate('meeting_date', '<=', $request->to);
        }

        $meetings = $query
            ->orderByDesc('meeting_date')
            ->orderBy('start_time')
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => $meetings]);
    }

    public function meetingShow($id): JsonResponse
    {
        $userId = Auth::id();

        $meeting = Meeting::where('id', $id)
            ->where(function ($q) use ($userId) {
                $q->where('organizer_user_id', $userId)
                  ->orWhereHas('attendees', function ($q2) use ($userId) {
                      $q2->where('users.id', $userId);
                  });
            })
            ->with(['organizer', 'creator', 'updater', 'attendees'])
            ->first();

        if (!$meeting) {
            return response()->json(['message' => 'Meeting not found.'], 404);
        }

        return response()->json([
            'data' => $meeting,
            'my_attendance' => $meeting->attendees->firstWhere('id', $userId)?->pivot,
        ]);
    }

    public function meetingRsvp(Request $request, $id): JsonResponse
    {
        $validated = $request->validate([
            'rsvp_status' => ['required', 'in:accepted,declined'],
        ]);

        $userId = Auth::id();

        $meeting = Meeting::whereKey($id)
            ->whereHas('attendees', function ($q) use ($userId) {
                $q->where('users.id', $userId);
            })
            ->first();

        if (!$meeting) {
            return response()->json(['message' => 'You are not an attendee of this meeting.'], 403);
        }

        if (in_array($meeting->status, ['cancelled', 'completed'], true)) {
            return response()->json(['message' => "Cannot respond to a {$meeting->status} meeting."], 422);
        }

        $oldStatus = $meeting->attendees()->where('users.id', $userId)->first()?->pivot?->rsvp_status;

        \Illuminate\Support\Facades\DB::transaction(function () use ($meeting, $userId, $validated, $oldStatus) {
            $meeting->attendees()->updateExistingPivot($userId, [
                'rsvp_status' => $validated['rsvp_status'],
            ]);

            AuditLog::create([
                'company_id' => $meeting->company_id ?? session('current_company_id'),
                'user_id' => $userId,
                'module' => 'meeting',
                'action' => 'updated',
                'subject_type' => 'Meeting',
                'subject_id' => $meeting->id,
                'subject_name' => $meeting->title,
                'description' => "Responded {$validated['rsvp_status']} to meeting \"{$meeting->title}\" via self-service",
                'old_values' => ['rsvp_status' => $oldStatus],
                'new_values' => ['rsvp_status' => $validated['rsvp_status']],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        });

        return response()->json([
            'message' => 'RSVP updated successfully',
            'data' => $meeting->attendees()->where('users.id', $userId)->first()?->pivot,
        ]);
    }

    public function advanceSalaryRequests(): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $requests = AdvanceSalaryRequest::where('employee_id', $employee->id)
            ->orderByDesc('created_at')
            ->get();

        return response()->json(['data' => $requests]);
    }

    public function storeAdvanceSalaryRequest(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => 'Employee record not found.'], 404);
        }

        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'currency_code' => ['required', 'string', 'size:3', ...\App\Support\TenantRule::currencyCode()],
            'reason' => ['required', 'string', 'max:500'],
            'requested_month' => ['required', 'string', 'regex:/^\d{4}-\d{2}$/'],
            'installments' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        $installments = (int) ($validated['installments'] ?? 1);

        $existing = AdvanceSalaryRequest::where('employee_id', $employee->id)
            ->where('requested_month', $validated['requested_month'])
            ->whereIn('status', ['pending', 'stalled'])
            ->exists();

        if ($existing) {
            return response()->json([
                'message' => 'You already have a pending advance salary request for this month.',
            ], 422);
        }

        $advanceService = app(AdvanceSalaryService::class);
        $availableNet = $advanceService->availableNetSalary($employee, $validated['requested_month'], $validated['currency_code']);

        // The cap applies to each monthly installment — spreading repayment
        // over months is what lets a larger advance fit the net-salary limit.
        $installmentAmount = $advanceService->splitInstallments((float) $validated['amount'], $installments)[0];

        if ($installmentAmount > $availableNet) {
            return response()->json([
                'message' => sprintf(
                    'The monthly installment (%.2f %s) exceeds your available net salary for this month (%.2f %s). Please reduce the amount or spread it over more months.',
                    $installmentAmount,
                    $validated['currency_code'],
                    $availableNet,
                    $validated['currency_code']
                ),
            ], 422);
        }

        $advanceRequest = \Illuminate\Support\Facades\DB::transaction(function () use ($validated, $employee, $installments) {
            $advanceRequest = AdvanceSalaryRequest::create([
                'company_id' => $employee->company_id,
                'employee_id' => $employee->id,
                'amount' => $validated['amount'],
                'currency_code' => $validated['currency_code'],
                'reason' => $validated['reason'],
                'requested_month' => $validated['requested_month'],
                'installments' => $installments,
                'status' => 'pending',
            ]);

            AuditLog::create([
                'company_id' => $advanceRequest->company_id ?? session('current_company_id'),
                'user_id' => Auth::id(),
                'module' => 'advance_salary',
                'action' => 'created',
                'subject_type' => 'AdvanceSalaryRequest',
                'subject_id' => $advanceRequest->id,
                'subject_name' => $employee->name,
                'description' => sprintf('Submitted advance salary request for "%s" via self-service', $employee->name),
                'new_values' => $advanceRequest->getAttributes(),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $advanceRequest;
        });

        return response()->json([
            'message' => 'Advance salary request submitted successfully',
            'data' => $advanceRequest,
        ], 201);
    }

    public function activities(): JsonResponse
    {
        $activities = Activity::with(['organizer', 'participants' => function ($q) {
            $q->where('user_id', Auth::id());
        }])
            ->whereIn('status', ['Published', 'Ongoing', 'Completed'])
            ->orderByDesc('start_datetime')
            ->get();

        return response()->json(['data' => $activities]);
    }

    public function activityShow($id): JsonResponse
    {
        // Same status scope as the portal list — deep links to Draft or
        // Cancelled activities 404 instead of exposing them.
        $activity = Activity::with(['organizer', 'participants.user', 'media.uploader', 'feedback'])
            ->whereIn('status', ['Published', 'Ongoing', 'Completed'])
            ->findOrFail($id);

        $myParticipant = $activity->participants->firstWhere('user_id', Auth::id());
        $myFeedback = $activity->feedback->firstWhere('user_id', Auth::id());

        $activity->feedback->each->maskIfAnonymous();

        return response()->json([
            'data' => $activity,
            'my_participant' => $myParticipant,
            'my_feedback' => $myFeedback,
        ]);
    }

    public function activityRsvp(Request $request, $id): JsonResponse
    {
        $activity = Activity::findOrFail($id);

        if (!in_array($activity->status, ['Published', 'Ongoing'], true)) {
            return response()->json(['message' => 'RSVPs are only open for published activities.'], 422);
        }

        $validated = $request->validate([
            'rsvp_status' => ['required', 'in:Attending,Declined,Waitlisted,Interested'],
            'dietary_or_special_notes' => ['nullable', 'string'],
            'plus_ones' => ['nullable', 'integer', 'min:0', 'max:5'],
        ]);

        $userId = Auth::id();
        $participant = $activity->participants()->where('user_id', $userId)->first();

        $rsvpStatus = $validated['rsvp_status'];

        if ($rsvpStatus === 'Attending' && $activity->max_capacity) {
            $attendingCount = $activity->participants()
                ->where('rsvp_status', 'Attending')
                ->where('user_id', '!=', $userId)
                ->count();

            if ($attendingCount >= $activity->max_capacity) {
                $rsvpStatus = 'Waitlisted';
            }
        }

        // Ticket validity follows the RSVP: Interested/Attending hold a
        // scannable hash; Declined/Waitlisted drop it (a stale QR must not
        // scan past capacity). Flipping back regenerates a fresh hash.
        if (in_array($rsvpStatus, ['Attending', 'Interested'], true)) {
            $ticketHash = $participant?->ticket_hash
                ?? hash('sha256', $activity->id . $userId . time() . Str::random(16));
        } else {
            $ticketHash = null;
        }

        $wasAttending = $participant?->rsvp_status === 'Attending';
        $oldValues = $participant?->getAttributes();
        $wasNew = $participant === null;
        $promoted = null;

        \Illuminate\Support\Facades\DB::transaction(function () use (
            $activity, $userId, $rsvpStatus, $validated, $ticketHash,
            $wasAttending, $oldValues, $wasNew, &$participant, &$promoted
        ) {
            if ($participant) {
                $participant->update([
                    'rsvp_status' => $rsvpStatus,
                    'dietary_or_special_notes' => $validated['dietary_or_special_notes'] ?? $participant->dietary_or_special_notes,
                    'plus_ones' => $validated['plus_ones'] ?? $participant->plus_ones,
                    'ticket_hash' => $ticketHash,
                ]);
            } else {
                $participant = ActivityParticipant::create([
                    'activity_id' => $activity->id,
                    'user_id' => $userId,
                    'company_id' => $activity->company_id,
                    'branch_id' => $activity->branch_id,
                    'rsvp_status' => $rsvpStatus,
                    'dietary_or_special_notes' => $validated['dietary_or_special_notes'] ?? null,
                    'plus_ones' => $validated['plus_ones'] ?? 0,
                    'ticket_hash' => $ticketHash,
                ]);
            }

            if ($rsvpStatus === 'Attending') {
                $this->awardPoints($userId, $activity, 10);
            }

            if ($wasAttending && $rsvpStatus !== 'Attending') {
                $promoted = $activity->promoteNextWaitlisted($userId);
            }

            // The ticket hash is a scannable credential — keep it out of the
            // audit snapshot the same way device API keys are masked.
            $newValues = $participant->fresh()->getAttributes();
            $maskedOld = $oldValues;
            if ($maskedOld !== null) {
                $maskedOld['ticket_hash'] = isset($maskedOld['ticket_hash']) ? '***' : null;
            }
            if (isset($newValues['ticket_hash'])) {
                $newValues['ticket_hash'] = '***';
            }

            AuditLog::create([
                'company_id' => $participant->company_id ?? session('current_company_id'),
                'user_id' => $userId,
                'module' => 'activity',
                'action' => $wasNew ? 'created' : 'updated',
                'subject_type' => 'ActivityParticipant',
                'subject_id' => $participant->id,
                'subject_name' => Auth::user()?->name,
                'description' => "RSVP'd {$rsvpStatus} to activity \"{$activity->title}\" via self-service",
                'old_values' => $maskedOld,
                'new_values' => $newValues,
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
        });

        $promoted?->user?->notify(new ActivityPublishedNotification(
            $activity,
            ticketHash: $promoted->ticket_hash,
            promoted: true,
        ));

        return response()->json([
            'message' => 'RSVP updated successfully',
            'data' => $participant->fresh(['user']),
        ]);
    }

    public function activityFeedback(Request $request, $id): JsonResponse
    {
        $activity = Activity::findOrFail($id);

        if ($activity->status !== 'Completed') {
            return response()->json(['message' => 'Feedback can only be submitted for completed activities.'], 422);
        }

        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comments' => ['nullable', 'string'],
            'is_anonymous' => ['nullable', 'boolean'],
        ]);

        // One feedback per user — named or anonymous. Anonymity is stored
        // on the row and masked at serialization, not by losing user_id.
        $userId = Auth::id();

        $existing = $activity->feedback()->where('user_id', $userId)->first();
        if ($existing) {
            return response()->json(['message' => 'You have already submitted feedback for this activity.'], 422);
        }

        $feedback = \Illuminate\Support\Facades\DB::transaction(function () use ($activity, $userId, $validated) {
            $feedback = ActivityFeedback::create([
                'activity_id' => $activity->id,
                'user_id' => $userId,
                'company_id' => $activity->company_id,
                'branch_id' => $activity->branch_id,
                'rating' => $validated['rating'],
                'comments' => $validated['comments'] ?? null,
                'is_anonymous' => $validated['is_anonymous'] ?? false,
                'submitted_at' => now(),
            ]);

            $this->awardPoints($userId, $activity, 5);

            AuditLog::create([
                'company_id' => $activity->company_id ?? session('current_company_id'),
                'user_id' => $userId,
                'module' => 'activity',
                'action' => 'created',
                'subject_type' => 'ActivityFeedback',
                'subject_id' => $feedback->id,
                'subject_name' => $activity->title,
                'description' => "Submitted feedback for activity \"{$activity->title}\" via self-service",
                'new_values' => $feedback->getAttributes(),
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);

            return $feedback;
        });

        return response()->json([
            'message' => 'Feedback submitted successfully',
            'data' => $feedback,
        ], 201);
    }

    public function activityMediaUpload(Request $request, $id): JsonResponse
    {
        $activity = Activity::findOrFail($id);

        if (!in_array($activity->status, ['Published', 'Ongoing'], true)) {
            return response()->json(['message' => 'Media uploads are only open for published activities.'], 422);
        }

        $validated = $request->validate([
            'file' => [
                'required', 'file', 'max:51200',
                Rule::when($request->input('media_type') === 'Image', ['mimes:jpg,jpeg,png,gif,webp']),
                Rule::when($request->input('media_type') === 'Video', ['mimes:mp4,m4v,mov,webm']),
                Rule::when($request->input('media_type') === 'Document', ['mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,csv']),
            ],
            'media_type' => ['required', 'in:Image,Video,Document'],
            'caption' => ['nullable', 'string', 'max:255'],
        ]);

        $path = $request->file('file')->store('activity-media', 'public');
        $url = Storage::disk('public')->url($path);

        try {
            $media = \Illuminate\Support\Facades\DB::transaction(function () use ($activity, $validated, $url) {
                $media = ActivityMedia::create([
                    'activity_id' => $activity->id,
                    'uploader_id' => Auth::id(),
                    'company_id' => $activity->company_id,
                    'branch_id' => $activity->branch_id,
                    'media_type' => $validated['media_type'],
                    'file_url' => $url,
                    'caption' => $validated['caption'] ?? null,
                    'is_approved' => true,
                ]);

                $this->awardPoints(Auth::id(), $activity, 5);

                AuditLog::create([
                    'company_id' => $activity->company_id ?? session('current_company_id'),
                    'user_id' => Auth::id(),
                    'module' => 'activity',
                    'action' => 'created',
                    'subject_type' => 'ActivityMedia',
                    'subject_id' => $media->id,
                    'subject_name' => $activity->title,
                    'description' => "Uploaded media to activity \"{$activity->title}\" via self-service",
                    'new_values' => $media->getAttributes(),
                    'ip_address' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ]);

                return $media;
            });
        } catch (\Throwable $e) {
            // DB commit failed — drop the orphaned file so storage and the
            // media table can't drift apart.
            Storage::disk('public')->delete($path);
            throw $e;
        }

        return response()->json([
            'message' => 'Media uploaded successfully',
            'data' => $media->fresh(['uploader']),
        ], 201);
    }

    public function activityBadges(): JsonResponse
    {
        $userId = Auth::id();

        $userBadges = ActivityUserBadge::with(['badge', 'activity'])
            ->where('user_id', $userId)
            ->orderByDesc('awarded_at')
            ->get();

        // Total = badge-award bonus points + the per-activity engagement
        // wallet that awardPoints writes to.
        $totalPoints = $userBadges->sum('engagement_points')
            + ActivityUserPoint::where('user_id', $userId)->sum('points');

        return response()->json([
            'data' => [
                'badges' => $userBadges,
                'total_points' => $totalPoints,
                'badge_count' => $userBadges->unique('badge_id')->count(),
            ],
        ]);
    }
}
