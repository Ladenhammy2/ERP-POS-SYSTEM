<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Repair module tables — rep_* prefix.
 *
 * Convention: module tables are never dropped on removal, so reinstalling
 * resumes with data intact. `down()` is provided for explicit rollback only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('rep_brands')) {
            Schema::create('rep_brands', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable();
                $table->string('name');
                $table->string('category')->nullable(); // phone|laptop|appliance|...
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['company_id', 'name']);
            });
        }

        if (! Schema::hasTable('rep_device_models')) {
            Schema::create('rep_device_models', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('brand_id')->constrained('rep_brands')->cascadeOnDelete();
                $table->string('name');
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['brand_id', 'name']);
            });
        }

        if (! Schema::hasTable('rep_devices')) {
            // Reusable per-customer device registry — a repeat repair on the
            // same serial reuses the device row instead of duplicating data.
            Schema::create('rep_devices', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('brand_id')->nullable()->constrained('rep_brands')->nullOnDelete();
                $table->foreignId('model_id')->nullable()->constrained('rep_device_models')->nullOnDelete();
                $table->string('serial_imei')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'serial_imei']);
                $table->index('customer_id');
            });
        }

        if (! Schema::hasTable('rep_statuses')) {
            Schema::create('rep_statuses', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->string('name');
                $table->string('color', 20)->default('#6b7280'); // hex for UI chips
                $table->unsignedInteger('sort_order')->default(0);
                $table->boolean('is_default')->default(false);   // intake default
                $table->boolean('is_terminal')->default(false);  // delivered/cancelled
                $table->boolean('notify_customer')->default(false);
                $table->timestamps();

                $table->unique(['company_id', 'name']);
            });
        }

        if (! Schema::hasTable('rep_checklists')) {
            // Inspection checklist templates; `items` is a JSON array of
            // {label} entries evaluated on intake.
            Schema::create('rep_checklists', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->string('name');
                $table->foreignId('brand_id')->nullable()->constrained('rep_brands')->nullOnDelete();
                $table->json('items');
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rep_job_sheets')) {
            Schema::create('rep_job_sheets', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('job_sheet_no', 50);
                $table->foreignId('customer_id')->constrained('customers')->cascadeOnDelete();
                $table->foreignId('device_id')->nullable()->constrained('rep_devices')->nullOnDelete();

                // Denormalized device snapshot so the job still reads correctly
                // if the shared device/brand/model rows change later.
                $table->foreignId('brand_id')->nullable()->constrained('rep_brands')->nullOnDelete();
                $table->foreignId('model_id')->nullable()->constrained('rep_device_models')->nullOnDelete();
                $table->string('serial_imei')->nullable();
                // Encrypted at rest via the model's 'encrypted' cast — the API
                // never returns plaintext; reveal is permission-gated + audited.
                $table->text('device_password')->nullable();
                $table->text('condition_notes')->nullable();
                $table->foreignId('checklist_id')->nullable()->constrained('rep_checklists')->nullOnDelete();
                // JSON: [{label, checked, note}] — intake inspection results.
                $table->json('checklist_results')->nullable();
                $table->text('issue_description')->nullable();
                $table->text('technician_notes')->nullable();

                $table->foreignId('technician_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('status_id')->nullable()->constrained('rep_statuses')->nullOnDelete();
                $table->dateTime('expected_delivery_at')->nullable();
                $table->decimal('estimated_charge', 16, 4)->nullable();

                // One-way link to the core sale created at billing. Unique —
                // one invoice per job; lives module-side so sales is untouched.
                $table->foreignId('sale_id')->nullable()->unique()->constrained('sales')->nullOnDelete();

                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();

                $table->unique(['company_id', 'job_sheet_no']);
                $table->index(['company_id', 'status_id']);
                $table->index('technician_id');
            });
        }

        if (! Schema::hasTable('rep_job_parts')) {
            // Pre-invoice allocations — no stock moves until status='used',
            // which happens inside the billing transaction.
            Schema::create('rep_job_parts', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('job_sheet_id')->constrained('rep_job_sheets')->cascadeOnDelete();
                $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
                $table->decimal('quantity', 16, 4);
                $table->decimal('unit_price', 16, 4)->default(0);
                $table->enum('status', ['estimated', 'allocated', 'used', 'cancelled'])->default('allocated');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('rep_job_status_logs')) {
            Schema::create('rep_job_status_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->foreignId('job_sheet_id')->constrained('rep_job_sheets')->cascadeOnDelete();
                $table->foreignId('from_status_id')->nullable()->constrained('rep_statuses')->nullOnDelete();
                $table->foreignId('to_status_id')->nullable()->constrained('rep_statuses')->nullOnDelete();
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->string('note')->nullable();
                $table->timestamps();

                $table->index('job_sheet_id');
            });
        }

        if (! Schema::hasTable('rep_settings')) {
            Schema::create('rep_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->unique();

                // Job-sheet numbering: {prefix}-{YYYY}-{seq}, e.g. REP-2026-0001
                $table->string('job_sheet_prefix', 20)->default('REP');
                $table->unsignedBigInteger('job_sheet_next_no')->default(1);

                // Documents
                $table->text('terms_and_conditions')->nullable();
                $table->string('barcode_type', 20)->default('qr'); // qr|code128|none
                $table->string('paper_size', 10)->default('A4');   // A4|A5|thermal

                // Billing defaults — service products (track_stock=false) that
                // labor/diagnostic lines post against. Nullable until seeded.
                $table->unsignedBigInteger('labor_product_id')->nullable();
                $table->unsignedBigInteger('diagnostic_product_id')->nullable();
                $table->unsignedBigInteger('post_invoice_status_id')->nullable();

                // Status-change notification templates (module-owned; delivery
                // goes through the Notifications dispatcher when installed).
                $table->string('notify_subject')->nullable();
                $table->text('notify_email_body')->nullable();
                $table->text('notify_sms_body')->nullable();
                $table->text('notify_whatsapp_body')->nullable();
                $table->boolean('notify_email_enabled')->default(false);
                $table->boolean('notify_sms_enabled')->default(false);
                $table->boolean('notify_whatsapp_enabled')->default(false);
                $table->boolean('notify_in_app_enabled')->default(true);

                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('rep_job_status_logs');
        Schema::dropIfExists('rep_job_parts');
        Schema::dropIfExists('rep_job_sheets');
        Schema::dropIfExists('rep_settings');
        Schema::dropIfExists('rep_checklists');
        Schema::dropIfExists('rep_statuses');
        Schema::dropIfExists('rep_devices');
        Schema::dropIfExists('rep_device_models');
        Schema::dropIfExists('rep_brands');
    }
};
