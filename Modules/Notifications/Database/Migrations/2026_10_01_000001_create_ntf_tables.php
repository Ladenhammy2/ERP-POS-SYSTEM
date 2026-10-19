<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ntf_templates')) {
            Schema::create('ntf_templates', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->string('template_for', 100);
                $table->string('label');
                $table->string('audience', 20)->default('customer'); // customer|supplier|internal
                $table->string('email_subject')->nullable();
                $table->text('email_body')->nullable();
                $table->text('sms_body')->nullable();
                $table->text('whatsapp_body')->nullable();
                $table->string('in_app_title')->nullable();
                $table->text('in_app_body')->nullable();
                $table->boolean('auto_send_email')->default(false);
                $table->boolean('auto_send_sms')->default(false);
                $table->boolean('auto_send_whatsapp')->default(false);
                $table->boolean('auto_send_in_app')->default(false);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['company_id', 'template_for']);
            });
        }

        if (! Schema::hasTable('ntf_logs')) {
            Schema::create('ntf_logs', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->index();
                $table->unsignedBigInteger('branch_id')->nullable()->index();
                $table->string('channel', 20); // email|sms|whatsapp|in_app
                $table->string('template_for', 100);
                $table->string('recipient_address')->nullable(); // email/phone/user id
                $table->string('recipient_name')->nullable();
                $table->string('subject')->nullable();
                $table->text('message_body');
                $table->string('status', 20)->default('queued'); // queued|sent|failed
                $table->text('error_message')->nullable();
                $table->nullableMorphs('notifiable'); // source document (sale, payment, ...)
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamps();

                $table->index(['company_id', 'status']);
                $table->index(['company_id', 'channel']);
            });
        }

        if (! Schema::hasTable('ntf_settings')) {
            Schema::create('ntf_settings', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('company_id')->unique();
                // Email: 'system' uses the app mailer; 'custom' overrides SMTP.
                $table->string('email_mode', 20)->default('system');
                $table->string('email_from_name')->nullable();
                $table->string('email_from_address')->nullable();
                $table->json('smtp_config')->nullable(); // host/port/encryption/username/password
                $table->json('sms_config')->nullable();  // url/method/headers/auth/params mapping
                $table->json('whatsapp_config')->nullable(); // url/token/instance/param names
                $table->json('internal_recipient_ids')->nullable(); // user ids for internal alerts
                $table->string('low_stock_schedule', 20)->default('hourly'); // hourly|daily|off
                $table->string('daily_summary_time', 5)->default('21:00');
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        // Intentionally left intact — module removal keeps data for reinstall.
    }
};
