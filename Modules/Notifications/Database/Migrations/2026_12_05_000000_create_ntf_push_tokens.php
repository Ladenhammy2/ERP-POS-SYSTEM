<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Mobile push (FCM):
 *  - ntf_push_tokens          — one row per device registration; a token
 *    belongs to exactly one user (re-registering on another login moves it)
 *  - ntf_templates.auto_send_push — per-trigger toggle; push reuses the
 *    in-app title/body, so existing bell alerts start out pushing too
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ntf_push_tokens')) {
            Schema::create('ntf_push_tokens', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('token', 512)->unique();
                $table->string('platform', 20)->default('android');
                $table->string('device_name', 120)->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasColumn('ntf_templates', 'auto_send_push')) {
            Schema::table('ntf_templates', function (Blueprint $table) {
                $table->boolean('auto_send_push')->default(false)->after('auto_send_in_app');
            });

            DB::table('ntf_templates')->where('auto_send_in_app', true)->update(['auto_send_push' => true]);
        }
    }

    public function down(): void
    {
        // Intentionally left intact — module removal keeps data for reinstall.
    }
};
