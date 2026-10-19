<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per minute per scope: company_id NULL = the server-level
        // sample (cpu/mem/disk/db/queue/response), company_id set = that
        // company's business counters for the minute. Charts read these.
        Schema::create('sm_system_metrics', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->timestamp('captured_at')->index();
            $table->float('cpu_load_1')->nullable();
            $table->float('cpu_load_5')->nullable();
            $table->float('cpu_load_15')->nullable();
            $table->float('mem_pct')->nullable();
            $table->float('disk_used_pct')->nullable();
            $table->float('db_size_mb')->nullable();
            $table->unsignedInteger('db_threads')->nullable();
            $table->unsignedInteger('queue_pending')->nullable();
            $table->unsignedInteger('queue_failed')->nullable();
            $table->unsignedInteger('resp_ms_avg')->nullable();
            $table->unsignedInteger('active_sessions')->nullable();
            $table->unsignedInteger('active_users')->nullable();
            $table->unsignedInteger('open_registers')->nullable();
            $table->unsignedInteger('sales_last_min')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sm_system_metrics');
    }
};
