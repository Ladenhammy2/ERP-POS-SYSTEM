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
        return false;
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
     * Promotes the oldest waitlisted participant to Attending when a seat is
     * free. Returns the promoted row, or null when there's no capacity cap,
     * no free seat, or nobody waitlisted. $excludeUserId keeps a just-
     * demoted participant from instantly re-taking their own freed seat.
     */
    public function promoteNextWaitlisted(?int $excludeUserId = null): ?ActivityParticipant
    {
        if (!$this->max_capacity) {
            return null;
        }

        $attending = $this->participants()->where('rsvp_status', 'Attending')->count();
        if ($attending >= $this->max_capacity) {
            return null;
        }

        $waitlisted = $this->participants()
            ->where('rsvp_status', 'Waitlisted')
            ->when($excludeUserId, fn ($q) => $q->where('user_id', '!=', $excludeUserId))
            ->orderBy('id')
            ->first();

        if (!$waitlisted) {
            return null;
        }

        $waitlisted->update([
            'rsvp_status' => 'Attending',
            'ticket_hash' => $waitlisted->ticket_hash ?? hash('sha256', $this->id . $waitlisted->user_id . time() . Str::random(16)),
        ]);

        return $waitlisted;
    }
}
