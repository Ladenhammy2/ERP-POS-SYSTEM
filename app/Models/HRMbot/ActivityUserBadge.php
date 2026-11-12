<?php

namespace App\Models\HRMbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use App\Models\BelongsToCompany;

class ActivityUserBadge extends Model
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
        'user_id',
        'activity_id',
        'badge_id',
        'company_id',
        'branch_id',
        'engagement_points',
        'awarded_at',
        'certificate_url',
    ];

    protected $casts = [
        'awarded_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function badge(): BelongsTo
    {
        return $this->belongsTo(ActivityBadge::class, 'badge_id');
    }
}
