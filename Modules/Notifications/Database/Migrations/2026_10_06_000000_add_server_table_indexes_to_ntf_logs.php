<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ntf_logs')) {
            return;
        }

        Schema::table('ntf_logs', function (Blueprint $table) {
            $table->index(['company_id', 'created_at'], 'ntf_logs_company_created_at_idx');
            $table->index(['company_id', 'template_for', 'created_at'], 'ntf_logs_company_template_created_at_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('ntf_logs')) {
            return;
        }

        Schema::table('ntf_logs', function (Blueprint $table) {
            $table->dropIndex('ntf_logs_company_created_at_idx');
            $table->dropIndex('ntf_logs_company_template_created_at_idx');
        });
    }
};
