<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // activity_participants — needs company_id and branch_id
        if (Schema::hasTable('activity_participants')) {
            Schema::table('activity_participants', function (Blueprint $table) {
                if (!Schema::hasColumn('activity_participants', 'company_id')) {
                    $table->foreignId('company_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
                    $table->index('company_id');
                }
                if (!Schema::hasColumn('activity_participants', 'branch_id')) {
                    $table->foreignId('branch_id')->nullable()->after('company_id')->constrained('branches')->nullOnDelete();
                    $table->index('branch_id');
                }
            });
        }

        // activity_media — needs company_id and branch_id
        if (Schema::hasTable('activity_media')) {
            Schema::table('activity_media', function (Blueprint $table) {
                if (!Schema::hasColumn('activity_media', 'company_id')) {
                    $table->foreignId('company_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
                    $table->index('company_id');
                }
                if (!Schema::hasColumn('activity_media', 'branch_id')) {
                    $table->foreignId('branch_id')->nullable()->after('company_id')->constrained('branches')->nullOnDelete();
                    $table->index('branch_id');
                }
            });
        }

        // activity_feedback — needs company_id and branch_id
        if (Schema::hasTable('activity_feedback')) {
            Schema::table('activity_feedback', function (Blueprint $table) {
                if (!Schema::hasColumn('activity_feedback', 'company_id')) {
                    $table->foreignId('company_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
                    $table->index('company_id');
                }
                if (!Schema::hasColumn('activity_feedback', 'branch_id')) {
                    $table->foreignId('branch_id')->nullable()->after('company_id')->constrained('branches')->nullOnDelete();
                    $table->index('branch_id');
                }
            });
        }

        // activity_badges — has company_id, needs branch_id
        if (Schema::hasTable('activity_badges') && !Schema::hasColumn('activity_badges', 'branch_id')) {
            Schema::table('activity_badges', function (Blueprint $table) {
                $table->foreignId('branch_id')->nullable()->after('company_id')->constrained('branches')->nullOnDelete();
                $table->index('branch_id');
            });
        }

        // activity_user_badges — needs company_id and branch_id
        if (Schema::hasTable('activity_user_badges')) {
            Schema::table('activity_user_badges', function (Blueprint $table) {
                if (!Schema::hasColumn('activity_user_badges', 'company_id')) {
                    $table->foreignId('company_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
                    $table->index('company_id');
                }
                if (!Schema::hasColumn('activity_user_badges', 'branch_id')) {
                    $table->foreignId('branch_id')->nullable()->after('company_id')->constrained('branches')->nullOnDelete();
                    $table->index('branch_id');
                }
            });
        }
    }

    public function down(): void
    {
        $tables = ['activity_participants', 'activity_media', 'activity_feedback', 'activity_user_badges'];

        foreach (array_reverse($tables) as $tableName) {
            if (Schema::hasTable($tableName)) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    if (Schema::hasColumn($tableName, 'branch_id')) {
                        $table->dropForeign(['branch_id']);
                        $table->dropIndex(['branch_id']);
                        $table->dropColumn('branch_id');
                    }
                    if (Schema::hasColumn($tableName, 'company_id')) {
                        $table->dropForeign(['company_id']);
                        $table->dropIndex(['company_id']);
                        $table->dropColumn('company_id');
                    }
                });
            }
        }

        if (Schema::hasTable('activity_badges') && Schema::hasColumn('activity_badges', 'branch_id')) {
            Schema::table('activity_badges', function (Blueprint $table) {
                $table->dropForeign(['branch_id']);
                $table->dropIndex(['branch_id']);
                $table->dropColumn('branch_id');
            });
        }
    }
};
