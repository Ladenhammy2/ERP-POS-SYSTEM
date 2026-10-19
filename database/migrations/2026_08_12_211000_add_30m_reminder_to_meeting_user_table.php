<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('meeting_user', function (Blueprint $table) {
            $table->renameColumn('reminder_sent_at', 'reminder_1h_sent_at');
            $table->timestamp('reminder_30m_sent_at')->nullable()->after('reminder_1h_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('meeting_user', function (Blueprint $table) {
            $table->dropColumn('reminder_30m_sent_at');
            $table->renameColumn('reminder_1h_sent_at', 'reminder_sent_at');
        });
    }
};
