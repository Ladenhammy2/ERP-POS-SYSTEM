<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A11: client-minted idempotency key — a double-click, retry or
        // replayed POST of a manual money entry produces exactly one
        // journal. NULLs are never deduplicated (MySQL/SQLite both allow
        // multiple NULLs in a unique index).
        Schema::table('acc_journals', function (Blueprint $table) {
            $table->string('client_request_id', 64)->nullable()->after('source_id');
            $table->unique(['company_id', 'client_request_id'], 'acc_journals_client_request_unique');
        });

        // A10: purchase_payment journals posted before purchase_payments
        // gained branch_id carry NULL — attribute them from the payment so
        // branch-filtered reports and restricted-user reposts see them.
        DB::table('acc_journals as j')
            ->where('j.source_type', 'purchase_payment')
            ->whereNull('j.branch_id')
            ->whereExists(fn ($q) => $q->select(DB::raw(1))
                ->from('purchase_payments as p')
                ->whereColumn('p.id', 'j.source_id')
                ->whereNotNull('p.branch_id'))
            ->update([
                'branch_id' => DB::raw('(SELECT p2.branch_id FROM purchase_payments p2 WHERE p2.id = j.source_id)'),
            ]);
    }

    public function down(): void
    {
        Schema::table('acc_journals', function (Blueprint $table) {
            $table->dropUnique('acc_journals_client_request_unique');
            $table->dropColumn('client_request_id');
        });
    }
};
