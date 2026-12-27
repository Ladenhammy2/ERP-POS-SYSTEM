<?php

namespace App\Models\HRMbot;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Models\User;
use App\Models\BelongsToCompany;

class ActivityMedia extends Model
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
        'uploader_id',
        'company_id',
        'branch_id',
        'media_type',
        'file_url',
        'caption',
        'is_approved',
    ];

    protected $casts = [
        'is_approved' => 'boolean',
    ];

    /**
     * R3 — media bytes live on the private `local` disk; `file_url` always
     * resolves to the scoped `api/activity-media/{id}/file` endpoint, so a
     * media link only serves inside the owner's company/branch slice. The
     * stored value is the raw local key (`activity-media/{hash}`) for new
     * uploads or the legacy `/storage/activity-media/…` URL, which the
     * endpoint migrates to private storage on first fetch.
     */
    public function getFileUrlAttribute($value): ?string
    {
        return $value ? \App\Support\AppUrl::rootRelative("api/activity-media/{$this->id}/file") : $value;
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }
}
