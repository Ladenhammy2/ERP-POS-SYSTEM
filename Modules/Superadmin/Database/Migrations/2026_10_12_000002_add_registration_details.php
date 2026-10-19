<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rich self-registration extras — UltimatePOS-style wizard fields that
 * have no core column (start date, alternate phone, landmark, tax labels,
 * 2nd tax number, FY start month, stock costing preference, owner prefix)
 * live in sa_company_meta.registration_data so the core `companies` table
 * stays untouched. `users.username` gets a real column for uniqueness.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sa_company_meta', function (Blueprint $table) {
            $table->json('registration_data')->nullable()->after('owner_user_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('username')->nullable()->unique()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('sa_company_meta', function (Blueprint $table) {
            $table->dropColumn('registration_data');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }
};
