<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Offline-payment support — platform settings (sa_settings) and the
 * tenant-facing payer note on payment submissions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sa_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        Schema::table('sa_payments', function (Blueprint $table) {
            $table->text('payer_note')->nullable()->after('reference');
            $table->index(['status', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('sa_payments', function (Blueprint $table) {
            $table->dropIndex(['status', 'created_at']);
            $table->dropColumn('payer_note');
        });
        Schema::dropIfExists('sa_settings');
    }
};
