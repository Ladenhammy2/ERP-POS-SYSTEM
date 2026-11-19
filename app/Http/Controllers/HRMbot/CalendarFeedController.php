<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\HRMbot\CalendarFeedService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Personal ICS subscription feed — the URL is the credential (an
 * unguessable per-user token, revocable by rotating it). Read-only,
 * own-scoped: the feed never shows anything the user couldn't see
 * in the app.
 */
class CalendarFeedController extends Controller
{
    public function ics(Request $request, string $token, CalendarFeedService $feed): Response
    {
        $user = User::where('calendar_feed_token', $token)->first();
        if (! $user) {
            abort(404);
        }

        $company = $user->companies()->find(session('current_company_id'))
            ?? $user->companies()->first();
        $tz = $company?->timezone ?? config('app.timezone', 'UTC');

        $from = Carbon::now($tz)->subDays(30);
        $to = Carbon::now($tz)->addDays(90);
        $layers = array_filter(explode(',', (string) $request->query('layers', '')));
        $items = collect($feed->for($user, $from, $to));
        if ($layers) {
            $items = $items->whereIn('layer', $layers);
        }

        $esc = fn (string $s) => str_replace(
            ["\\", ';', ',', "\r\n", "\n"],
            ['\\\\', '\;', '\,', '\n', '\n'],
            $s
        );

        $lines = [
            'BEGIN:VCALENDAR', 'VERSION:2.0',
            'PRODID:-//pay//calendar-feed//EN',
            'CALSCALE:GREGORIAN', 'X-WR-TIMEZONE:' . $tz,
        ];
        foreach ($items as $item) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . $item['layer'] . '-' . md5(json_encode($item)) . '@pay';
            if ($item['layer'] === 'meeting' && preg_match('/(\d{2}:\d{2})–(\d{2}:\d{2})/', (string) $item['detail'], $t)) {
                $lines[] = 'DTSTART;TZID=' . $tz . ':' . str_replace('-', '', $item['date']) . 'T' . str_replace(':', '', $t[1]) . '00';
                $lines[] = 'DTEND;TZID=' . $tz . ':' . str_replace('-', '', $item['date']) . 'T' . str_replace(':', '', $t[2]) . '00';
            } else {
                // All-day layers (holiday, leave, rest_day, documents).
                $lines[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', $item['date']);
                $lines[] = 'DTEND;VALUE=DATE:' . str_replace('-', '', Carbon::parse($item['date'])->addDay()->toDateString());
            }
            $lines[] = 'SUMMARY:' . $esc($item['label']);
            if (! empty($item['detail'])) {
                $lines[] = 'DESCRIPTION:' . $esc($item['detail']);
            }
            $lines[] = 'CATEGORIES:' . strtoupper((string) $item['layer']);
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return response(implode("\r\n", $lines) . "\r\n", 200, [
            'Content-Type' => 'text/calendar; charset=utf-8',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }
}
