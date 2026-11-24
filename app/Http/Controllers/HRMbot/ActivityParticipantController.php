<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\AwardsActivityPoints;

use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityParticipant;
use App\Models\HRMbot\AuditLog;
use App\Notifications\ActivityPublishedNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ActivityParticipantController extends Controller
{
    use AwardsActivityPoints;

    public function index(Activity $activity): JsonResponse
    {
        $participants = $activity->participants()
            ->with('user.department')
            ->orderByRaw("CASE rsvp_status WHEN 'Attending' THEN 0 WHEN 'Interested' THEN 1 WHEN 'Waitlisted' THEN 2 WHEN 'Declined' THEN 3 ELSE 4 END")
            ->orderBy('id')
            ->get();

        return response()->json(['data' => $participants]);
    }

    public function rsvp(Request $request, Activity $activity): JsonResponse
    {
        if (!in_array($activity->status, ['Published', 'Ongoing'], true)) {
            return response()->json(['message' => __('RSVPs are only open for published activities.')], 422);
        }

        $validated = $request->validate([
            'rsvp_status' => ['required', Rule::in(['Attending', 'Declined', 'Waitlisted', 'Interested'])],
            'dietary_or_special_notes' => ['nullable', 'string', 'max:2000'],
            'plus_ones' => ['nullable', 'integer', 'min:0', 'max:5'],
        ]);

        $userId = Auth::id();

        [$participant, $promoted] = DB::transaction(function () use ($activity, $validated, $userId) {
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

            // Ticket validity follows the RSVP: invited (Interested) and
            // confirmed (Attending) participants hold a scannable hash;
            // Declined/Waitlisted drop it so a stale QR can't scan past
            // capacity. A later flip back regenerates a fresh hash.
            if (in_array($rsvpStatus, ['Attending', 'Interested'], true)) {
                $ticketHash = $participant?->ticket_hash
                    ?? hash('sha256', $activity->id . $userId . time() . Str::random(16));
            } else {
                $ticketHash = null;
            }

            $wasAttending = $participant?->rsvp_status === 'Attending';
            $oldValues = $participant?->getAttributes();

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
                $this->awardPoints($userId, $activity, 10, 'rsvp_attending');
            }

            $this->logAudit('rsvp_updated', $participant, $oldValues, $participant->fresh()->getAttributes(),
                "RSVP set to {$rsvpStatus} for \"{$activity->title}\"");

            $promoted = null;
            if ($wasAttending && $rsvpStatus !== 'Attending') {
                $promoted = $activity->promoteNextWaitlisted($userId);
                $this->auditPromotion($promoted, $activity);
            }

            return [$participant, $promoted];
        });

        // Notify after commit — a rolled-back promotion must not email.
        $promoted?->user?->notify(new ActivityPublishedNotification(
            $activity,
            ticketHash: $promoted->ticket_hash,
            promoted: true,
        ));

        return response()->json([
            'message' => __('RSVP updated successfully'),
            'data' => $participant->fresh(['user']),
        ]);
    }

    public function updateRsvp(Request $request, ActivityParticipant $participant): JsonResponse
    {
        $validated = $request->validate([
            'rsvp_status' => ['required', Rule::in(['Attending', 'Declined', 'Waitlisted', 'Interested'])],
        ]);

        $activity = $participant->activity;

        $promoted = DB::transaction(function () use ($participant, $validated, $activity) {
            $wasAttending = $participant->rsvp_status === 'Attending';
            $oldValues = $participant->getAttributes();

            $participant->update(['rsvp_status' => $validated['rsvp_status']]);

            if (in_array($validated['rsvp_status'], ['Attending', 'Interested'], true)) {
                if (!$participant->ticket_hash) {
                    $participant->update([
                        'ticket_hash' => hash('sha256', $participant->activity_id . $participant->user_id . time() . Str::random(16)),
                    ]);
                }
            } else {
                $participant->update(['ticket_hash' => null]);
            }

            $this->logAudit('rsvp_updated', $participant, $oldValues, $participant->fresh()->getAttributes(),
                "RSVP set to {$validated['rsvp_status']} by admin");

            $promoted = null;
            if ($wasAttending && $validated['rsvp_status'] !== 'Attending') {
                $promoted = $activity->promoteNextWaitlisted($participant->user_id);
                $this->auditPromotion($promoted, $activity);
            }

            return $promoted;
        });

        $promoted?->user?->notify(new ActivityPublishedNotification(
            $activity,
            ticketHash: $promoted->ticket_hash,
            promoted: true,
        ));

        return response()->json([
            'message' => __('Participant RSVP updated'),
            'data' => $participant->fresh(['user']),
        ]);
    }

    public function promoteFromWaitlist(Activity $activity): JsonResponse
    {
        if (!$activity->participants()->where('rsvp_status', 'Waitlisted')->exists()) {
            return response()->json(['message' => __('No waitlisted participants to promote.')], 404);
        }

        if ($activity->max_capacity
            && $activity->participants()->where('rsvp_status', 'Attending')->count() >= $activity->max_capacity) {
            return response()->json(['message' => __('Capacity is full.')], 422);
        }

        $waitlisted = DB::transaction(function () use ($activity) {
            $waitlisted = $activity->promoteNextWaitlisted();
            $this->auditPromotion($waitlisted, $activity);
            return $waitlisted;
        });

        $waitlisted?->user?->notify(new ActivityPublishedNotification(
            $activity,
            ticketHash: $waitlisted->ticket_hash,
            promoted: true,
        ));

        return response()->json([
            'message' => __('Participant promoted from waitlist'),
            'data' => $waitlisted->fresh(['user']),
        ]);
    }

    private function auditPromotion(?ActivityParticipant $promoted, Activity $activity): void
    {
        if (!$promoted) {
            return;
        }

        $this->logAudit('promoted', $promoted, null, $promoted->fresh()->getAttributes(),
            "Promoted \"{$promoted->user?->name}\" from waitlist for \"{$activity->title}\"");
    }

    private function logAudit(string $action, ActivityParticipant $participant, ?array $oldValues, ?array $newValues, ?string $description = null): void
    {
        // The ticket hash is a scannable credential — masked like device
        // API keys so the audit trail never stores it.
        $mask = static function (?array $values): ?array {
            if ($values !== null && array_key_exists('ticket_hash', $values)) {
                $values['ticket_hash'] = $values['ticket_hash'] === null ? null : '***';
            }
            return $values;
        };

        AuditLog::create([
            'company_id' => $participant->company_id ?? session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'activity_participant',
            'action' => $action,
            'subject_type' => 'ActivityParticipant',
            'subject_id' => $participant->id,
            'subject_name' => $participant->user?->name ?? "user #{$participant->user_id}",
            'description' => $description ?? "{$action} participant for activity #{$participant->activity_id}",
            'old_values' => $mask($oldValues),
            'new_values' => $mask($newValues),
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
