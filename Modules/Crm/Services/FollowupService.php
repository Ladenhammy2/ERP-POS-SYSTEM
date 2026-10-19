<?php

namespace Modules\Crm\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Modules\Crm\Models\CrmFollowup;

class FollowupService
{
    /** Cap on materialized recurring occurrences per creation batch. */
    private const MAX_OCCURRENCES = 52;

    /**
     * Create a follow-up; when is_recurring is set, materialize the
     * future occurrences in one batch. Returns the created models
     * (first element is the primary follow-up).
     *
     * @return \Illuminate\Support\Collection<int, CrmFollowup>
     */
    public function create(array $attributes): \Illuminate\Support\Collection
    {
        $attributes['end_datetime'] ??= Carbon::parse($attributes['start_datetime'])->addMinutes(30);

        return DB::transaction(function () use ($attributes) {
            $created = collect([CrmFollowup::create($attributes)]);

            if (! empty($attributes['is_recurring'])
                && ! empty($attributes['recurrence_interval'])
                && ! empty($attributes['recurrence_type'])) {
                $interval = (int) $attributes['recurrence_interval'];
                $type = $attributes['recurrence_type'];
                $start = Carbon::parse($attributes['start_datetime']);
                $end = Carbon::parse($attributes['end_datetime']);
                $durationMinutes = $start->diffInMinutes($end);

                for ($i = 1; $i < self::MAX_OCCURRENCES; $i++) {
                    $next = $this->advance($start, $interval * $i, $type);
                    $occurrence = $attributes;
                    // client_request_id belongs to the REQUEST, not each
                    // materialized row — copying it would collide on the
                    // (company_id, client_request_id) unique index.
                    unset($occurrence['is_recurring'], $occurrence['recurrence_interval'], $occurrence['recurrence_type'], $occurrence['client_request_id']);
                    $occurrence['start_datetime'] = $next;
                    $occurrence['end_datetime'] = (clone $next)->addMinutes($durationMinutes);

                    $created->push(CrmFollowup::create($occurrence));
                }
            }

            return $created;
        });
    }

    /**
     * Flip scheduled follow-ups whose end time has passed to 'overdue'.
     */
    public function markOverdue(): int
    {
        return CrmFollowup::withoutGlobalScopes()
            ->where('status', 'scheduled')
            ->where('end_datetime', '<', now())
            ->update(['status' => 'overdue']);
    }

    private function advance(Carbon $from, int $amount, string $type): Carbon
    {
        return match ($type) {
            'weeks' => (clone $from)->addWeeks($amount),
            'months' => (clone $from)->addMonths($amount),
            default => (clone $from)->addDays($amount),
        };
    }
}
