<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('ntf_logs') && ! Schema::hasColumn('ntf_logs', 'payload')) {
            Schema::table('ntf_logs', function (Blueprint $table) {
                $table->json('payload')->nullable()->after('message_body'); // structured extras (e.g. low-stock items)
            });
        }
    }

    public function down(): void
    {
        // Intentionally left intact — module removal keeps data for reinstall.
    }
};
