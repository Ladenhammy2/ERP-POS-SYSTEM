<?php

namespace App\Models\HRMbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use App\Models\User;
use App\Models\BelongsToCompany;
use Illuminate\Support\Str;

class Activity extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        // Company-social record — targeting lives in target_audience /
        // attendee lists, never branch_id. branch_id is stamped NULL so
        // every branch (restricted users included) can see these rows.
        return true;
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'title',
        'category',
        'description',
        'location_type',
        'venue_address_or_link',
        'start_datetime',
        'end_datetime',
        'max_capacity',
        'rsvp_deadline',
        'budget',
        'budget_2',
        'actual_cost',
        'actual_cost_2',
        'organizer_user_id',
        'target_audience',
        'status',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'start_datetime' => 'datetime',
        'end_datetime' => 'datetime',
        'rsvp_deadline' => 'datetime',
        'target_audience' => 'array',
        'budget' => 'decimal:2',
        'budget_2' => 'decimal:2',
        'actual_cost' => 'decimal:2',
        'actual_cost_2' => 'decimal:2',
    ];

    public function organizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'organizer_user_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(ActivityParticipant::class);
    }

    public function media(): HasMany
    {
        return $this->hasMany(ActivityMedia::class);
    }

    public function feedback(): HasMany
    {
        return $this->hasMany(ActivityFeedback::class);
    }

    /**
     * Whether the user may see and RSVP to this activity. Membership =
     * an existing participant row (invited or self-joined), OR an open
     * audience (target_audience.departments empty), OR the user's
     * department being targeted. Mirrors createAudienceParticipants —
     * an empty department list means the whole company is invited.
     */
    public function isAudienceMember(User $user): bool
    {
        // Branch scope bypassed: an invitation must count even if a legacy
        // participant row still carries a foreign-branch stamp — otherwise
        // RSVP would miss it and hit the unique key on re-insert.
        if ($this->participants()->withoutGlobalScope('branch')
            ->where('user_id', $user->id)->exists()) {
            return true;
        }

        $departmentIds = array_filter($this->target_audience['departments'] ?? []);
        if (empty($departmentIds)) {
            return true;
        }

        return $user->department_id !== null
            && in_array($user->department_id, $departmentIds);
    }

    /**
     * Seats consumed by all Attending participants — each attendee also
     * occupies their declared plus_ones.
     */
    public function attendingSeatsUsed(?int $excludeUserId = null): int
    {
        return (int) $this->participants()->withoutGlobalScope('branch')
            ->where('rsvp_status', 'Attending')
            ->when($excludeUserId, fn ($q) => $q->where('user_id', '!=', $excludeUserId))
            ->sum(\Illuminate\Support\Facades\DB::raw('1 + COALESCE(plus_ones, 0)'));
    }

    /**
     * Promotes the first waitlisted participant whose seat count fits the
     * remaining capacity (plus_ones included). Returns the promoted row,
     * or null when there's no capacity cap, no fitting candidate, or
     * nobody waitlisted. $excludeUserId keeps a just-demoted participant
     * from instantly re-taking their own freed seat.
     */
    public function promoteNextWaitlisted(?int $excludeUserId = null): ?ActivityParticipant
    {
        if (!$this->max_capacity) {
            return null;
        }

        $seatsUsed = $this->attendingSeatsUsed();
        if ($seatsUsed >= $this->max_capacity) {
            return null;
        }

        $waitlisted = $this->participants()->withoutGlobalScope('branch')
            ->where('rsvp_status', 'Waitlisted')
            ->when($excludeUserId, fn ($q) => $q->where('user_id', '!=', $excludeUserId))
            ->orderBy('id')
            ->get();

        foreach ($waitlisted as $candidate) {
            if ($seatsUsed + 1 + (int) $candidate->plus_ones > $this->max_capacity) {
                continue;
            }

            $candidate->update([
                'rsvp_status' => 'Attending',
                'ticket_hash' => $candidate->ticket_hash ?? hash('sha256', $this->id . $candidate->user_id . time() . Str::random(16)),
            ]);

            return $candidate;
        }

        return null;
    }
}
