<?php

namespace App\Models\HRMbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use App\Models\BelongsToCompany;

class ActivityFeedback extends Model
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
        'rating',
        'comments',
        'is_anonymous',
        'submitted_at',
    ];

    protected $casts = [
        'submitted_at' => 'datetime',
        'is_anonymous' => 'boolean',
    ];

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Anonymity is display-level: user_id stays on the row for ownership and
     * duplicate enforcement, but anonymous rows serialize without identity.
     * Callers resolving ownership (my_feedback) must do so BEFORE masking
     * the collection — this nulls the attribute on the loaded instance.
     */
    public function maskIfAnonymous(): static
    {
        if ($this->is_anonymous) {
            $this->user_id = null;
            $this->unsetRelation('user');
        }

        return $this;
    }
}
