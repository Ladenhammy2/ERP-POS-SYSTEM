<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // RFID device punches were mislabeled source=WEB — the ingestor now
        // writes this value honestly.
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->enum('source', ['WEB', 'MOBILE_APP', 'KIOSK', 'BIOMETRIC', 'RFID', 'MANUAL'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->enum('source', ['WEB', 'MOBILE_APP', 'KIOSK', 'BIOMETRIC', 'MANUAL'])->change();
        });
    }
};
