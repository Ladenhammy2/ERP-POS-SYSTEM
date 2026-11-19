<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deliveries', function (Blueprint $table) {
            // Address quality — informal addresses cause most failed
            // deliveries. Landmarks are plain text, sanitised on write.
            $table->string('pickup_landmark')->nullable()->after('pickup_contact_phone');
            $table->string('delivery_landmark')->nullable()->after('delivery_contact_phone');
            // Phone confirmation before dispatch — policy-gated.
            $table->timestamp('contact_confirmed_at')->nullable()->after('notes');
            $table->unsignedBigInteger('contact_confirmed_by')->nullable()->after('contact_confirmed_at');
            // Chain of custody — seal recorded at dispatch.
            $table->string('seal_number', 64)->nullable()->after('signature');
            $table->foreign('contact_confirmed_by')->references('id')->on('users')->nullOnDelete();
        });

        // Saved-address book — per employee, company-scoped.
        Schema::create('delivery_addresses', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->unsignedBigInteger('employee_id')->index();
            $table->string('label');
            $table->string('location');
            $table->string('landmark')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_phone', 50)->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'label']);
            $table->foreign('company_id')->references('id')->on('companies')->cascadeOnDelete();
            $table->foreign('employee_id')->references('id')->on('employees')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('delivery_addresses');
        Schema::table('deliveries', function (Blueprint $table) {
            $table->dropForeign(['contact_confirmed_by']);
            $table->dropColumn(['pickup_landmark', 'delivery_landmark',
                'contact_confirmed_at', 'contact_confirmed_by', 'seal_number']);
        });
    }
};
