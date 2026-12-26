<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Package storage cap — same convention as branch/user/product/invoice
 * limits (NULL = unlimited), expressed in megabytes. Enforced by
 * SecureUpload via SubscriptionGate::storageLimitBytes(); usage is the
 * company_storage_usage counter reconciled nightly by storage:reconcile.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sa_packages', function (Blueprint $table) {
            if (! Schema::hasColumn('sa_packages', 'storage_limit_mb')) {
                $table->unsignedInteger('storage_limit_mb')->nullable()->after('invoice_limit');
            }
        });
    }

    public function down(): void
    {
        Schema::table('sa_packages', function (Blueprint $table) {
            $table->dropColumn('storage_limit_mb');
        });
    }
};
