<?php

namespace App\Models\HRMbot;


use App\Models\BelongsToCompany;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Meeting extends Model
{
    use HasFactory, BelongsToCompany;

    protected static function branchScopeIncludesSharedRows(): bool
    {
        // Meetings are shared calendar records — a company-level (NULL)
        // meeting must stay visible to every branch, not just
        // unrestricted users.
        return true;
    }

    protected $fillable = [
        'company_id',
        'branch_id',
        'title',
        'description',
        'agenda',
        'meeting_date',
        'start_time',
        'end_time',
        'type',
        'status',
        'location',
        'meeting_link',
        'organizer_user_id',
        'created_by',
        'updated_by',
        'is_private',
        'is_all_day',
        'client_request_id',
        'completed_at',
        'cancelled_at',
        'cancellation_reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'meeting_date' => 'date:Y-m-d',
            'is_private' => 'boolean',
            'is_all_day' => 'boolean',
            'completed_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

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

    public function attendees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'meeting_user')
            ->withPivot(['rsvp_status', 'rsvp_comment', 'notified_at', 'reminder_1h_sent_at', 'reminder_30m_sent_at', 'started_notification_sent_at', 'completed_notification_sent_at', 'custom_reminders', 'reminders_sent'])
            ->withTimestamps();
    }
}
