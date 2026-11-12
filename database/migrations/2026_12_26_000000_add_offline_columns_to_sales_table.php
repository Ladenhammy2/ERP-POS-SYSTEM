<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            // POS offline-sync provenance: the terminal queues sales in an
            // IndexedDB outbox with a provisional OFF-{device}-{seq} ref and
            // replays them through api/offline/sync when connectivity
            // returns. `occurred_at` is the true sale time (sale_date is
            // kept for reporting; occurred_at preserves the exact stamp).
            $table->string('offline_ref', 64)->nullable()->after('client_request_id')->index();
            $table->string('source', 32)->nullable()->after('offline_ref');
            $table->dateTime('occurred_at')->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->dropIndex(['offline_ref']);
            $table->dropColumn(['offline_ref', 'source', 'occurred_at']);
        });
    }
};
