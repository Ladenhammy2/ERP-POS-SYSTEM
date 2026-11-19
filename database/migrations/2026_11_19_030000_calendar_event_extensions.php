<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            // All-day flag — stored as 00:00–23:59 times (columns stay NOT
            // NULL); the flag makes every surface treat it as day-scoped.
            $table->boolean('is_all_day')->default(false)->after('is_private');
            // Cancel reason — user-stated, kept with the cancelled record.
            $table->text('cancellation_reason')->nullable()->after('cancelled_at');
        });

        Schema::table('meeting_user', function (Blueprint $table) {
            // Per-user reminder offsets (minutes before start); NULL = the
            // company's system defaults. Values must be a subset of the
            // policy's allowed reminder_minutes.
            $table->json('custom_reminders')->nullable()->after('reminder_30m_sent_at');
            // {offsetMinutes: sentAtIso} — tracks sends for any offset,
            // including ones the legacy sent_at columns don't cover.
            $table->json('reminders_sent')->nullable()->after('custom_reminders');
            // RSVP comment — the attendee's own words, verbatim.
            $table->string('rsvp_comment', 1000)->nullable()->after('rsvp_status');
        });

        Schema::table('holidays', function (Blueprint $table) {
            // Lifecycle — withdrawn rows stay on record (audit) but stop
            // counting as holidays everywhere.
            $table->string('status', 20)->default('confirmed')->after('is_recurring'); // planned | confirmed | withdrawn
            $table->text('withdrawn_reason')->nullable()->after('status');
        });

        Schema::table('users', function (Blueprint $table) {
            // ICS subscription link token — the URL carries only this
            // unguessable key; the feed is read-only and own-scoped.
            $table->string('calendar_feed_token', 64)->nullable()->unique()->after('remember_token');
        });
    }

    public function down(): void
    {
        Schema::table('meetings', function (Blueprint $table) {
            $table->dropColumn(['is_all_day', 'cancellation_reason']);
        });
        Schema::table('meeting_user', function (Blueprint $table) {
            $table->dropColumn(['custom_reminders', 'reminders_sent', 'rsvp_comment']);
        });
        Schema::table('holidays', function (Blueprint $table) {
            $table->dropColumn(['status', 'withdrawn_reason']);
        });
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('calendar_feed_token');
        });
    }
};
