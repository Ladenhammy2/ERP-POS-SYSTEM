<?php

namespace Modules\Assistant\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Modules\Assistant\Support\ToolCatalog;
use Modules\Notifications\Database\Seeders\NotificationsSeeder;
use Tests\TestCase;

class AssistantNotificationCenterToolsTest extends TestCase
{
    use RefreshDatabase;

    private function context(): array
    {
        $company = Company::create(['name' => 'Bell Co', 'is_active' => true]);
        Session::put('current_company_id', $company->id);
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin', 'status' => 'active']);
        NotificationsSeeder::seedPermissions();
        NotificationsSeeder::seedForCompany($company->id);
        $actor = User::factory()->create(['role' => 'admin', 'status' => 'active']);
        $actor->companies()->attach($company);
        $this->actingAs($actor);
        return [$actor, $company];
    }

    private function scopedUser(Company $company, array $codes): User
    {
        static $n = 0;
        $n++;
        $role = Role::create(['name' => 'Ntf ' . $n, 'code' => 'ntf' . $n, 'status' => 'active', 'company_id' => $company->id]);
        foreach ($codes as $code) {
            $perm = \App\Models\Permission::firstOrCreate(['code' => $code], ['name' => $code, 'status' => 'active']);
            $role->permissions()->attach($perm->id);
        }
        $user = User::factory()->create(['role' => $role->code, 'status' => 'active']);
        $user->companies()->attach($company);
        return $user;
    }

    private function logRow(Company $company, ?int $branchId, string $channel, string $for, string $status, array $extra = []): void
    {
        DB::table('ntf_logs')->insert(array_merge([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'channel' => $channel,
            'template_for' => $for,
            'recipient_address' => 'cust@example.com',
            'recipient_name' => 'Ami Trader',
            'subject' => 'Your invoice INV-1',
            'message_body' => '<p>Hello</p>',
            'status' => $status,
            'resend_count' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $extra));
    }

    private function flat(array $res): string
    {
        return json_encode($res);
    }

    public function test_templates_list_english(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['notifications.center']);

        $res = ToolCatalog::execute('list_notification_templates', [], $mgr);
        $this->assertStringContainsString('template', $res['summary']);
        $this->assertArrayHasKey('table', $res);
        $flat = $this->flat($res);
        // Seeded defaults read as English — New Sale, the customer, email…
        $this->assertStringContainsString('New Sale', $flat);
        $this->assertStringContainsString('the customer', $flat);
        $this->assertStringContainsString('the supplier', $flat);
        $this->assertStringContainsString('staff', $flat);
        foreach (['ntf_templates', 'template_for', 'auto_send_email', 'new_sale', 'in_app_title', 'audience'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // Search narrows by friendly name.
        $res = ToolCatalog::execute('list_notification_templates', ['search' => 'statement'], $mgr);
        $this->assertStringContainsString('Statement', $this->flat($res));
        $this->assertStringNotContainsString('Purchase Order', $this->flat($res));
    }

    public function test_notification_settings_english(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['notifications.manage']);
        $viewer = $this->scopedUser($company, ['notifications.center']);

        // Point internal alerts at the manager — the directory resolves the name.
        DB::table('ntf_settings')->where('company_id', $company->id)
            ->update(['internal_recipient_ids' => json_encode([$mgr->id]), 'daily_summary_time' => '21:30']);

        $res = ToolCatalog::execute('notification_settings', [], $mgr);
        $flat = $this->flat($res);
        $this->assertStringContainsString('platform mailer', $flat);
        $this->assertStringContainsString('not configured', $flat); // sms + whatsapp gateways
        $this->assertStringContainsString('every hour', $flat);     // default low-stock schedule
        $this->assertStringContainsString('21:30', $flat);
        $this->assertStringContainsString($mgr->name, $flat);       // recipient name, not id
        foreach (['ntf_settings', 'smtp_config', 'internal_recipient_ids', 'low_stock_schedule', 'email_mode'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // The view-only tier gets the count, not the staff directory.
        $res = ToolCatalog::execute('notification_settings', [], $viewer);
        $this->assertStringContainsString('1 staff member', $this->flat($res));
        $this->assertStringNotContainsString($mgr->name, $this->flat($res));
    }

    public function test_delivery_logs_filters_and_scope(): void
    {
        [$actor, $company] = $this->context();
        $branchA = Branch::create(['company_id' => $company->id, 'name' => 'North', 'is_active' => true]);
        $branchB = Branch::create(['company_id' => $company->id, 'name' => 'South', 'is_active' => true]);

        $this->logRow($company, $branchA->id, 'email', 'new_sale', 'sent');
        $this->logRow($company, $branchA->id, 'sms', 'sale_payment_received', 'failed', ['error_message' => 'gateway timeout']);
        $this->logRow($company, $branchB->id, 'email', 'purchase_order', 'sent');
        $this->logRow($company, null, 'in_app', 'daily_sales_summary', 'queued');

        $mgr = $this->scopedUser($company, ['notifications.logs']);

        // Full list — states in English, trigger labels, no raw codes.
        $res = ToolCatalog::execute('notification_delivery_logs', [], $mgr);
        $flat = $this->flat($res);
        $this->assertStringContainsString('New Sale', $flat);
        $this->assertStringContainsString('delivered', $flat);
        $this->assertStringContainsString('gateway timeout', $flat);
        $this->assertStringContainsString('waiting to send', $flat);
        $this->assertStringContainsString('in-app message', $flat);
        foreach (['ntf_logs', 'template_for', 'new_sale', 'in_app', 'queued', 'resend_count', 'branch_id'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // Channel + state filters.
        $res = ToolCatalog::execute('notification_delivery_logs', ['channel' => 'sms'], $mgr);
        $this->assertStringContainsString('failed', $this->flat($res));
        $this->assertStringNotContainsString('Purchase Order', $this->flat($res));
        $res = ToolCatalog::execute('notification_delivery_logs', ['status' => 'delivered'], $mgr);
        $this->assertStringNotContainsString('"failed', $this->flat($res));
        $this->assertStringContainsString('2 delivered', $res['summary']);
        $res = ToolCatalog::execute('notification_delivery_logs', ['trigger' => 'statement'], $mgr);
        $this->assertStringContainsString('No delivery-log rows match', $res['summary']);
        $res = ToolCatalog::execute('notification_delivery_logs', ['channel' => 'pigeon'], $mgr);
        $this->assertStringContainsString('not one', $res['summary']);

        // Branch-restricted viewer — only their own branch's sends.
        // The log controller scopes through Auth::user(), which IS the
        // acting assistant user in production — mirror that here.
        $restricted = $this->scopedUser($company, ['notifications.logs']);
        $restricted->branches()->attach($branchA);
        $this->actingAs($restricted);
        $res = ToolCatalog::execute('notification_delivery_logs', [], $restricted);
        $flat = $this->flat($res);
        $this->assertStringContainsString('New Sale', $flat);            // branch A row
        $this->assertStringNotContainsString('Purchase Order', $flat);   // branch B hidden
        $this->assertStringNotContainsString('Daily Sales Summary', $flat); // company-level hidden
    }

    public function test_preview_notification(): void
    {
        [$actor, $company] = $this->context();
        $sender = $this->scopedUser($company, ['notifications.send']);
        $cust = Customer::create([
            'company_id' => $company->id, 'name' => 'Ami Trader', 'code' => 'CU-100',
            'email' => 'ami@example.com', 'is_active' => true,
        ]);

        // Friendly trigger + document + ref → rendered preview.
        $res = ToolCatalog::execute('preview_notification', [
            'trigger' => 'statement', 'document' => 'customer', 'ref' => 'CU-100',
        ], $sender);
        $flat = $this->flat($res);
        $this->assertStringContainsString('Preview', $res['summary']);
        $this->assertStringContainsString('ami@example.com', $flat);
        $this->assertStringContainsString('Nothing was sent', $res['summary']);
        foreach (['statement_ledger', 'document_id', 'context_tags', 'template_for', 'user_ids'] as $banned) {
            $this->assertStringNotContainsString($banned, $flat);
        }

        // Scheduled-only trigger — nothing to preview against.
        $res = ToolCatalog::execute('preview_notification', [
            'trigger' => 'low stock', 'document' => 'customer', 'ref' => 'CU-100',
        ], $sender);
        $this->assertStringContainsString('own schedule', $res['summary']);

        // Wrong document kind for the trigger — says what it accepts.
        $res = ToolCatalog::execute('preview_notification', [
            'trigger' => 'statement', 'document' => 'sale', 'ref' => 'INV-1',
        ], $sender);
        $this->assertStringContainsString('a customer', $res['summary']);

        // Miss — plain English, no internals.
        $res = ToolCatalog::execute('preview_notification', [
            'trigger' => 'statement', 'document' => 'customer', 'ref' => 'CU-999',
        ], $sender);
        $this->assertStringContainsString("No customer matching", $res['summary']);
    }

    public function test_permissions(): void
    {
        [$actor, $company] = $this->context();

        // No grant → nothing.
        $outsider = $this->scopedUser($company, ['sales.view']);
        foreach (['list_notification_templates', 'notification_settings', 'notification_delivery_logs', 'preview_notification'] as $tool) {
            $res = ToolCatalog::execute($tool, [], $outsider);
            $this->assertStringContainsString('do not have permission', $res['error'] ?? json_encode($res));
        }

        // center tier → templates + settings, not logs or preview.
        $viewer = $this->scopedUser($company, ['notifications.center']);
        $this->assertArrayHasKey('table', ToolCatalog::execute('list_notification_templates', [], $viewer));
        $this->assertArrayHasKey('summary', ToolCatalog::execute('notification_settings', [], $viewer));
        $res = ToolCatalog::execute('notification_delivery_logs', [], $viewer);
        $this->assertStringContainsString('do not have permission', $res['error'] ?? json_encode($res));
        $res = ToolCatalog::execute('preview_notification', ['trigger' => 'statement', 'document' => 'customer', 'ref' => 'x'], $viewer);
        $this->assertStringContainsString('do not have permission', $res['error'] ?? json_encode($res));

        // send/logs holders get no template read — the page's gate is
        // notifications.center only (manage implies it via the chain).
        $sender = $this->scopedUser($company, ['notifications.send']);
        $res = ToolCatalog::execute('list_notification_templates', [], $sender);
        $this->assertStringContainsString('do not have permission', $res['error'] ?? json_encode($res));
        $logViewer = $this->scopedUser($company, ['notifications.logs']);
        $res = ToolCatalog::execute('list_notification_templates', [], $logViewer);
        $this->assertStringContainsString('do not have permission', $res['error'] ?? json_encode($res));
    }

    public function test_resend_notification(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['notifications.manage']);
        $viewer = $this->scopedUser($company, ['notifications.logs']);

        $this->logRow($company, null, 'sms', 'sale_payment_received', 'failed', ['error_message' => 'gateway timeout']);
        $logId = DB::table('ntf_logs')->max('id');

        // The log viewer tier cannot resend — manage only, like the route.
        $res = ToolCatalog::execute('resend_notification', ['log' => (string) $logId], $viewer);
        $this->assertStringContainsString('do not have permission', $res['error'] ?? json_encode($res));

        // Preview writes nothing.
        $pv = ToolCatalog::execute('resend_notification', ['log' => (string) $logId], $mgr);
        $this->assertStringContainsString('PREVIEW ONLY', $pv['summary']);
        $this->assertStringContainsString('goes out for real', $pv['summary']);
        $this->assertSame(0, (int) DB::table('ntf_logs')->where('id', $logId)->value('resend_count'));

        // Confirm re-queues through the real controller.
        $done = ToolCatalog::execute('resend_notification', [
            'log' => (string) $logId,
            'confirm_token' => $pv['data']['confirm_token'],
        ], $mgr);
        $this->assertStringContainsString('Re-queued', $done['summary']);
        $this->assertSame(1, (int) DB::table('ntf_logs')->where('id', $logId)->value('resend_count'));

        // Rails refuse before any token: fresh delivered / at-cap / in-flight.
        $this->logRow($company, null, 'email', 'new_sale', 'sent');
        $fresh = DB::table('ntf_logs')->max('id');
        $res = ToolCatalog::execute('resend_notification', ['log' => (string) $fresh], $mgr);
        $this->assertStringContainsString('less than a day ago', $res['summary']);
        $this->assertArrayNotHasKey('data', $res);

        $this->logRow($company, null, 'email', 'new_sale', 'failed', ['resend_count' => 3]);
        $cap = DB::table('ntf_logs')->max('id');
        $res = ToolCatalog::execute('resend_notification', ['log' => (string) $cap], $mgr);
        $this->assertStringContainsString('3 times', $res['summary']);

        $this->logRow($company, null, 'email', 'new_sale', 'queued');
        $inflight = DB::table('ntf_logs')->max('id');
        $res = ToolCatalog::execute('resend_notification', ['log' => (string) $inflight], $mgr);
        $this->assertStringContainsString('already queued', $res['summary']);
    }

    public function test_send_notification(): void
    {
        [$actor, $company] = $this->context();
        $sender = $this->scopedUser($company, ['notifications.send']);
        $cust = Customer::create([
            'company_id' => $company->id, 'name' => 'Ami Trader', 'code' => 'CU-100',
            'email' => 'ami@example.com', 'is_active' => true,
        ]);

        // Preview queues nothing; confirm creates the real log row.
        $pv = ToolCatalog::execute('send_notification', [
            'trigger' => 'statement', 'document' => 'customer', 'ref' => 'CU-100',
            'channels' => 'email',
        ], $sender);
        $this->assertStringContainsString('PREVIEW ONLY', $pv['summary']);
        $this->assertStringContainsString('ami@example.com', $pv['summary']);
        $this->assertSame(0, DB::table('ntf_logs')->count());

        $done = ToolCatalog::execute('send_notification', [
            'trigger' => 'statement', 'document' => 'customer', 'ref' => 'CU-100',
            'channels' => 'email',
            'confirm_token' => $pv['data']['confirm_token'],
        ], $sender);
        $this->assertStringContainsString('Sent', $done['summary']);
        $this->assertDatabaseHas('ntf_logs', [
            'company_id' => $company->id, 'channel' => 'email',
            'template_for' => 'statement_ledger', 'recipient_address' => 'ami@example.com',
        ]);

        // Override fields need the separate grant — refused before a token.
        $res = ToolCatalog::execute('send_notification', [
            'trigger' => 'statement', 'document' => 'customer', 'ref' => 'CU-100',
            'channels' => 'email', 'email' => 'other@example.com',
        ], $sender);
        $this->assertStringContainsString('override', $res['summary']);
        $this->assertArrayNotHasKey('data', $res);

        // With the grant, the override lands on the real log row.
        $overrider = $this->scopedUser($company, ['notifications.send', 'notifications.override']);
        $pv = ToolCatalog::execute('send_notification', [
            'trigger' => 'statement', 'document' => 'customer', 'ref' => 'CU-100',
            'channels' => 'email', 'email' => 'other@example.com',
        ], $overrider);
        $done = ToolCatalog::execute('send_notification', [
            'trigger' => 'statement', 'document' => 'customer', 'ref' => 'CU-100',
            'channels' => 'email', 'email' => 'other@example.com',
            'confirm_token' => $pv['data']['confirm_token'],
        ], $overrider);
        $this->assertDatabaseHas('ntf_logs', ['recipient_address' => 'other@example.com']);

        // Nonsense channel — English refusal.
        $res = ToolCatalog::execute('send_notification', [
            'trigger' => 'statement', 'document' => 'customer', 'ref' => 'CU-100',
            'channels' => 'pigeon',
        ], $sender);
        $this->assertStringContainsString('not a channel', $res['summary']);
    }

    public function test_update_notification_template(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['notifications.manage']);
        $restricted = $this->scopedUser($company, ['notifications.manage']);
        $restricted->branches()->attach(Branch::create(['company_id' => $company->id, 'name' => 'North', 'is_active' => true]));
        $this->actingAs($restricted);

        // Branch-restricted manager refused before a token — company-level only.
        $res = ToolCatalog::execute('update_notification_template', [
            'trigger' => 'new sale', 'email_subject' => 'Thanks!',
        ], $restricted);
        $this->assertStringContainsString('company-level', $res['summary']);
        $this->assertArrayNotHasKey('data', $res);

        $this->actingAs($actor);

        // Nothing to change refuses early.
        $res = ToolCatalog::execute('update_notification_template', [
            'trigger' => 'new sale',
        ], $mgr);
        $this->assertStringContainsString('Nothing to change', $res['summary']);

        // Preview writes nothing; confirm replays the real controller.
        $pv = ToolCatalog::execute('update_notification_template', [
            'trigger' => 'new sale', 'email_subject' => 'Your invoice is ready',
            'auto_send' => 'email, in-app',
        ], $mgr);
        $this->assertStringContainsString('PREVIEW ONLY', $pv['summary']);
        $this->assertNotSame('Your invoice is ready', DB::table('ntf_templates')->where('company_id', $company->id)
            ->where('template_for', 'new_sale')->value('email_subject'));

        $done = ToolCatalog::execute('update_notification_template', [
            'trigger' => 'new sale', 'email_subject' => 'Your invoice is ready',
            'auto_send' => 'email, in-app',
            'confirm_token' => $pv['data']['confirm_token'],
        ], $mgr);
        $this->assertStringContainsString('Saved', $done['summary']);
        $row = DB::table('ntf_templates')->where('company_id', $company->id)
            ->where('template_for', 'new_sale')->first();
        $this->assertSame('Your invoice is ready', $row->email_subject);
        $this->assertSame(1, (int) $row->auto_send_email);
        $this->assertSame(1, (int) $row->auto_send_in_app);
        $this->assertSame(0, (int) $row->auto_send_sms);

        // Switching off lands and the summary says so.
        $pv = ToolCatalog::execute('update_notification_template', [
            'trigger' => 'new sale', 'is_active' => false,
        ], $mgr);
        $this->assertStringContainsString('automatic sends stop', $pv['summary']);
        $done = ToolCatalog::execute('update_notification_template', [
            'trigger' => 'new sale', 'is_active' => false,
            'confirm_token' => $pv['data']['confirm_token'],
        ], $mgr);
        $this->assertSame(0, (int) DB::table('ntf_templates')->where('company_id', $company->id)
            ->where('template_for', 'new_sale')->value('is_active'));
    }

    public function test_update_notification_settings(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['notifications.manage']);
        $restricted = $this->scopedUser($company, ['notifications.manage']);
        $restricted->branches()->attach(Branch::create(['company_id' => $company->id, 'name' => 'North', 'is_active' => true]));
        $this->actingAs($restricted);
        $staff = $this->scopedUser($company, []);

        $res = ToolCatalog::execute('update_notification_settings', [
            'low_stock_alerts' => 'daily',
        ], $restricted);
        $this->assertStringContainsString('company-level', $res['summary']);
        $this->actingAs($actor);

        $res = ToolCatalog::execute('update_notification_settings', [
            'daily_summary' => 'noon',
        ], $mgr);
        $this->assertStringContainsString('not a time', $res['summary']);

        $pv = ToolCatalog::execute('update_notification_settings', [
            'low_stock_alerts' => 'weekly', 'daily_summary' => '18:30',
            'expiry_days' => 14, 'recipients' => $staff->name,
        ], $mgr);
        $this->assertStringContainsString('PREVIEW ONLY', $pv['summary']);
        $this->assertStringContainsString('once a week', $pv['summary']);

        $done = ToolCatalog::execute('update_notification_settings', [
            'low_stock_alerts' => 'weekly', 'daily_summary' => '18:30',
            'expiry_days' => 14, 'recipients' => $staff->name,
            'confirm_token' => $pv['data']['confirm_token'],
        ], $mgr);
        $this->assertStringContainsString('Saved', $done['summary']);
        $row = DB::table('ntf_settings')->where('company_id', $company->id)->first();
        $this->assertSame('weekly', $row->low_stock_schedule);
        $this->assertSame('18:30', substr((string) $row->daily_summary_time, 0, 5));
        $this->assertSame(14, (int) $row->expiry_alert_days);
        $this->assertContains($staff->id, json_decode((string) $row->internal_recipient_ids, true) ?: []);
    }

    public function test_notification_system_tasks(): void
    {
        [$actor, $company] = $this->context();
        $mgr = $this->scopedUser($company, ['notifications.manage']);
        $sender = $this->scopedUser($company, ['notifications.send']);
        $ops = $this->scopedUser($company, ['companies.edit']);

        // Listing surfaces the jobs for a notifications manager.
        $res = ToolCatalog::execute('system_tasks', [], $mgr);
        $blob = json_encode($res);
        $this->assertStringContainsString('low-stock', $blob);
        $this->assertStringContainsString('customer-statements', $blob);

        // The send tier cannot run them — manage only.
        $res = ToolCatalog::execute('run_system_task', [
            'task' => 'notifications.low-stock',
        ], $sender);
        $this->assertStringContainsString('do not have permission', $res['error'] ?? json_encode($res));

        // An unrelated grant sees nothing.
        $res = ToolCatalog::execute('run_system_task', [
            'task' => 'notifications.purge-logs',
        ], $ops);
        $this->assertStringContainsString('permission', $res['error'] ?? json_encode($res));

        // Month validation happens before any token.
        $res = ToolCatalog::execute('run_system_task', [
            'task' => 'notifications.customer-statements', 'month' => 'January',
        ], $mgr);
        $this->assertStringContainsString('YYYY-MM', $res['summary'] ?? json_encode($res));

        // Daily summary: preview then confirm runs the real forced command.
        $pv = ToolCatalog::execute('run_system_task', [
            'task' => 'notifications.daily-summary',
        ], $mgr);
        $this->assertStringContainsString('PREVIEW', $pv['summary']);
        $done = ToolCatalog::execute('run_system_task', [
            'task' => 'notifications.daily-summary',
            'confirm_token' => $pv['data']['confirm_token'],
        ], $mgr);
        $this->assertArrayNotHasKey('error', $done);

        // Purge with a bad days value refuses in English.
        $res = ToolCatalog::execute('run_system_task', [
            'task' => 'notifications.purge-logs', 'days' => 0,
        ], $mgr);
        $this->assertStringContainsString('days', $res['summary'] ?? json_encode($res));
    }
}
