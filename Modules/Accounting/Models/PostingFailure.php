<?php

namespace Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BelongsToCompany;

/**
 * One row per operational source whose journal posting failed inside
 * PostingService::safely. Written in the same transaction as the operation
 * so the gap is durable state; deleted by the next successful post of the
 * same source (self-healing on repost/backfill).
 */
class PostingFailure extends Model
{
    use BelongsToCompany;

    protected $table = 'acc_posting_failures';

    protected $fillable = [
        'company_id',
        'source_type',
        'source_id',
        'error',
        'notified_at',
    ];

    protected $casts = [
        'notified_at' => 'datetime',
    ];
}
