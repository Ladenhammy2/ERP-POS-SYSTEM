<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * R1 — the in-app bell lived on Laravel's `notifications` table which has
 * no company_id column; the company filter was advisory (a JSON key inside
 * `data` a notification type could simply forget to set). This adds a real
 * column, back-fills it from `data.company_id`, and — paired with the
 * NotificationSent listener in AppServiceProvider — makes every future
 * database notification company-attributed by default.
 *
 * NULL stays meaningful: user-level alerts (password changed, security
 * notices) carry no company and surface in every company context.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notifications', 'company_id')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->unsignedBigInteger('company_id')->nullable()->after('notifiable_id');
                $table->index('company_id');
                $table->foreign('company_id')->references('id')->on('companies')->nullOnDelete();
            });
        }

        // Back-fill from the legacy JSON key — portable across MySQL and
        // SQLite (JSON_EXTRACT on the whole `data` blob then read the key).
        DB::table('notifications')->whereNull('company_id')
            ->orderBy('id')
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $data = json_decode($row->data ?? '', true);
                    $cid = is_array($data) ? ($data['company_id'] ?? null) : null;
                    if ($cid !== null) {
                        DB::table('notifications')
                            ->where('id', $row->id)
                            ->update(['company_id' => (int) $cid]);
                    }
                }
            });
    }

    public function down(): void
    {
        if (Schema::hasColumn('notifications', 'company_id')) {
            Schema::table('notifications', function (Blueprint $table) {
                $table->dropForeign(['company_id']);
                $table->dropIndex(['company_id']);
                $table->dropColumn('company_id');
            });
        }
    }
};
