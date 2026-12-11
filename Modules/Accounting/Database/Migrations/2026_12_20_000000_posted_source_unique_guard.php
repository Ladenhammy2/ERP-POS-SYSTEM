<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * ACC-002 — double-post backstop.
 *
 * LedgerService::post() checked "is there already a posted journal for this
 * source?" BEFORE inserting — a check-then-act window two concurrent posts
 * could both pass, producing duplicate posted journals for one source
 * document (double-counted revenue/AR/COGS). There was no DB constraint.
 *
 * This adds a STORED generated column that is non-NULL only for POSTED
 * journals carrying a source reference:
 *
 *   posted_source_key = company_id:source_type:source_id   (status='posted')
 *                     = NULL                               (draft/voided/no source)
 *
 * A UNIQUE index on it makes a second posted journal for the same source a
 * hard duplicate-key error (post() catches it and returns the winner's
 * journal). Drafts, voided originals, source-less manual entries and
 * repeated opening-balance batches all yield NULL — unlimited as intended.
 * A reposted source still gets its replacement: the old journal's key flips
 * to NULL when it is voided, freeing the key for the new posted row.
 *
 * If pre-existing duplicate posted journals exist, the index creation will
 * fail — resolve them first (void the duplicates) or run
 * accounting:verify + fix manually.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            DB::statement("ALTER TABLE acc_journals ADD COLUMN posted_source_key TEXT
                GENERATED ALWAYS AS (
                    CASE WHEN status = 'posted' AND source_type IS NOT NULL AND source_id IS NOT NULL
                         THEN company_id || ':' || source_type || ':' || source_id
                         ELSE NULL END
                ) STORED");
            DB::statement('CREATE UNIQUE INDEX acc_journals_posted_source_unique ON acc_journals (posted_source_key)');
        } else {
            DB::statement("ALTER TABLE acc_journals ADD COLUMN posted_source_key VARCHAR(190)
                GENERATED ALWAYS AS (
                    CASE WHEN status = 'posted' AND source_type IS NOT NULL AND source_id IS NOT NULL
                         THEN CONCAT(company_id, ':', source_type, ':', source_id)
                         ELSE NULL END
                ) STORED");
            DB::statement('ALTER TABLE acc_journals ADD UNIQUE INDEX acc_journals_posted_source_unique (posted_source_key)');
        }
    }

    public function down(): void
    {
        Schema::table('acc_journals', function ($table) {
            $table->dropUnique('acc_journals_posted_source_unique');
            $table->dropColumn('posted_source_key');
        });
    }
};
