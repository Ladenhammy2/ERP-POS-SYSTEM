<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('acc_journals')) {
            return;
        }

        Schema::table('acc_journals', function (Blueprint $table) {
            $table->index(['company_id', 'status', 'entry_date'], 'acc_journals_company_status_entry_date_idx');
            $table->index(['company_id', 'source_type', 'entry_date'], 'acc_journals_company_source_entry_date_idx');
            $table->index(['company_id', 'created_by', 'entry_date'], 'acc_journals_company_creator_entry_date_idx');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('acc_journals')) {
            return;
        }

        Schema::table('acc_journals', function (Blueprint $table) {
            $table->dropIndex('acc_journals_company_status_entry_date_idx');
            $table->dropIndex('acc_journals_company_source_entry_date_idx');
            $table->dropIndex('acc_journals_company_creator_entry_date_idx');
        });
    }
};
