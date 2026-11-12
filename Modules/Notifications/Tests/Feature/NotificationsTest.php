<?php

namespace Modules\Notifications\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\Permission;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Notifications\Database\Seeders\NotificationsSeeder;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Support\TagParser;
use Modules\Notifications\Services\DispatchService;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Test Co'): Company
    {
        return Company::create(['name' => $name, 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeAdmin(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);
        Session::put('auth.password_confirmed_at', time());

        return $user;
    }

    private function makeRestrictedUser(Company $company, array $permissionCodes): User
    {
        $role = Role::create(['name' => 'Staff', 'code' => 'staff', 'status' => 'active']);
        foreach ($permissionCodes as $code) {
            $role->permissions()->attach(
                Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active'])
            );
        }

        $user = User::factory()->create(['role' => 'staff']);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);
        Session::put('auth.password_confirmed_at', time());

        return $user;
    }

    private function makeSale(Company $company, ?Customer $customer = null): Sale
    {
        return Sale::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => null,
            'invoice_no' => 'INV-' . uniqid(),
            'customer_id' => $customer?->id,
            'sale_date' => now()->toDateString(),
            'status' => 'COMPLETED',
            'payment_status' => 'UNPAID',
            'gross_subtotal' => 100,
            'discount_total' => 0,
            'net_subtotal' => 100,
            'tax_total' => 0,
            'grand_total' => 100,
            'amount_paid' => 0,
            'balance_due' => 100,
            'total_returned_amount' => 0,
        ]);
    }

    // ─── Templates API ───────────────────────────────────────────────

    public function test_templates_index_returns_full_trigger_catalog(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $response = $this->actingAs($admin)->getJson('notifications/api/templates');

        $response->assertOk();
        $keys = collect($response->json('data'))->pluck('template_for');
        foreach (['new_sale', 'sale_payment_received', 'purchase_order', 'low_stock_alert', 'daily_sales_summary'] as $key) {
            $this->assertContains($key, $keys);
        }
        // Tag sidebar data ships with each template.
        $newSale = collect($response->json('data'))->firstWhere('template_for', 'new_sale');
        $this->assertContains('{invoice_no}', $newSale['available_tags']);
    }

    public function test_template_update_persists_per_company(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);

        $this->actingAs($admin)->putJson('notifications/api/templates/new_sale', [
            'auto_send_in_app' => true,
            'in_app_title' => 'Sale {invoice_no} done',
        ])->assertOk();

        $tpl = NtfTemplate::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('template_for', 'new_sale')->first();

        $this->assertTrue((bool) $tpl->auto_send_in_app);
        $this->assertSame('Sale {invoice_no} done', $tpl->in_app_title);
    }

    public function test_templates_are_company_isolated(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $admin = $this->makeAdmin($companyA);

        $this->actingAs($admin)->putJson('notifications/api/templates/new_sale', [
            'in_app_title' => 'A-only title',
        ])->assertOk();

        $tplB = NtfTemplate::withoutGlobalScopes()
            ->where('company_id', $companyB->id)->where('template_for', 'new_sale')->first();

        $this->assertTrue($tplB === null || $tplB->in_app_title !== 'A-only title');
    }

    // ─── Permissions ─────────────────────────────────────────────────

    public function test_module_routes_require_permission(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeRestrictedUser($company, []); // no notification codes

        $this->actingAs($user)->getJson('notifications/api/templates')->assertForbidden();
        $this->actingAs($user)->putJson('notifications/api/templates/new_sale', [])->assertForbidden();
        $this->actingAs($user)->getJson('notifications/api/logs')->assertForbidden();
    }

    public function test_center_permission_grants_read_access(): void
    {
        $company = $this->makeCompany();
        $user = $this->makeRestrictedUser($company, ['notifications.center']);

        $this->actingAs($user)->getJson('notifications/api/templates')->assertOk();
        // But not manage endpoints.
        $this->actingAs($user)->putJson('notifications/api/templates/new_sale', [])->assertForbidden();
    }

    // ─── Dispatch engine ─────────────────────────────────────────────

    public function test_trigger_enqueues_in_app_notification_for_internal_users(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = Customer::create([
            'company_id' => $company->id, 'name' => 'Jane', 'code' => 'C1',
            'is_active' => true, 'email' => 'jane@example.com',
        ]);
        NotificationsSeeder::seedForCompany($company->id);

        // Internal recipients = the admin; enable in-app on new_sale.
        NtfSetting::forCompany($company->id)->update(['internal_recipient_ids' => [$admin->id]]);
        NtfTemplate::forTrigger($company->id, 'new_sale')
            ->update(['auto_send_in_app' => true, 'in_app_title' => 'Sale {invoice_no}', 'in_app_body' => 'Total {total_amount}']);

        $sale = $this->makeSale($company, $customer);

        // Sync queue + afterCommit — no open tx here so the job runs inline.
        app(DispatchService::class)->trigger('new_sale', $sale);

        $log = NtfLog::withoutGlobalScopes()
            ->where('company_id', $company->id)->where('template_for', 'new_sale')->first();

        $this->assertNotNull($log);
        $this->assertSame('in_app', $log->channel);
        $this->assertSame('sent', $log->status);
        $this->assertSame('Sale '.$sale->invoice_no, $log->subject);
        $this->assertStringContainsString('100.00', $log->message_body);

        // The shared notifications table received the bell entry.
        $this->assertDatabaseHas('notifications', [
            'notifiable_id' => $admin->id,
            'notifiable_type' => 'App\\Models\\User',
        ]);
    }

    public function test_trigger_noops_when_template_missing_or_inactive(): void
    {
        $company = $this->makeCompany();
        $sale = $this->makeSale($company);

        $result = app(DispatchService::class)->trigger('new_sale', $sale);

        $this->assertNull($result);
        $this->assertSame(0, NtfLog::withoutGlobalScopes()->count());
    }

    public function test_inactive_template_sends_nothing(): void
    {
        $company = $this->makeCompany();
        NotificationsSeeder::seedForCompany($company->id);
        NtfTemplate::forTrigger($company->id, 'new_sale')
            ->update(['is_active' => false, 'auto_send_in_app' => true]);

        $sale = $this->makeSale($company);
        $result = app(DispatchService::class)->trigger('new_sale', $sale);

        $this->assertNull($result);
        $this->assertSame(0, NtfLog::withoutGlobalScopes()->count());
    }

    public function test_tag_parser_replaces_known_tags(): void
    {
        $out = TagParser::parse('Hi {contact_name}, invoice {invoice_no} = {total_amount}', [
            'contact' => ['name' => 'Jane'],
            'doc' => ['number' => 'INV-9', 'total' => 1234.5],
        ]);

        $this->assertSame('Hi Jane, invoice INV-9 = 1,234.50', $out);
    }

    public function test_tag_parser_money_uses_company_precision(): void
    {
        // Context without a business precision falls back to 2dp.
        $two = TagParser::parse('{total_amount}', ['doc' => ['total' => 1234.567]]);
        $this->assertSame('1,234.57', $two);

        // A 3dp company (e.g. KWD/BHD) renders 3dp — N12 fix.
        $three = TagParser::parse('{total_amount} / {items_list}', [
            'business' => ['precision' => 3],
            'doc' => ['total' => 1234.567],
            'items' => [['name' => 'Widget', 'qty' => 2, 'total' => 9.9]],
        ]);
        $this->assertSame('1,234.567 / Widget x2 = 9.900', $three);
    }

    // ─── Manual send / preview ───────────────────────────────────────

    public function test_preview_renders_parsed_bodies(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);

        $sale = $this->makeSale($company);

        $response = $this->actingAs($admin)->postJson('notifications/api/preview', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
        ]);

        $response->assertOk();
        $this->assertSame($sale->invoice_no, $response->json('context_tags.{invoice_no}') ?? '');
        $this->assertStringContainsString($sale->invoice_no, $response->json('bodies.email.subject'));
    }

    public function test_send_queues_selected_channels(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);

        $customer = Customer::create([
            'company_id' => $company->id, 'name' => 'Jane', 'code' => 'C2',
            'is_active' => true, 'email' => 'jane@example.com',
        ]);
        $sale = $this->makeSale($company, $customer);

        $response = $this->actingAs($admin)->postJson('notifications/api/send', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $sale->id,
            'channels' => ['email'],
            'bodies' => ['email' => 'Custom body {invoice_no}'],
        ]);

        $response->assertOk();

        $log = NtfLog::withoutGlobalScopes()->where('channel', 'email')->first();
        $this->assertNotNull($log);
        $this->assertSame('jane@example.com', $log->recipient_address);
        $this->assertSame('Custom body '.$sale->invoice_no, $log->message_body);
    }

    public function test_send_rejects_foreign_company_document(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $admin = $this->makeAdmin($companyA);

        $saleB = $this->makeSale($companyB); // belongs to company B

        $this->actingAs($admin)->postJson('notifications/api/send', [
            'trigger' => 'new_sale',
            'document_type' => 'sale',
            'document_id' => $saleB->id,
            'channels' => ['in_app'],
        ])->assertNotFound(); // global scope hides it
    }

    // ─── Logs + resend ───────────────────────────────────────────────

    public function test_logs_index_scopes_to_company(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $admin = $this->makeAdmin($companyA);

        NtfLog::withoutGlobalScopes()->create([
            'company_id' => $companyA->id, 'channel' => 'in_app', 'template_for' => 'new_sale',
            'recipient_address' => '1', 'message_body' => 'A', 'status' => 'sent',
        ]);
        NtfLog::withoutGlobalScopes()->create([
            'company_id' => $companyB->id, 'channel' => 'in_app', 'template_for' => 'new_sale',
            'recipient_address' => '2', 'message_body' => 'B', 'status' => 'sent',
        ]);

        $user = $this->makeRestrictedUser($companyA, ['notifications.logs']);
        $response = $this->actingAs($user)->getJson('notifications/api/logs');

        $response->assertOk();
        $this->assertSame('A', $response->json('data.0.message_body'));
        $this->assertCount(1, $response->json('data'));
    }

    // ─── Settings ────────────────────────────────────────────────────

    public function test_settings_masked_secrets_not_overwritten(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $settings = NtfSetting::forCompany($company->id);
        $settings->update(['smtp_config' => ['host' => 'smtp.example.com', 'password' => 'R3al!x1']]);

        $masked = $settings->fresh()->masked();
        $this->assertSame('••••••••', $masked['smtp_config']['password']);

        // Sending the masked value back must not clobber the secret.
        $this->actingAs($admin)->putJson('notifications/api/settings', [
            'smtp_config' => $masked['smtp_config'],
        ])->assertOk();

        $this->assertSame('R3al!x1', $settings->fresh()->smtp_config['password']);
    }

    // ─── Console commands ────────────────────────────────────────────

    public function test_low_stock_command_dispatches_for_active_templates(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update([
            'low_stock_schedule' => 'hourly',
            'internal_recipient_ids' => [$admin->id],
        ]);

        // A product at/below reorder level (no stock rows → on_hand = 0).
        DB::table('products')->insert([
            'company_id' => $company->id, 'name' => 'Low Item', 'sku' => 'LOW-1',
            'track_stock' => true, 'is_active' => true,
            'reorder_level' => 5, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('notifications:low-stock')->assertSuccessful();

        $log = NtfLog::withoutGlobalScopes()->where('template_for', 'low_stock_alert')->first();
        $this->assertNotNull($log);
        // Message lists the product name and its current on-hand stock.
        $this->assertStringContainsString('Low Item', $log->message_body);
        $this->assertStringContainsString('LOW-1', $log->message_body);
        $this->assertStringContainsString('in stock: 0', $log->message_body);
    }

    public function test_daily_summary_external_channels_go_to_company_contacts(): void
    {
        $company = $this->makeCompany();
        $company->update(['email' => 'hq@testco.com', 'phone' => '+255700000001']);
        $admin = $this->makeAdmin($company);
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update([
            'internal_recipient_ids' => [$admin->id],
        ]);
        NtfTemplate::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('template_for', 'daily_sales_summary')
            ->update([
                'auto_send_email' => true,
                'auto_send_sms' => true,
                'auto_send_in_app' => true,
                'sms_body' => 'Summary: {sales_total}',
            ]);

        app(DispatchService::class)->triggerSystem('daily_sales_summary', $company->id, [
            'summary_date' => now()->toDateString(),
            'sales_total' => '100.00',
            'sales_count' => 1,
            'payments_total' => '50.00',
            'top_items' => '',
        ]);

        $logs = NtfLog::withoutGlobalScopes()
            ->where('template_for', 'daily_sales_summary')
            ->get()
            ->keyBy('channel');

        // External channels target the company's own contact details.
        $this->assertSame('hq@testco.com', $logs['email']->recipient_address);
        $this->assertSame('+255700000001', $logs['sms']->recipient_address);
        // in_app still reaches the configured internal staff user.
        $this->assertSame((string) $admin->id, $logs['in_app']->recipient_address);
    }

    public function test_low_stock_external_channels_go_to_internal_users(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $admin->update(['email' => 'admin@testco.com', 'phone' => '+255700000002']);
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update([
            'internal_recipient_ids' => [$admin->id],
        ]);
        NtfTemplate::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('template_for', 'low_stock_alert')
            ->update([
                'auto_send_email' => true,
                'auto_send_sms' => true,
                'auto_send_in_app' => true,
                'sms_body' => 'Low stock: {product_count}',
            ]);

        app(DispatchService::class)->triggerSystem('low_stock_alert', $company->id, [
            'product_count' => 1,
            'products_list' => '1. Low Item (LOW-1) — in stock: 0',
            'products_table' => '',
        ]);

        $logs = NtfLog::withoutGlobalScopes()
            ->where('template_for', 'low_stock_alert')
            ->get()
            ->keyBy('channel');

        // Low stock keeps targeting staff user details, not the company's.
        $this->assertSame('admin@testco.com', $logs['email']->recipient_address);
        $this->assertSame('+255700000002', $logs['sms']->recipient_address);
        $this->assertSame((string) $admin->id, $logs['in_app']->recipient_address);
    }

    public function test_document_pdf_attaches_for_sale_and_skips_unknown(): void
    {
        $company = $this->makeCompany();
        $this->makeAdmin($company);
        $sale = $this->makeSale($company);

        $log = new NtfLog([
            'company_id' => $company->id,
            'notifiable_type' => $sale->getMorphClass(),
            'notifiable_id' => $sale->id,
        ]);

        $attachment = \Modules\Notifications\Support\DocumentPdf::forLog($log);

        $this->assertNotNull($attachment);
        $this->assertSame("invoice-{$sale->invoice_no}.pdf", $attachment['filename']);
        $this->assertStringStartsWith('%PDF', $attachment['binary']);

        // A log with no source document gets no attachment.
        $orphan = new NtfLog(['company_id' => $company->id]);
        $this->assertNull(\Modules\Notifications\Support\DocumentPdf::forLog($orphan));
    }

    // ─── Customer statement ledger ──────────────────────────────────

    public function test_statement_ledger_trigger_enqueues_with_period_and_renders_pdf(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = Customer::create([
            'company_id' => $company->id, 'name' => 'Jane', 'code' => 'C1',
            'is_active' => true, 'email' => 'jane@example.com',
        ]);
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update(['internal_recipient_ids' => [$admin->id]]);

        // Sale inside the statement period so the ledger has an entry.
        $sale = $this->makeSale($company, $customer);
        $sale->update(['sale_date' => '2026-08-10']);

        // Seeded template enables auto_send_email for statement_ledger.
        app(DispatchService::class)->trigger('statement_ledger', $customer, [
            'statement_from' => '2026-08-01',
            'statement_to' => '2026-08-31',
        ]);

        $log = NtfLog::withoutGlobalScopes()
            ->where('template_for', 'statement_ledger')->where('channel', 'email')->first();

        $this->assertNotNull($log);
        $this->assertSame('jane@example.com', $log->recipient_address);
        $this->assertStringContainsString('Aug 2026', $log->subject);
        $this->assertStringContainsString('Aug 2026', $log->message_body);
        $this->assertSame('2026-08-01', $log->payload['statement_from']);
        $this->assertSame('2026-08-31', $log->payload['statement_to']);

        // The ledger PDF renders off the payload period at delivery time.
        $attachment = \Modules\Notifications\Support\DocumentPdf::forLog($log);
        $this->assertNotNull($attachment);
        $this->assertSame("statement-{$customer->code}-2026-08-01.pdf", $attachment['filename']);
        $this->assertStringStartsWith('%PDF', $attachment['binary']);
    }

    public function test_customer_statements_command_dispatches_only_for_active_customers(): void
    {
        $company = $this->makeCompany();
        $admin = $this->makeAdmin($company);
        $customer = Customer::create([
            'company_id' => $company->id, 'name' => 'Jane', 'code' => 'C1',
            'is_active' => true, 'email' => 'jane@example.com',
        ]);
        // Same company, has email, but no activity → skipped.
        Customer::create([
            'company_id' => $company->id, 'name' => 'Idle', 'code' => 'C2',
            'is_active' => true, 'email' => 'idle@example.com',
        ]);
        NotificationsSeeder::seedForCompany($company->id);
        NtfSetting::forCompany($company->id)->update(['internal_recipient_ids' => [$admin->id]]);

        $this->makeSale($company, $customer)->update(['sale_date' => '2026-08-10']);

        $this->artisan('notifications:customer-statements', ['--month' => '2026-08'])
            ->assertSuccessful();

        $logs = NtfLog::withoutGlobalScopes()->where('template_for', 'statement_ledger')->get();
        $this->assertSame(['jane@example.com'], $logs->pluck('recipient_address')->all());
    }
}
