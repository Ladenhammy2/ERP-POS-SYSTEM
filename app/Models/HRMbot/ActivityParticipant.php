<?php

namespace App\Models\HRMbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use App\Models\BelongsToCompany;

class ActivityParticipant extends Model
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
        'activity_id',
        'user_id',
        'company_id',
        'branch_id',
        'rsvp_status',
        'attendance_status',
        'check_in_time',
        'ticket_hash',
        'dietary_or_special_notes',
        'plus_ones',
        'notified_at',
        'reminder_sent_at',
        'reminder_1h_sent_at',
    ];

    protected $casts = [
        'check_in_time' => 'datetime',
        'notified_at' => 'datetime',
        'reminder_sent_at' => 'datetime',
        'reminder_1h_sent_at' => 'datetime',
    ];

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
