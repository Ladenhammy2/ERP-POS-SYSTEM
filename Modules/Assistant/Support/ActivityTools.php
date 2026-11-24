<?php

namespace Modules\Assistant\Support;

use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityBadge;
use App\Models\HRMbot\ActivityMedia;
use App\Models\HRMbot\ActivityParticipant;
use App\Models\HRMbot\Department;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Activity tools — the full Activities + Badge Management pages and the
 * employee self-service activity portal, replayed through the real
 * controllers so audience gating, the capacity/waitlist engine, ticket
 * credentials, moderation, engagement points, notifications and audit
 * rows behave identically to the UI.
 *
 *   DRAFT ──publish──▶ PUBLISHED ──▶ ONGOING ──▶ COMPLETED
 *      │                 │ invites every audience member + notifies
 *      └──edit──────────┴──cancel──▶ CANCELLED
 *
 * SELF-SERVICE (own data, audience-gated — mirrors api/self/activities/*):
 * my_activities, my_activity, rsvp_activity (one step — own row, like a
 * meeting RSVP), submit_activity_feedback (one per person, completed
 * only), my_activity_badges.
 *
 * STAFF (permission-gated — mirrors api/activities*):
 * activities / get_activity / activity_participants / activity_feedback /
 * activity_media / activity_badges / activity_analytics for reads;
 * create/update/publish/cancel/delete_activity, check_in_activity,
 * manual_check_in_activity, update_participant_rsvp, promote_waitlisted,
 * approve/delete_activity_media, create/update/delete_activity_badge,
 * award_activity_badge for writes — every write previews first with a
 * one-time confirm_token.
 *
 * Media files never travel through chat — uploads happen on the page;
 * the assistant lists, approves and deletes media records only.
 */
trait ActivityTools
{
    private const ACTIVITY_CATEGORIES = ['TeamBuilding', 'Wellness', 'CSR', 'Social', 'Workshop', 'Training'];
    private const ACTIVITY_LOCATION_TYPES = ['InPerson', 'Virtual', 'Hybrid'];
    private const ACTIVITY_STATUSES = ['Draft', 'Published', 'Ongoing', 'Completed', 'Cancelled'];
    private const ACTIVITY_RSVP = ['Interested', 'Attending', 'Declined', 'Waitlisted'];

    private const ACTIVITY_TOOLS = [
        // ---- Self-service (own audience — no extra permission) ----------
        'my_activities' => [
            'description' => "The signed-in employee's visible company activities — the ones they are invited to or that are open to their department/the whole company (published, ongoing and completed only — drafts and cancelled ones are invisible to staff, same as the portal). Shows title, category, when/where, and the caller's own RSVP.",
            'parameters' => [
                'page' => ['type' => 'integer', 'minimum' => 1],
                'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
            ],
            'module' => 'HRM',
            'handler' => 't_my_activities',
        ],
        'my_activity' => [
            'description' => "One activity as the signed-in employee's portal shows it — full details, the attending count, the caller's own RSVP row and check-in code, media, feedback (anonymous stays anonymous), and their own feedback if submitted. Budget/cost figures appear ONLY when the caller is the organizer. Activities outside the caller's audience answer as not found — same as the portal.",
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true, 'description' => 'Activity title or id'],
            ],
            'module' => 'HRM',
            'handler' => 't_my_activity',
        ],
        'rsvp_activity' => [
            'description' => "Record the SIGNED-IN user's own RSVP to an activity — attending | interested | declined | waitlisted, optional plus-ones (0–5) and dietary/special notes. One step like a meeting RSVP — it changes only the caller's own row. The backend enforces: RSVPs open only for published/ongoing activities, the deadline locks late responses, 'attending' over capacity lands on the waitlist automatically, and freeing a seat promotes the next fitting waitlisted person (they are notified). Cannot RSVP for anyone else — staff use update_participant_rsvp.",
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'rsvp' => ['type' => 'string', 'required' => true, 'description' => 'attending | interested | declined | waitlisted'],
                'plus_ones' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 5, 'description' => 'Guests the attendee brings — each consumes a seat'],
                'notes' => ['type' => 'string', 'description' => 'Dietary or special requirements'],
            ],
            'module' => 'HRM',
            'handler' => 't_rsvp_activity',
        ],
        'submit_activity_feedback' => [
            'description' => "Submit the signed-in user's feedback on a COMPLETED activity — rating 1–5, optional comments, optional anonymous flag (the name is then masked everywhere, even to staff). One feedback per person per activity, enforced by the backend. Preview → confirm_token → submitted once.",
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'rating' => ['type' => 'integer', 'required' => true, 'minimum' => 1, 'maximum' => 5],
                'comments' => ['type' => 'string'],
                'anonymous' => ['type' => 'boolean', 'description' => 'Hide the reviewer name from everyone'],
                'confirm_token' => ['type' => 'string'],
            ],
            'module' => 'HRM',
            'handler' => 't_submit_activity_feedback',
        ],
        'my_activity_badges' => [
            'description' => "The signed-in user's activity badges and engagement points — every badge earned, which activity it came from, bonus points per award, distinct badge count and the total engagement points (badge bonuses plus the per-activity points wallet).",
            'parameters' => [],
            'module' => 'HRM',
            'handler' => 't_my_activity_badges',
        ],

        // ---- Staff reads --------------------------------------------------
        'activities' => [
            'description' => 'List company activities with the page\'s own filters — text search (title/description/venue), category, status, location type, organizer, date range, and the view tabs (upcoming | ongoing | completed | cancelled | draft | all). Returns the list plus the tab counts. Requires activities.view.',
            'parameters' => [
                'search' => ['type' => 'string'],
                'category' => ['type' => 'string', 'description' => 'TeamBuilding | Wellness | CSR | Social | Workshop | Training'],
                'status' => ['type' => 'string', 'description' => 'Draft | Published | Ongoing | Completed | Cancelled'],
                'location_type' => ['type' => 'string', 'description' => 'InPerson | Virtual | Hybrid'],
                'organizer' => ['type' => 'string', 'description' => 'Employee name or number'],
                'view' => ['type' => 'string', 'description' => 'upcoming | ongoing | completed | cancelled | draft | all'],
                'from' => ['type' => 'string', 'description' => 'Y-m-d — activities starting on/after'],
                'to' => ['type' => 'string', 'description' => 'Y-m-d — activities starting on/before'],
                'page' => ['type' => 'integer', 'minimum' => 1],
                'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            'permission' => 'activities.view',
            'module' => 'HRM',
            'handler' => 't_activities',
        ],
        'get_activity' => [
            'description' => 'Full detail of ONE activity — title, category, description, start/end, location type + venue/link, capacity, RSVP deadline, organizer, invited departments, budgets vs actual costs, status, the participant roster with RSVP + attendance, media and feedback (anonymous masked). Ticket codes are never returned. Requires activities.view.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true, 'description' => 'Activity title or id'],
            ],
            'permission' => 'activities.view',
            'module' => 'HRM',
            'handler' => 't_get_activity',
        ],
        'activity_participants' => [
            'description' => 'The participant roster of one activity — name, department, RSVP (interested/attending/waitlisted/declined), attendance (present or not), check-in time and plus-ones, ordered attending → interested → waitlisted → declined. Ticket codes are never returned. Requires activities.view.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
            ],
            'permission' => 'activities.view',
            'module' => 'HRM',
            'handler' => 't_activity_participants',
        ],
        'activity_feedback' => [
            'description' => 'Feedback for one activity — every review (anonymous ones stay masked) plus the summary: total responses, average rating and the 1–5 distribution. Requires activities.view.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
            ],
            'permission' => 'activities.view',
            'module' => 'HRM',
            'handler' => 't_activity_feedback',
        ],
        'activity_media' => [
            'description' => 'Media records on one activity — type, caption, uploader and approval state, including uploads still awaiting moderation. Files themselves are never sent through chat — this lists the records only. Requires activities.manage.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
            ],
            'permission' => 'activities.manage',
            'module' => 'HRM',
            'handler' => 't_activity_media',
        ],
        'activity_badges' => [
            'description' => 'The badge catalog — every badge with its description, icon and how many times it has been awarded. Requires activities.view or activities.badges.manage.',
            'parameters' => [
                'search' => ['type' => 'string'],
                'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100],
            ],
            'permission' => ['activities.view', 'activities.badges.manage'],
            'module' => 'HRM',
            'handler' => 't_activity_badges',
        ],
        'activity_analytics' => [
            'description' => 'Activity analytics headline — totals by category and status, participants/attending/present counts, the attendance rate, budget vs actual spend, and participation per department. Optional date range on the activity start. Requires activities.view.',
            'parameters' => [
                'from' => ['type' => 'string', 'description' => 'Y-m-d'],
                'to' => ['type' => 'string', 'description' => 'Y-m-d'],
            ],
            'permission' => 'activities.view',
            'module' => 'HRM',
            'handler' => 't_activity_analytics',
        ],
        'get_activity_policy' => [
            'description' => 'The activity rules exactly as the system enforces them — statuses, audience, capacity/waitlist, RSVP deadline, check-in, feedback, media moderation, badges and engagement points. Quote verbatim instead of paraphrasing.',
            'parameters' => [],
            'module' => 'HRM',
            'handler' => 't_get_activity_policy',
        ],

        // ---- Staff writes -------------------------------------------------
        'create_activity' => [
            'description' => 'Create a company activity — the whole form: title + category (required), description, location type (in person | virtual | hybrid) + venue address or link, start and end (end must be after start), max capacity, RSVP deadline, budget + actual costs (two tiers), organizer, and the invited-audience departments (empty = whole company) plus optional audience location labels. Created as a DRAFT — nothing is announced until publish_activity. Preview → confirm_token → replayed through the same endpoint as the form. Requires activities.create.',
            'parameters' => [
                'title' => ['type' => 'string', 'required' => true],
                'category' => ['type' => 'string', 'required' => true, 'description' => 'team building | wellness | csr | social | workshop | training'],
                'description' => ['type' => 'string'],
                'location_type' => ['type' => 'string', 'description' => 'in person | virtual | hybrid'],
                'venue' => ['type' => 'string', 'description' => 'Venue address or meeting link'],
                'start' => ['type' => 'string', 'required' => true, 'description' => 'Start datetime, e.g. 2026-12-01 14:00'],
                'end' => ['type' => 'string', 'required' => true, 'description' => 'End datetime — must be after start'],
                'max_capacity' => ['type' => 'integer', 'minimum' => 1, 'description' => 'Seat limit — attendees + their plus-ones; over-capacity RSVPs waitlist'],
                'rsvp_deadline' => ['type' => 'string', 'description' => 'Y-m-d or datetime — RSVPs lock after this'],
                'budget' => ['type' => 'number'], 'budget_2' => ['type' => 'number'],
                'actual_cost' => ['type' => 'number'], 'actual_cost_2' => ['type' => 'number'],
                'organizer' => ['type' => 'string', 'description' => 'Organizer employee/user name — defaults to the creator'],
                'departments' => ['type' => 'array', 'description' => 'Invited department names — empty = whole company invited'],
                'audience_locations' => ['type' => 'array', 'description' => 'Free-text audience location labels (informational only)'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.create',
            'module' => 'HRM',
            'handler' => 't_create_activity',
        ],
        'update_activity' => [
            'description' => 'Edit an activity — merges the fields you give (same fields as create_activity). Raising the capacity on a published/ongoing activity automatically promotes waitlisted people who fit and notifies them. Preview → confirm_token → replayed through the same endpoint as the edit form. Requires activities.edit.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'title' => ['type' => 'string'],
                'category' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'location_type' => ['type' => 'string'],
                'venue' => ['type' => 'string'],
                'start' => ['type' => 'string'], 'end' => ['type' => 'string'],
                'max_capacity' => ['type' => 'integer', 'minimum' => 1],
                'rsvp_deadline' => ['type' => 'string'],
                'budget' => ['type' => 'number'], 'budget_2' => ['type' => 'number'],
                'actual_cost' => ['type' => 'number'], 'actual_cost_2' => ['type' => 'number'],
                'organizer' => ['type' => 'string'],
                'departments' => ['type' => 'array'],
                'audience_locations' => ['type' => 'array'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.edit',
            'module' => 'HRM',
            'handler' => 't_update_activity',
        ],
        'publish_activity' => [
            'description' => 'Publish a DRAFT activity — invites its whole audience: a participant row is created for every company member (or only the targeted departments) and each is notified by email + in-app notification. Preview shows how many people will be invited → confirm_token → replayed through the same endpoint as Publish. Requires activities.edit.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.edit',
            'module' => 'HRM',
            'handler' => 't_publish_activity',
        ],
        'cancel_activity' => [
            'description' => 'Cancel an activity — refused once completed or already cancelled; participants are NOT auto-notified (say so when previewing). Preview → confirm_token → replayed through the same endpoint as Cancel. Requires activities.manage.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.manage',
            'module' => 'HRM',
            'handler' => 't_cancel_activity',
        ],
        'delete_activity' => [
            'description' => 'Permanently delete an activity — removes it, its participants, media records AND the stored media files. No recycle bin. Preview → confirm_token → replayed through the same endpoint as Delete. Requires activities.delete.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.delete',
            'module' => 'HRM',
            'handler' => 't_delete_activity',
        ],
        'check_in_activity' => [
            'description' => 'Door check-in by ticket code — scans the participant\'s QR code value. Marks them present, stamps the check-in time and awards 20 engagement points; an already-present code is refused. Preview → confirm_token → replayed through the same endpoint as the scanner. Requires activities.edit or activities.check_in (door staff).',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'ticket' => ['type' => 'string', 'required' => true, 'description' => 'The scanned ticket code'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => ['activities.edit', 'activities.check_in'],
            'module' => 'HRM',
            'handler' => 't_check_in_activity',
        ],
        'manual_check_in_activity' => [
            'description' => 'Check a participant in by name — same effect as scanning their ticket (present + 20 engagement points). Preview → confirm_token → replayed through the same endpoint as Manual check-in. Requires activities.manage.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'employee' => ['type' => 'string', 'required' => true, 'description' => 'Participant name or employee number'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.manage',
            'module' => 'HRM',
            'handler' => 't_manual_check_in_activity',
        ],
        'update_participant_rsvp' => [
            'description' => "Staff override of a participant's RSVP — attending | interested | declined | waitlisted. Moving someone OFF attending frees their seat and auto-promotes the next fitting waitlisted person (who is notified). Preview → confirm_token → replayed through the same endpoint. Requires activities.manage.",
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'employee' => ['type' => 'string', 'required' => true, 'description' => 'Participant name or employee number'],
                'rsvp' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.manage',
            'module' => 'HRM',
            'handler' => 't_update_participant_rsvp',
        ],
        'promote_waitlisted' => [
            'description' => 'Promote the next fitting waitlisted participant to attending — only when a seat is free (capacity counts attendees + their plus-ones); the promoted person is notified. Preview → confirm_token → replayed through the same endpoint. Requires activities.manage.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.manage',
            'module' => 'HRM',
            'handler' => 't_promote_waitlisted',
        ],
        'approve_activity_media' => [
            'description' => 'Approve a pending media upload (moderation) — employee uploads stay invisible until approved; staff uploads are auto-approved already. Preview → confirm_token. Requires activities.manage.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'media' => ['type' => 'string', 'required' => true, 'description' => 'Media id or caption fragment'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.manage',
            'module' => 'HRM',
            'handler' => 't_approve_activity_media',
        ],
        'delete_activity_media' => [
            'description' => 'Delete a media record AND its stored file from an activity. Preview → confirm_token. Requires activities.manage.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'media' => ['type' => 'string', 'required' => true, 'description' => 'Media id or caption fragment'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.manage',
            'module' => 'HRM',
            'handler' => 't_delete_activity_media',
        ],
        'create_activity_badge' => [
            'description' => 'Create a badge in the catalog — name (required), description, icon, optional criteria. Company-level records: branch-restricted managers cannot (enforced server-side). Preview → confirm_token. Requires activities.badges.manage.',
            'parameters' => [
                'name' => ['type' => 'string', 'required' => true],
                'description' => ['type' => 'string'],
                'icon' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.badges.manage',
            'module' => 'HRM',
            'handler' => 't_create_activity_badge',
        ],
        'update_activity_badge' => [
            'description' => 'Edit a badge — name, description, icon, criteria. Preview → confirm_token. Requires activities.badges.manage.',
            'parameters' => [
                'badge' => ['type' => 'string', 'required' => true, 'description' => 'Badge name or id'],
                'name' => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'icon' => ['type' => 'string'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.badges.manage',
            'module' => 'HRM',
            'handler' => 't_update_activity_badge',
        ],
        'delete_activity_badge' => [
            'description' => 'Delete a badge from the catalog — awards already given stay on the recipients. Preview → confirm_token. Requires activities.badges.manage.',
            'parameters' => [
                'badge' => ['type' => 'string', 'required' => true],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.badges.manage',
            'module' => 'HRM',
            'handler' => 't_delete_activity_badge',
        ],
        'award_activity_badge' => [
            'description' => 'Award a badge to participants of an activity — to named employees, or to EVERYONE marked present when no list is given. Optionally attaches bonus engagement points. Awarding the same badge to the same person for the same activity is silently skipped (idempotent). Preview → confirm_token. Requires activities.badges.manage.',
            'parameters' => [
                'activity' => ['type' => 'string', 'required' => true],
                'badge' => ['type' => 'string', 'required' => true, 'description' => 'Badge name or id'],
                'employees' => ['type' => 'array', 'description' => 'Participant names/numbers — omit to award everyone marked present'],
                'points' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Bonus engagement points per award'],
                'confirm_token' => ['type' => 'string'],
            ],
            'permission' => 'activities.badges.manage',
            'module' => 'HRM',
            'handler' => 't_award_activity_badge',
        ],
    ];

    // =====================================================================
    // Resolvers
    // =====================================================================

    /** Activity by id → exact title → unique fragment. */
    private function activityMatches(string $ref)
    {
        $ref = trim($ref);
        if (ctype_digit($ref)) {
            $byId = Activity::find((int) $ref);
            if ($byId) {
                return collect([$byId]);
            }
        }
        $exact = Activity::whereRaw('LOWER(title) = ?', [mb_strtolower($ref)])->get();
        if ($exact->isNotEmpty()) {
            return $exact;
        }
        return Activity::where('title', 'like', "%{$ref}%")
            ->orderByDesc('start_datetime')->limit(8)->get();
    }

    /** Resolve one activity or return an error array. */
    private function pickActivity(string $ref): array
    {
        if (trim($ref) === '') {
            return ['error' => ['summary' => 'Tell me which activity — a title or its id.']];
        }
        $matches = $this->activityMatches($ref);
        if ($matches->isEmpty()) {
            return ['error' => ['summary' => "No activity matching '{$ref}' — activities lists them all."]];
        }
        if ($matches->count() === 1) {
            return ['activity' => $matches->first()];
        }
        return ['error' => [
            'summary' => "'{$ref}' matches {$matches->count()} activities — which one? Give me more of the title.",
            'table' => self::tbl(
                [$this->col('title', 'Title'), $this->col('start', 'Starts'), $this->col('status', 'Status')],
                $matches->map(fn ($a) => ['title' => $a->title, 'start' => $a->start_datetime?->format('Y-m-d H:i'), 'status' => self::hrmWords($a->status)])->all()
            ),
        ]];
    }

    /** A user-facing category word → the stored category value. */
    private function activityCategory(string $raw): ?string
    {
        $norm = mb_strtolower(str_replace([' ', '-', '_'], '', trim($raw)));
        foreach (self::ACTIVITY_CATEGORIES as $cat) {
            if (mb_strtolower($cat) === $norm || mb_strtolower($cat) === str_replace('teambuilding', 'teambuilding', $norm)) {
                return $cat;
            }
        }
        return match ($norm) {
            'teambuilding', 'team' => 'TeamBuilding',
            'wellness', 'health' => 'Wellness',
            'csr', 'charity', 'community' => 'CSR',
            'social', 'party' => 'Social',
            'workshop' => 'Workshop',
            'training', 'course' => 'Training',
            default => null,
        };
    }

    /** A user-facing location word → the stored location-type value. */
    private function activityLocationType(string $raw): ?string
    {
        return match (mb_strtolower(str_replace([' ', '-', '_'], '', trim($raw)))) {
            'inperson', 'physical', 'onsite', 'office' => 'InPerson',
            'virtual', 'online', 'remote' => 'Virtual',
            'hybrid' => 'Hybrid',
            default => null,
        };
    }

    private function activityStatus(string $raw): ?string
    {
        foreach (self::ACTIVITY_STATUSES as $s) {
            if (mb_strtolower($s) === mb_strtolower(trim($raw))) {
                return $s;
            }
        }
        return null;
    }

    private function activityRsvpStatus(string $raw): ?string
    {
        $norm = mb_strtolower(trim($raw));
        return match ($norm) {
            'attending', 'going', 'yes', 'accept', 'accepted', 'in' => 'Attending',
            'interested', 'maybe', 'interested in' => 'Interested',
            'declined', 'decline', 'no', 'not going', 'cant make it', "can't make it" => 'Declined',
            'waitlisted', 'waitlist' => 'Waitlisted',
            default => null,
        };
    }

    /** Employee or user ref → a company user id (organizer, check-in, RSVP override). */
    private function resolveActivityUser(string $ref): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return [null, 'Tell me which person — a name or employee number.'];
        }
        $emp = $this->pickEmployee($ref);
        if (isset($emp['employee'])) {
            $employee = $emp['employee'];
            if (! $employee->user_id) {
                return [null, "{$employee->name} has no login account, so they can't hold a user role here."];
            }
            return [(int) $employee->user_id, null, $employee->name];
        }
        // No employee record — try a direct user match inside the company.
        $users = \App\Models\User::where('name', 'like', "%{$ref}%")
            ->whereHas('companies', fn ($c) => $c->where('companies.id', session('current_company_id')))
            ->limit(8)->get();
        if ($users->count() === 1) {
            return [(int) $users->first()->id, null, $users->first()->name];
        }
        if ($users->count() > 1) {
            return [null, "Several people match '{$ref}': " . $users->pluck('name')->implode(', ') . ' — which one?'];
        }
        return [null, $emp['error']['summary'] ?? "No person matching '{$ref}'."];
    }

    /** Department names/codes → ids, or an error string. */
    private function resolveAudienceDepartments(array $refs): array
    {
        $ids = [];
        $names = [];
        foreach ($refs as $ref) {
            $pick = $this->pickDepartment((string) $ref);
            if (isset($pick['department'])) {
                $ids[] = $pick['department']->id;
                $names[] = $pick['department']->name;
            } else {
                return [null, null, $pick['error']['summary'] ?? "No department matching '{$ref}'."];
            }
        }
        return [array_values(array_unique($ids)), $names, null];
    }

    /** Badge by id → exact name → unique fragment. */
    private function resolveActivityBadge(string $ref)
    {
        $ref = trim($ref);
        if (ctype_digit($ref) && ($b = ActivityBadge::find((int) $ref))) {
            return $b;
        }
        $exact = ActivityBadge::whereRaw('LOWER(name) = ?', [mb_strtolower($ref)])->first();
        if ($exact) {
            return $exact;
        }
        $like = ActivityBadge::where('name', 'like', "%{$ref}%")->orderBy('name')->limit(8)->get();
        return match (true) {
            $like->isEmpty() => null,
            $like->count() === 1 => $like->first(),
            default => $like,
        };
    }

    /** A participant of THIS activity by employee ref or user-name fragment. */
    private function pickParticipant(Activity $activity, string $ref): array
    {
        $ref = trim($ref);
        if ($ref === '') {
            return ['error' => ['summary' => 'Tell me which participant — a name or employee number.']];
        }
        $roster = $activity->participants()->with('user:id,name')->get();
        $matches = $roster->filter(fn ($p) => str_contains(mb_strtolower($p->user?->name ?? ''), mb_strtolower($ref)))->values();
        if ($matches->isEmpty() && ctype_digit($ref)) {
            $matches = $roster->where('id', (int) $ref)->values();
        }
        if ($matches->isEmpty()) {
            return ['error' => ['summary' => "No participant matching '{$ref}' on '{$activity->title}' — activity_participants shows the roster."]];
        }
        if ($matches->count() === 1) {
            return ['participant' => $matches->first()];
        }
        return ['error' => ['summary' => "Several participants match '{$ref}': " . $matches->map(fn ($p) => $p->user?->name)->implode(', ') . ' — which one?']];
    }

    /** A media record of THIS activity by id or caption fragment. */
    private function pickActivityMedia(Activity $activity, string $ref): array
    {
        $ref = trim($ref);
        $media = $activity->media()->with('uploader:id,name')->get();
        $match = null;
        if (ctype_digit($ref)) {
            $match = $media->firstWhere('id', (int) $ref);
        }
        if (! $match) {
            $hits = $media->filter(fn ($m) => str_contains(mb_strtolower((string) $m->caption), mb_strtolower($ref)))->values();
            if ($hits->count() > 1) {
                return ['error' => ['summary' => "Several media records match '{$ref}' — use the id from activity_media."]];
            }
            $match = $hits->first();
        }
        if (! $match) {
            return ['error' => ['summary' => "No media matching '{$ref}' on '{$activity->title}' — activity_media lists them."]];
        }
        return ['media' => $match];
    }

    // =====================================================================
    // Self-service handlers
    // =====================================================================

    private function t_my_activities(array $a, $user): array
    {
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeSelfServiceController::class)
            ->activities(Request::create('/api/self/activities', 'GET', [
                'page' => $a['page'] ?? 1,
                'per_page' => $a['per_page'] ?? 15,
            ])));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No activities are visible to you right now — nothing published, ongoing or completed has you in its audience.'];
        }
        return [
            'summary' => ($body['total'] ?? $rows->count()) . ' activit' . (($body['total'] ?? 1) === 1 ? 'y' : 'ies') . ' in your audience.',
            'table' => self::tbl(
                [$this->col('title', 'Title'), $this->col('when', 'When'), $this->col('category', 'Category'),
                    $this->col('status', 'Status'), $this->col('rsvp', 'Your RSVP')],
                $rows->map(fn ($r) => [
                    'title' => $r['title'],
                    'when' => $r['start_datetime'] ?? '—',
                    'category' => $r['category'],
                    'status' => self::hrmWords($r['status']),
                    'rsvp' => isset($r['participants'][0]['rsvp_status']) ? self::hrmWords($r['participants'][0]['rsvp_status']) : 'not answered',
                ])->all()
            ),
            'data' => ['total' => $body['total'] ?? $rows->count()],
        ];
    }

    private function t_my_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeSelfServiceController::class)
            ->activityShow($activity->id));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $d = $body['data'] ?? [];
        $mine = $body['my_participant'] ?? null;
        $fb = $body['my_feedback'] ?? null;
        return [
            'summary' => "'{$d['title']}' — {$d['category']}, " . self::hrmWords($d['status'] ?? null) . ", " . ($d['start_datetime'] ?? '?')
                . ' → ' . ($d['end_datetime'] ?? '?')
                . '. ' . ($d['attending_count'] ?? 0) . ' attending'
                . ($mine ? '; your RSVP: ' . self::hrmWords($mine['rsvp_status'] ?? null) . ($mine['attendance_status'] === 'Present' ? ' (checked in)' : '') : '; you have not answered yet')
                . ($fb ? "; your feedback: {$fb['rating']}/5" : '') . '.',
            'data' => [
                'title' => $d['title'], 'category' => $d['category'], 'status' => self::hrmWords($d['status']),
                'start' => $d['start_datetime'] ?? null, 'end' => $d['end_datetime'] ?? null,
                'location_type' => self::hrmWords($d['location_type'] ?? null),
                'venue' => $d['venue_address_or_link'] ?? null,
                'capacity' => $d['max_capacity'] ?? null,
                'rsvp_deadline' => $d['rsvp_deadline'] ?? null,
                'attending_count' => $d['attending_count'] ?? 0,
                'organizer' => $d['organizer']['name'] ?? null,
                'budget' => $d['budget'] ?? null, 'actual_cost' => $d['actual_cost'] ?? null,
                'my_rsvp' => $mine ? [
                    'status' => self::hrmWords($mine['rsvp_status']), 'plus_ones' => (int) ($mine['plus_ones'] ?? 0),
                    'attendance' => self::hrmWords($mine['attendance_status'] ?? null),
                    'check_in_time' => $mine['check_in_time'] ?? null,
                    'ticket_code' => $mine['ticket_hash'] ?? null,
                ] : null,
                'my_feedback' => $fb ? ['rating' => $fb['rating'], 'comments' => $fb['comments'] ?? null] : null,
                'media_count' => count($d['media'] ?? []),
            ],
        ];
    }

    private function t_rsvp_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $status = $this->activityRsvpStatus((string) ($a['rsvp'] ?? ''));
        if (! $status) {
            return ['summary' => "RSVP must be attending, interested, declined or waitlisted — got '{$a['rsvp']}'."];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeSelfServiceController::class)
            ->activityRsvp(Request::create("/api/self/activities/{$activity->id}/rsvp", 'POST', [
                'rsvp_status' => $status,
                'dietary_or_special_notes' => $a['notes'] ?? null,
                'plus_ones' => $a['plus_ones'] ?? null,
            ]), $activity->id));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $d = $body['data'] ?? [];
        return [
            'summary' => "Your RSVP to '{$activity->title}' is now " . self::hrmWords($d['rsvp_status'] ?? null)
                . ($d['rsvp_status'] === 'Waitlisted' ? ' — capacity is full; you move up automatically if a seat frees' : '')
                . ($d['rsvp_status'] === 'Attending' ? ' — check-in happens at the door with your ticket code' : '') . '.',
            'data' => ['rsvp' => self::hrmWords($d['rsvp_status'] ?? null), 'plus_ones' => (int) ($d['plus_ones'] ?? 0)],
        ];
    }

    private function t_submit_activity_feedback(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $rating = (int) ($a['rating'] ?? 0);
        if ($rating < 1 || $rating > 5) {
            return ['summary' => 'Rating must be 1–5.'];
        }
        if ($activity->status !== 'Completed') {
            return ['summary' => "Feedback opens once the activity is completed — '{$activity->title}' is " . self::hrmWords($activity->status) . "."];
        }
        $existing = $activity->feedback()->withoutGlobalScope('branch')->where('user_id', $user->id)->exists();
        if ($existing) {
            return ['summary' => "You already submitted feedback for '{$activity->title}' — one review per person."];
        }
        $scope = "actfb:{$activity->id}:{$rating}:" . (int) ! empty($a['anonymous']);
        if (! self::confirmTokenValid($a, 'submit_activity_feedback', $scope, $user)) {
            return [
                'summary' => "About to submit {$rating}/5 feedback on '{$activity->title}'"
                    . (! empty($a['anonymous']) ? ' anonymously' : '')
                    . (isset($a['comments']) ? ' with your comments' : '')
                    . ' — one review per person and it cannot be edited afterwards. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'submit_activity_feedback', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeSelfServiceController::class)
            ->activityFeedback(Request::create("/api/self/activities/{$activity->id}/feedback", 'POST', [
                'rating' => $rating,
                'comments' => $a['comments'] ?? null,
                'is_anonymous' => ! empty($a['anonymous']),
            ]), $activity->id));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Feedback submitted on '{$activity->title}' — {$rating}/5" . (! empty($a['anonymous']) ? ', anonymously' : '') . '. You earned 5 engagement points.'];
    }

    private function t_my_activity_badges(array $a, $user): array
    {
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\EmployeeSelfServiceController::class)
            ->activityBadges());
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $badges = collect($d['badges'] ?? []);
        return [
            'summary' => ($d['badge_count'] ?? 0) . ' distinct badge' . (($d['badge_count'] ?? 0) === 1 ? '' : 's')
                . ', ' . $badges->count() . ' award' . ($badges->count() === 1 ? '' : 's')
                . ', ' . ($d['total_points'] ?? 0) . ' total engagement points.',
            'table' => $badges->isNotEmpty() ? self::tbl(
                [$this->col('badge', 'Badge'), $this->col('activity', 'Activity'), $this->col('points', 'Points'), $this->col('awarded', 'Awarded')],
                $badges->map(fn ($b) => [
                    'badge' => $b['badge']['name'] ?? '—',
                    'activity' => $b['activity']['title'] ?? '—',
                    'points' => (int) ($b['engagement_points'] ?? 0),
                    'awarded' => $b['awarded_at'] ?? '—',
                ])->all()
            ) : null,
            'data' => ['total_points' => (int) ($d['total_points'] ?? 0), 'badge_count' => (int) ($d['badge_count'] ?? 0)],
        ];
    }

    // =====================================================================
    // Staff reads
    // =====================================================================

    private function t_activities(array $a, $user): array
    {
        $params = array_filter([
            'search' => $a['search'] ?? null,
            'category' => isset($a['category']) ? $this->activityCategory((string) $a['category']) : null,
            'status' => isset($a['status']) ? $this->activityStatus((string) $a['status']) : null,
            'location_type' => isset($a['location_type']) ? $this->activityLocationType((string) $a['location_type']) : null,
            'view' => in_array($a['view'] ?? '', ['upcoming', 'ongoing', 'completed', 'cancelled', 'draft'], true) ? $a['view'] : null,
            'from' => $a['from'] ?? null,
            'to' => $a['to'] ?? null,
            'page' => $a['page'] ?? 1,
            'per_page' => $a['per_page'] ?? 15,
        ], fn ($v) => $v !== null);
        if (($orgRef = trim((string) ($a['organizer'] ?? ''))) !== '') {
            [$uid, $err] = $this->resolveActivityUser($orgRef);
            if ($err) {
                return ['summary' => $err];
            }
            $params['organizer_user_id'] = $uid;
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->index(Request::create('/api/activities', 'GET', $params)));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No activities match those filters.'];
        }
        $counts = $body['counts'] ?? [];
        return [
            'summary' => ($body['total'] ?? $rows->count()) . ' activit' . (($body['total'] ?? 1) === 1 ? 'y' : 'ies') . ' match'
                . ($counts ? ' — ' . collect($counts)->map(fn ($v, $k) => "{$k}: {$v}")->implode(', ') : '') . '.',
            'table' => self::tbl(
                [$this->col('title', 'Title'), $this->col('category', 'Category'), $this->col('start', 'Starts'),
                    $this->col('status', 'Status'), $this->col('attending', 'Attending'), $this->col('organizer', 'Organizer')],
                $rows->map(fn ($r) => [
                    'title' => $r['title'],
                    'category' => $r['category'],
                    'start' => $r['start_datetime'] ?? '—',
                    'status' => self::hrmWords($r['status']),
                    'attending' => collect($r['participants'] ?? [])->where('rsvp_status', 'Attending')->count(),
                    'organizer' => $r['organizer']['name'] ?? '—',
                ])->all()
            ),
        ];
    }

    private function t_get_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->show($activity));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $roster = collect($d['participants'] ?? []);
        // Ticket codes are scannable credentials — never hand them out.
        $rosterOut = $roster->map(fn ($p) => [
            'name' => $p['user']['name'] ?? '—',
            'rsvp' => self::hrmWords($p['rsvp_status']),
            'attendance' => self::hrmWords($p['attendance_status'] ?? null),
            'plus_ones' => (int) ($p['plus_ones'] ?? 0),
            'checked_in' => $p['check_in_time'] ?? null,
        ])->all();
        return [
            'summary' => "'{$d['title']}' — {$d['category']}, " . self::hrmWords($d['status'] ?? null) . ", " . ($d['start_datetime'] ?? '?')
                . ' → ' . ($d['end_datetime'] ?? '?') . '. '
                . $roster->where('rsvp_status', 'Attending')->count() . ' attending of ' . $roster->count() . ' invited'
                . ($d['max_capacity'] ? " (capacity {$d['max_capacity']})" : '') . '.',
            'data' => [
                'title' => $d['title'], 'category' => $d['category'], 'status' => self::hrmWords($d['status']),
                'description' => $d['description'] ?? null,
                'start' => $d['start_datetime'] ?? null, 'end' => $d['end_datetime'] ?? null,
                'location_type' => self::hrmWords($d['location_type'] ?? null),
                'venue' => $d['venue_address_or_link'] ?? null,
                'capacity' => $d['max_capacity'] ?? null,
                'rsvp_deadline' => $d['rsvp_deadline'] ?? null,
                'organizer' => $d['organizer']['name'] ?? null,
                'invited_departments' => $d['target_departments'] ?? [],
                'budget' => $d['budget'] ?? null, 'budget_2' => $d['budget_2'] ?? null,
                'actual_cost' => $d['actual_cost'] ?? null, 'actual_cost_2' => $d['actual_cost_2'] ?? null,
                'rsvp_counts' => $roster->countBy('rsvp_status')->mapWithKeys(fn ($c, $k) => [self::hrmWords($k) => $c])->all(),
                'present_count' => $roster->where('attendance_status', 'Present')->count(),
                'participants' => $rosterOut,
                'media_count' => count($d['media'] ?? []),
                'feedback_count' => count($d['feedback'] ?? []),
            ],
        ];
    }

    private function t_activity_participants(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityParticipantController::class)
            ->index($pick['activity']));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => "Nobody is invited to '{$pick['activity']->title}' yet — it gains its audience when published."];
        }
        return [
            'summary' => $rows->count() . ' participant' . ($rows->count() === 1 ? '' : 's') . " on '{$pick['activity']->title}'"
                . ' — ' . $rows->where('rsvp_status', 'Attending')->count() . ' attending, '
                . $rows->where('rsvp_status', 'Waitlisted')->count() . ' waitlisted, '
                . $rows->where('attendance_status', 'Present')->count() . ' checked in.',
            'table' => self::tbl(
                [$this->col('name', 'Name'), $this->col('department', 'Department'), $this->col('rsvp', 'RSVP'),
                    $this->col('plus_ones', '+Guests'), $this->col('attendance', 'Attendance'), $this->col('checked_in', 'Checked in')],
                $rows->map(fn ($p) => [
                    'name' => $p['user']['name'] ?? '—',
                    'department' => $p['user']['department']['name'] ?? '—',
                    'rsvp' => self::hrmWords($p['rsvp_status']),
                    'plus_ones' => (int) ($p['plus_ones'] ?? 0),
                    'attendance' => self::hrmWords($p['attendance_status'] ?? null),
                    'checked_in' => $p['check_in_time'] ?? '—',
                ])->all()
            ),
        ];
    }

    private function t_activity_feedback(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityFeedbackController::class)
            ->index($activity));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        $sum = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityFeedbackController::class)
            ->summary($activity));
        $s = is_array($sum) ? [] : ($sum->getData(true)['data'] ?? []);
        return [
            'summary' => ($s['total_responses'] ?? $rows->count()) . ' review' . (($s['total_responses'] ?? 0) === 1 ? '' : 's')
                . " on '{$activity->title}'" . (($s['total_responses'] ?? 0) ? ' — average ' . ($s['average_rating'] ?? 0) . '/5' : '') . '.',
            'table' => $rows->isNotEmpty() ? self::tbl(
                [$this->col('who', 'Reviewer'), $this->col('rating', 'Rating'), $this->col('comments', 'Comments'), $this->col('when', 'When')],
                $rows->map(fn ($f) => [
                    'who' => ($f['is_anonymous'] ?? false) ? 'Anonymous' : ($f['user']['name'] ?? '—'),
                    'rating' => ($f['rating'] ?? 0) . '/5',
                    'comments' => $f['comments'] ?? '—',
                    'when' => $f['submitted_at'] ?? '—',
                ])->all()
            ) : null,
            'data' => ['average' => $s['average_rating'] ?? 0, 'distribution' => $s['rating_distribution'] ?? []],
        ];
    }

    private function t_activity_media(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityMediaController::class)
            ->index(Request::create("/api/activities/{$pick['activity']->id}/media", 'GET', ['include_pending' => true]), $pick['activity']));
        if (is_array($res)) {
            return $res;
        }
        $rows = collect($res->getData(true)['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => "No media on '{$pick['activity']->title}'. Uploads happen on the page — files never travel through chat."];
        }
        $pending = $rows->where('is_approved', false)->count();
        return [
            'summary' => $rows->count() . ' media record' . ($rows->count() === 1 ? '' : 's') . " on '{$pick['activity']->title}'"
                . ($pending ? " — {$pending} awaiting moderation" : ' — all approved') . '.',
            'table' => self::tbl(
                [$this->col('id', 'Id'), $this->col('type', 'Type'), $this->col('caption', 'Caption'),
                    $this->col('uploader', 'Uploader'), $this->col('state', 'State')],
                $rows->map(fn ($m) => [
                    'id' => $m['id'],
                    'type' => self::hrmWords($m['media_type']),
                    'caption' => $m['caption'] ?? '—',
                    'uploader' => $m['uploader']['name'] ?? '—',
                    'state' => ($m['is_approved'] ?? false) ? 'visible' : 'awaiting moderation',
                ])->all()
            ),
        ];
    }

    private function t_activity_badges(array $a, $user): array
    {
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityBadgeController::class)
            ->index(Request::create('/api/activity-badges', 'GET', [
                'search' => $a['search'] ?? null,
                'per_page' => $a['per_page'] ?? 50,
            ])));
        if (is_array($res)) {
            return $res;
        }
        $body = $res->getData(true);
        $rows = collect($body['data'] ?? []);
        if ($rows->isEmpty()) {
            return ['summary' => 'No badges in the catalog yet — create_activity_badge makes one.'];
        }
        return [
            'summary' => ($body['total'] ?? $rows->count()) . ' badge' . (($body['total'] ?? 1) === 1 ? '' : 's') . ' in the catalog.',
            'table' => self::tbl(
                [$this->col('name', 'Badge'), $this->col('description', 'Description'), $this->col('awarded', 'Times awarded')],
                $rows->map(fn ($b) => [
                    'name' => $b['name'],
                    'description' => $b['description'] ?? '—',
                    'awarded' => (int) ($b['user_badges_count'] ?? 0),
                ])->all()
            ),
        ];
    }

    private function t_activity_analytics(array $a, $user): array
    {
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->analytics(Request::create('/api/activities/analytics', 'GET', array_filter([
                'from' => $a['from'] ?? null, 'to' => $a['to'] ?? null,
            ]))));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return [
            'summary' => ($d['total_activities'] ?? 0) . ' activities — ' . ($d['total_participants'] ?? 0) . ' invitees, '
                . ($d['total_attending'] ?? 0) . ' attending, ' . ($d['total_present'] ?? 0) . ' present'
                . ' (attendance rate ' . ($d['attendance_rate'] ?? 0) . '%).'
                . ' Budget ' . (($d['total_budget'] ?? 0) + ($d['total_budget_2'] ?? 0))
                . ' vs actual ' . (($d['total_actual_cost'] ?? 0) + ($d['total_actual_cost_2'] ?? 0)) . '.',
            'data' => [
                'by_category' => $d['by_category'] ?? [],
                'by_status' => collect($d['by_status'] ?? [])->mapWithKeys(fn ($v, $k) => [self::hrmWords($k) => $v])->all(),
                'attendance_rate' => $d['attendance_rate'] ?? 0,
                'participation_by_department' => $d['participation_by_department'] ?? [],
            ],
        ];
    }

    private function t_get_activity_policy(array $a, $user): array
    {
        return [
            'summary' => 'The enforced activity rules — quote these verbatim.',
            'data' => [
                'statuses' => 'Draft (visible to staff only) → Published (the audience is invited and notified) → Ongoing → Completed; Cancelled from anything not completed. A cancelled or completed activity cannot be cancelled again.',
                'audience' => 'Publishing creates a participant row for every company member — narrowed to the targeted departments when departments were chosen. A free-text audience location is a label only, never a filter. An empty department target means the whole company is invited.',
                'rsvp' => 'Interested | Attending | Declined | Waitlisted. RSVPs open only on published/ongoing activities and lock at the RSVP deadline on the portal path. Each attendee also seats their declared plus-ones; over-capacity attending becomes waitlisted automatically, and a freed seat promotes the first waitlisted person who fits — they are notified and get a fresh check-in code.',
                'tickets' => 'Interested and attending participants hold a scannable check-in code; declining or being waitlisted drops it so a stale code cannot scan past capacity. Codes are credentials — never displayed or returned in rosters.',
                'check_in' => 'Door scan by ticket code, or manual check-in by staff — both mark present, stamp the time and award 20 engagement points; already-present is refused.',
                'feedback' => 'Completed activities only; one review per person; rating 1–5 with optional comments; an anonymous review masks the name everywhere including to staff. Submitting earns 5 points.',
                'media' => 'Image, video or document uploads happen on the page only — files never travel through chat. Employee uploads await moderation (hidden until staff approve); staff uploads are visible immediately; 10 files per person per activity. Uploading earns 5 points.',
                'badges' => 'The catalog is company-level — only unrestricted managers create/edit/delete badges. Awarding targets named employees or everyone marked present; the same badge + person + activity combination is never awarded twice.',
                'engagement_points' => 'RSVP attending 10, check-in 20, feedback 5, media upload 5, plus any bonus points attached to a badge award.',
                'scope' => 'Activities and their participants are company-wide — they carry no location stamp, so every location sees the same activities.',
            ],
        ];
    }

    // =====================================================================
    // Staff writes
    // =====================================================================

    /** Build the validateActivity payload from tool args; returns [payload, problem]. */
    private function activityPayload(array $a, ?Activity $existing = null): array
    {
        $payload = [];
        $problems = [];

        $set = function (string $key, $value) use (&$payload) {
            $payload[$key] = $value;
        };

        if (($v = trim((string) ($a['title'] ?? ''))) !== '') {
            $set('title', $v);
        } elseif (! $existing) {
            $problems[] = 'a title';
        }

        if (isset($a['category'])) {
            $cat = $this->activityCategory((string) $a['category']);
            if (! $cat) {
                return [null, "Category must be one of: " . implode(', ', self::ACTIVITY_CATEGORIES) . " — got '{$a['category']}'."];
            }
            $set('category', $cat);
        } elseif (! $existing) {
            $problems[] = 'a category (team building, wellness, CSR, social, workshop or training)';
        }

        if (array_key_exists('description', $a)) {
            $set('description', $a['description']);
        }
        if (isset($a['location_type'])) {
            $lt = $this->activityLocationType((string) $a['location_type']);
            if (! $lt) {
                return [null, "Location type must be in person, virtual or hybrid — got '{$a['location_type']}'."];
            }
            $set('location_type', $lt);
        }
        if (array_key_exists('venue', $a)) {
            $set('venue_address_or_link', $a['venue']);
        }
        foreach (['start' => 'start_datetime', 'end' => 'end_datetime', 'rsvp_deadline' => 'rsvp_deadline'] as $arg => $field) {
            if (array_key_exists($arg, $a) && $a[$arg] !== null) {
                $set($field, $a[$arg]);
            }
        }
        if (! $existing) {
            if (empty($payload['start_datetime'])) {
                $problems[] = 'a start date/time';
            }
            if (empty($payload['end_datetime'])) {
                $problems[] = 'an end date/time';
            }
        }
        foreach (['max_capacity', 'budget', 'budget_2', 'actual_cost', 'actual_cost_2'] as $field) {
            if (array_key_exists($field, $a)) {
                $set($field, $a[$field]);
            }
        }
        if (($orgRef = trim((string) ($a['organizer'] ?? ''))) !== '') {
            [$uid, $err, $name] = $this->resolveActivityUser($orgRef);
            if ($err) {
                return [null, $err];
            }
            $set('organizer_user_id', $uid);
            $payload['_organizer_name'] = $name;
        }
        if (array_key_exists('departments', $a) || array_key_exists('audience_locations', $a)) {
            $audience = $existing?->target_audience ?? [];
            if (array_key_exists('departments', $a)) {
                [$ids, $names, $err] = $this->resolveAudienceDepartments((array) $a['departments']);
                if ($err) {
                    return [null, $err];
                }
                $audience['departments'] = $ids;
                $payload['_department_names'] = $names;
            }
            if (array_key_exists('audience_locations', $a)) {
                $audience['locations'] = array_values(array_filter((array) $a['audience_locations']));
            }
            $set('target_audience', $audience);
        }
        unset($payload['_organizer_name'], $payload['_department_names']);

        return [$payload, $problems === [] ? null : 'Missing ' . implode(' and ', $problems) . '.'];
    }

    private function t_create_activity(array $a, $user): array
    {
        [$payload, $err] = $this->activityPayload($a);
        if ($err) {
            return ['summary' => $err];
        }
        unset($payload['_organizer_name'], $payload['_department_names']);

        $scope = 'act-create:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_activity', $scope, $user)) {
            return [
                'summary' => "About to create DRAFT activity '{$payload['title']}' ({$payload['category']}, "
                    . ($payload['start_datetime'] ?? '?') . ' → ' . ($payload['end_datetime'] ?? '?') . ')'
                    . ' — nothing is announced until it is published. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'create_activity', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->store(Request::create('/api/activities', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        $fresh = \App\Models\HRMbot\Activity::find($d['id'] ?? 0);
        $status = $fresh?->status ?? ($d['status'] ?? 'Draft');
        return [
            'summary' => "Draft activity '" . ($d['title'] ?? $payload['title']) . "' created ({$payload['category']}, " . self::hrmWords($status) . "). Publish it with publish_activity to invite the audience — nobody is notified until then.",
            'data' => ['id' => $d['id'] ?? null, 'title' => $d['title'] ?? $payload['title'], 'status' => self::hrmWords($status)],
        ];
    }

    private function t_update_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        [$payload, $err] = $this->activityPayload($a, $activity);
        if ($err) {
            return ['summary' => $err];
        }
        if (empty($payload)) {
            return ['summary' => 'Give me at least one field to change — title, category, dates, capacity, budget, organizer or audience.'];
        }
        // The edit form sends the full record — merge over existing values.
        $full = array_merge([
            'title' => $activity->title,
            'category' => $activity->category,
            'description' => $activity->description,
            'location_type' => $activity->location_type,
            'venue_address_or_link' => $activity->venue_address_or_link,
            'start_datetime' => $activity->start_datetime?->format('Y-m-d H:i:s'),
            'end_datetime' => $activity->end_datetime?->format('Y-m-d H:i:s'),
            'max_capacity' => $activity->max_capacity,
            'rsvp_deadline' => $activity->rsvp_deadline?->format('Y-m-d H:i:s'),
            'budget' => $activity->budget,
            'budget_2' => $activity->budget_2,
            'actual_cost' => $activity->actual_cost,
            'actual_cost_2' => $activity->actual_cost_2,
            'organizer_user_id' => $activity->organizer_user_id,
            'target_audience' => $activity->target_audience,
        ], $payload);

        $capacityRaise = isset($payload['max_capacity'])
            && (! $activity->max_capacity || $payload['max_capacity'] > $activity->max_capacity)
            && in_array($activity->status, ['Published', 'Ongoing'], true);

        $scope = "act-upd:{$activity->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_activity', $scope, $user)) {
            return [
                'summary' => "About to update '{$activity->title}' — changing: " . implode(', ', array_keys($payload))
                    . ($capacityRaise ? '. Raising capacity will promote waitlisted people who fit and notify them' : '')
                    . '. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'update_activity', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->update(Request::create("/api/activities/{$activity->id}", 'PUT', $full), $activity));
        if (is_array($res)) {
            return $res;
        }
        return [
            'summary' => "'{$activity->title}' updated"
                . ($capacityRaise ? ' — waitlisted participants who now fit were promoted and notified' : '') . '.',
            'data' => ['id' => $activity->id, 'changed' => array_keys($payload)],
        ];
    }

    private function t_publish_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        if ($activity->status !== 'Draft') {
            return ['summary' => "Only a draft can be published — '{$activity->title}' is " . self::hrmWords($activity->status) . "."];
        }
        // The exact audience the backend will invite — same query as publish.
        $deptIds = array_filter($activity->target_audience['departments'] ?? []);
        $audience = \App\Models\User::query()
            ->where(function ($q) use ($activity) {
                $q->whereHas('companies', fn ($c) => $c->where('companies.id', $activity->company_id))
                    ->orWhereHas('branches', fn ($b) => $b->where('branches.company_id', $activity->company_id));
            })
            ->when($deptIds !== [], fn ($q) => $q->whereIn('department_id', $deptIds))
            ->count();
        $scope = "act-pub:{$activity->id}:{$audience}";
        if (! self::confirmTokenValid($a, 'publish_activity', $scope, $user)) {
            return [
                'summary' => "About to publish '{$activity->title}' — {$audience} people will be invited and notified by email + in-app notification. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'publish_activity', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->publish($activity));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "'{$activity->title}' published — the audience was invited and notified."];
    }

    private function t_cancel_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        if (in_array($activity->status, ['Completed', 'Cancelled'], true)) {
            return ['summary' => 'A ' . self::hrmWords($activity->status) . ' activity cannot be cancelled.'];
        }
        $scope = "act-cancel:{$activity->id}:{$activity->status}";
        if (! self::confirmTokenValid($a, 'cancel_activity', $scope, $user)) {
            return [
                'summary' => "About to cancel '{$activity->title}' (" . self::hrmWords($activity->status) . ") — the record stays for audit but no automatic notification goes to participants. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'cancel_activity', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->cancel($activity));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "'{$activity->title}' cancelled — participants were NOT auto-notified; tell them through the page if needed."];
    }

    private function t_delete_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $scope = "act-del:{$activity->id}";
        if (! self::confirmTokenValid($a, 'delete_activity', $scope, $user)) {
            return [
                'summary' => "About to PERMANENTLY delete '{$activity->title}' — its participants, media records and stored media files go with it; there is no recycle bin. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'delete_activity', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->destroy($activity));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "'{$activity->title}' deleted permanently."];
    }

    private function t_check_in_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $ticket = trim((string) ($a['ticket'] ?? ''));
        if ($ticket === '') {
            return ['summary' => 'Scan or paste the ticket code — the participant\'s QR value.'];
        }
        $who = $activity->participants()->with('user:id,name')->where('ticket_hash', $ticket)->first();
        $scope = "act-ci:{$activity->id}:" . hash('sha256', $ticket);
        if (! self::confirmTokenValid($a, 'check_in_activity', $scope, $user)) {
            return [
                'summary' => 'About to check in ' . ($who ? "'{$who->user?->name}'" : 'the holder of this ticket')
                    . " for '{$activity->title}' — marks them present and awards 20 engagement points. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'check_in_activity', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->checkIn(Request::create("/api/activities/{$activity->id}/check-in", 'POST', ['ticket_hash' => $ticket]), $activity));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => ($d['user']['name'] ?? 'Participant') . " checked in to '{$activity->title}' — present, 20 engagement points awarded."];
    }

    private function t_manual_check_in_activity(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $pp = $this->pickParticipant($activity, (string) ($a['employee'] ?? ''));
        if (isset($pp['error'])) {
            return $pp['error'];
        }
        $participant = $pp['participant'];
        if ($participant->attendance_status === 'Present') {
            return ['summary' => "{$participant->user?->name} is already checked in — at {$participant->check_in_time}."];
        }
        $scope = "act-mci:{$activity->id}:{$participant->user_id}";
        if (! self::confirmTokenValid($a, 'manual_check_in_activity', $scope, $user)) {
            return [
                'summary' => "About to check in {$participant->user?->name} for '{$activity->title}' — marks them present and awards 20 engagement points. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'manual_check_in_activity', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityController::class)
            ->manualCheckIn(Request::create("/api/activities/{$activity->id}/manual-check-in", 'POST', ['user_id' => $participant->user_id]), $activity));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$participant->user?->name} checked in to '{$activity->title}' — present, 20 engagement points awarded."];
    }

    private function t_update_participant_rsvp(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $pp = $this->pickParticipant($activity, (string) ($a['employee'] ?? ''));
        if (isset($pp['error'])) {
            return $pp['error'];
        }
        $participant = $pp['participant'];
        $status = $this->activityRsvpStatus((string) ($a['rsvp'] ?? ''));
        if (! $status) {
            return ['summary' => "RSVP must be attending, interested, declined or waitlisted — got '{$a['rsvp']}'."];
        }
        $freedSeat = $participant->rsvp_status === 'Attending' && $status !== 'Attending';
        $scope = "act-rsvp:{$participant->id}:{$status}";
        if (! self::confirmTokenValid($a, 'update_participant_rsvp', $scope, $user)) {
            return [
                'summary' => "About to set {$participant->user?->name}'s RSVP to {$status} on '{$activity->title}'"
                    . ($freedSeat ? ' — that frees their seat and the next fitting waitlisted person is promoted and notified' : '')
                    . '. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'update_participant_rsvp', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityParticipantController::class)
            ->updateRsvp(Request::create("/api/activity-participants/{$participant->id}/rsvp", 'PUT', ['rsvp_status' => $status]), $participant));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "{$participant->user?->name}'s RSVP on '{$activity->title}' is now {$status}."];
    }

    private function t_promote_waitlisted(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $next = $activity->participants()->with('user:id,name')->where('rsvp_status', 'Waitlisted')->orderBy('id')->first();
        if (! $next) {
            return ['summary' => "Nobody is waitlisted on '{$activity->title}'."];
        }
        $full = $activity->max_capacity && $activity->attendingSeatsUsed() >= $activity->max_capacity;
        $scope = "act-promo:{$activity->id}:{$next->id}:" . $activity->attendingSeatsUsed();
        if (! self::confirmTokenValid($a, 'promote_waitlisted', $scope, $user)) {
            return [
                'summary' => $full
                    ? "Cannot promote — '{$activity->title}' is at capacity ({$activity->attendingSeatsUsed()}/{$activity->max_capacity} seats taken)."
                    : "About to promote {$next->user?->name} off the waitlist on '{$activity->title}' — they become attending and are notified. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => $full ? [] : [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'promote_waitlisted', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityParticipantController::class)
            ->promoteFromWaitlist($activity));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => ($d['user']['name'] ?? 'The next waitlisted person') . " is now attending '{$activity->title}' — they were notified."];
    }

    private function t_approve_activity_media(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $mp = $this->pickActivityMedia($pick['activity'], (string) ($a['media'] ?? ''));
        if (isset($mp['error'])) {
            return $mp['error'];
        }
        $media = $mp['media'];
        if ($media->is_approved) {
            return ['summary' => 'That media is already visible — nothing to approve.'];
        }
        $scope = "act-ma:{$media->id}";
        if (! self::confirmTokenValid($a, 'approve_activity_media', $scope, $user)) {
            return [
                'summary' => "About to approve '{$media->caption}' ({$media->media_type}, uploaded by {$media->uploader?->name}) on '{$pick['activity']->title}' — it becomes visible to everyone. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'approve_activity_media', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityMediaController::class)
            ->approve($media));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Media '{$media->caption}' approved — now visible to everyone."];
    }

    private function t_delete_activity_media(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $mp = $this->pickActivityMedia($pick['activity'], (string) ($a['media'] ?? ''));
        if (isset($mp['error'])) {
            return $mp['error'];
        }
        $media = $mp['media'];
        $scope = "act-md:{$media->id}";
        if (! self::confirmTokenValid($a, 'delete_activity_media', $scope, $user)) {
            return [
                'summary' => "About to delete '{$media->caption}' ({$media->media_type}, uploaded by {$media->uploader?->name}) from '{$pick['activity']->title}' — the stored file is removed too. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'delete_activity_media', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityMediaController::class)
            ->destroy($media));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Media '{$media->caption}' deleted from '{$pick['activity']->title}'."];
    }

    private function t_create_activity_badge(array $a, $user): array
    {
        $name = trim((string) ($a['name'] ?? ''));
        if ($name === '') {
            return ['summary' => 'Tell me the badge name — e.g. name="Team Spirit".'];
        }
        $payload = array_filter([
            'name' => $name,
            'description' => $a['description'] ?? null,
            'icon' => $a['icon'] ?? null,
        ], fn ($v) => $v !== null);
        $scope = 'badge-create:' . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'create_activity_badge', $scope, $user)) {
            return [
                'summary' => "About to create badge '{$name}'. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'create_activity_badge', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityBadgeController::class)
            ->store(Request::create('/api/activity-badges', 'POST', $payload)));
        if (is_array($res)) {
            return $res;
        }
        $d = $res->getData(true)['data'] ?? [];
        return ['summary' => "Badge '{$d['name']}' created — award it with award_activity_badge."];
    }

    private function t_update_activity_badge(array $a, $user): array
    {
        $badge = $this->resolveActivityBadge((string) ($a['badge'] ?? ''));
        if (! $badge instanceof ActivityBadge) {
            return ['summary' => $badge instanceof \Illuminate\Support\Collection
                ? "Several badges match '{$a['badge']}': " . $badge->pluck('name')->implode(', ') . ' — which one?'
                : "No badge matching '{$a['badge']}' — activity_badges lists the catalog."];
        }
        $payload = array_filter([
            'name' => isset($a['name']) ? trim((string) $a['name']) : $badge->name,
            'description' => array_key_exists('description', $a) ? $a['description'] : $badge->description,
            'icon' => array_key_exists('icon', $a) ? $a['icon'] : $badge->icon,
            'criteria' => $badge->criteria,
        ], fn ($v) => $v !== null);
        $scope = "badge-upd:{$badge->id}:" . md5(json_encode($payload));
        if (! self::confirmTokenValid($a, 'update_activity_badge', $scope, $user)) {
            return [
                'summary' => "About to update badge '{$badge->name}'. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'update_activity_badge', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityBadgeController::class)
            ->update(Request::create("/api/activity-badges/{$badge->id}", 'PUT', $payload), $badge));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Badge '{$payload['name']}' updated."];
    }

    private function t_delete_activity_badge(array $a, $user): array
    {
        $badge = $this->resolveActivityBadge((string) ($a['badge'] ?? ''));
        if (! $badge instanceof ActivityBadge) {
            return ['summary' => $badge instanceof \Illuminate\Support\Collection
                ? "Several badges match '{$a['badge']}': " . $badge->pluck('name')->implode(', ') . ' — which one?'
                : "No badge matching '{$a['badge']}' — activity_badges lists the catalog."];
        }
        $scope = "badge-del:{$badge->id}";
        if (! self::confirmTokenValid($a, 'delete_activity_badge', $scope, $user)) {
            return [
                'summary' => "About to delete badge '{$badge->name}' — every award of it is removed from the recipients too. Show this, ask the user to confirm; then call again with confirm_token.",
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'delete_activity_badge', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityBadgeController::class)
            ->destroy($badge));
        if (is_array($res)) {
            return $res;
        }
        return ['summary' => "Badge '{$badge->name}' deleted."];
    }

    private function t_award_activity_badge(array $a, $user): array
    {
        $pick = $this->pickActivity((string) ($a['activity'] ?? ''));
        if (isset($pick['error'])) {
            return $pick['error'];
        }
        $activity = $pick['activity'];
        $badge = $this->resolveActivityBadge((string) ($a['badge'] ?? ''));
        if (! $badge instanceof ActivityBadge) {
            return ['summary' => $badge instanceof \Illuminate\Support\Collection
                ? "Several badges match '{$a['badge']}': " . $badge->pluck('name')->implode(', ') . ' — which one?'
                : "No badge matching '{$a['badge']}' — activity_badges lists the catalog; create_activity_badge makes one."];
        }
        $userIds = null;
        if (isset($a['employees']) && (array) $a['employees'] !== []) {
            [$ids, $problems] = $this->resolveAttendeeUsers(implode(',', (array) $a['employees']));
            if ($problems) {
                return ['summary' => 'Could not resolve recipients: ' . implode('; ', $problems) . '.'];
            }
            $userIds = $ids;
        }
        $recipients = $userIds ?? $activity->participants()->where('attendance_status', 'Present')->pluck('user_id')->all();
        if ($recipients === []) {
            return ['summary' => "Nobody is eligible — no participants are marked present on '{$activity->title}' and no employees were named."];
        }
        $points = isset($a['points']) ? (int) $a['points'] : null;
        $scope = "badge-award:{$activity->id}:{$badge->id}:" . md5(json_encode($recipients) . ($points ?? ''));
        if (! self::confirmTokenValid($a, 'award_activity_badge', $scope, $user)) {
            return [
                'summary' => "About to award '{$badge->name}' to " . count($recipients) . " participant(s) of '{$activity->title}'"
                    . ($points ? " with {$points} bonus points each" : '')
                    . ' — anyone who already holds it for this activity is skipped. Show this, ask the user to confirm; then call again with confirm_token.',
                'data' => [
                    'awaiting_confirmation' => true,
                    'token_rejected' => ! empty($a['confirm_token']),
                    'confirm_token' => $this->activityPending($user, 'award_activity_badge', $scope, \Illuminate\Support\Arr::except($a, 'confirm_token')),
                    'expires_minutes' => 10,
                ],
            ];
        }
        $res = $this->callActivityEndpoint(fn () => app(\App\Http\Controllers\HRMbot\ActivityBadgeController::class)
            ->award(Request::create("/api/activities/{$activity->id}/award-badge", 'POST', array_filter([
                'badge_id' => $badge->id,
                'user_ids' => $userIds,
                'engagement_points' => $points,
            ], fn ($v) => $v !== null)), $activity));
        if (is_array($res)) {
            return $res;
        }
        $count = $res->getData(true)['awarded_count'] ?? 0;
        return ['summary' => "Badge '{$badge->name}' awarded to {$count} participant(s) of '{$activity->title}'."];
    }

    // =====================================================================
    // Plumbing
    // =====================================================================

    private function callActivityEndpoint(callable $fn): \Symfony\Component\HttpFoundation\Response|array
    {
        return $this->callPurchaseEndpoint($fn);
    }

    /** Cache a pending write so the confirmation token survives tool-budget trimming on "yes". */
    private function activityPending($user, string $tool, string $scope, array $replayArgs = []): string
    {
        $token = self::issueConfirmToken($tool, $scope, $user);
        Cache::put('assist-act-pending:' . $user->id . ':' . (int) session('current_company_id'), [
            'tool' => $tool,
            'confirm_token' => $token,
            'arguments' => $replayArgs + ['confirm_token' => $token],
            'branch_id' => session('current_branch_id'),
        ], now()->addMinutes(10));

        return $token;
    }

    public static function pendingActivityConfirmation($user): ?array
    {
        $pending = Cache::get('assist-act-pending:' . $user->id . ':' . (int) session('current_company_id'));
        if (! is_array($pending) || (int) ($pending['branch_id'] ?? 0) !== (int) session('current_branch_id')) {
            return null;
        }
        $token = Cache::get('assist-confirm:' . ($pending['confirm_token'] ?? ''));
        if (! is_array($token) || (int) $token['user_id'] !== (int) $user->id
            || (int) $token['company_id'] !== (int) session('current_company_id')
            || $token['tool'] !== $pending['tool']) {
            return null;
        }
        return \Illuminate\Support\Arr::only($pending, ['tool', 'confirm_token', 'arguments']);
    }
}
