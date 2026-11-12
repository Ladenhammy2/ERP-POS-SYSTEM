<?php

namespace Modules\Notifications\Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Modules\Notifications\Models\NtfLog;
use Modules\Notifications\Models\NtfSetting;
use Modules\Notifications\Models\NtfTemplate;
use Modules\Notifications\Services\Channels\InAppChannel;
use Tests\TestCase;

/**
 * Notification-center branch/company hardening (N-series):
 *  - in-app bell rows carry data.company_id so the bell's company
 *    filter applies (no cross-company bleed)
 *  - resend is restricted to the caller's branch slice (NULL = 403)
 *  - settings/template writes are unrestricted-only (company-level config)
 *  - stored internal_recipient_ids filter to unrestricted members
 *  - module audits attribute the subject's branch (NULL for company-level)
 *  - mark-all-read clears only the visible (session-company) set
 */
class NotificationBranchScopeTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name = 'Test Co'): Company
    {
        return Company::create(['name' => $name, 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create(['company_id' => $company->id, 'name' => $name, 'is_active' => true]);
    }

    /** admin clears notification.permission; branch rows = restricted slice. */
    private function makeUser(Company $company, array $branches = []): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);
        if ($branches) {
            $user->branches()->attach(collect($branches)->pluck('id'));
        }

        return $user;
    }

    private function asCompany(User $user, Company $company, ?int $sessionBranch = null): self
    {
        // NTF-08 — the confirmed marker keeps scope assertions honest:
        // these tests check authorization (403/404), not re-auth (423).
        $session = [
            'current_company_id' => $company->id,
            'auth.password_confirmed_at' => time(),
        ];
        if ($sessionBranch) {
            $session['current_branch_id'] = $sessionBranch;
        }

        return $this->actingAs($user)->withSession($session);
    }

    private function makeLog(Company $company, ?int $branchId, array $attrs = []): NtfLog
    {
        return NtfLog::withoutGlobalScopes()->create(array_merge([
            'company_id' => $company->id,
            'branch_id' => $branchId,
            'channel' => 'email',
            'template_for' => 'new_sale',
            'recipient_address' => 'whoever@example.com',
            'subject' => 'Test',
            'message_body' => 'body',
            'status' => 'failed',
        ], $attrs));
    }

    // ---------------- N1: bell company_id ----------------

    public function test_in_app_row_carries_company_id_and_follows_bell_filter(): void
    {
        $companyA = $this->makeCompany('A Co');
        $companyB = $this->makeCompany('B Co');
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach([$companyA->id, $companyB->id]);

        // A company-B in-app delivery while the user works in company A.
        $log = $this->makeLog($companyB, null, [
            'channel' => 'in_app',
            'recipient_address' => (string) $user->id,
            'subject' => 'B alert',
            'message_body' => 'Company B thing happened',
        ]);
        (new InAppChannel)->send($log, NtfSetting::forCompany($companyB->id));

        $row = \DB::table('notifications')->latest('created_at')->first();
        $this->assertNotNull($row);
        $this->assertSame($companyB->id, data_get(json_decode($row->data, true), 'company_id'));

        // In the A session it must be invisible; switching to B shows it.
        $this->asCompany($user, $companyA)->getJson('api/notifications')
            ->assertOk()
            ->assertJsonMissing(['title' => 'B alert']);
        $this->asCompany($user, $companyB)->getJson('api/notifications')
            ->assertOk()
            ->assertJsonFragment(['title' => 'B alert']);
    }

    // ---------------- N2: resend branch gate ----------------

    public function test_restricted_user_cannot_resend_company_level_or_foreign_logs(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeBranch($company, 'A');
        $b = $this->makeBranch($company, 'B');
        $user = $this->makeUser($company, [$a]);

        $nullLog = $this->makeLog($company, null);
        $foreignLog = $this->makeLog($company, $b->id);
        $ownLog = $this->makeLog($company, $a->id);

        $this->asCompany($user, $company, $a->id)
            ->postJson("notifications/api/logs/{$nullLog->id}/resend")
            ->assertForbidden();
        // Foreign-branch log never even binds — the scope hides it (404).
        $this->asCompany($user, $company, $a->id)
            ->postJson("notifications/api/logs/{$foreignLog->id}/resend")
            ->assertNotFound();
        // Own-branch log re-queues fine.
        $this->asCompany($user, $company, $a->id)
            ->postJson("notifications/api/logs/{$ownLog->id}/resend")
            ->assertOk();
    }

    // ---------------- N3: company-level config writes ----------------

    public function test_restricted_user_cannot_write_settings_or_templates(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'Only');
        $restricted = $this->makeUser($company, [$branch]);

        $this->asCompany($restricted, $company, $branch->id)
            ->putJson('notifications/api/settings', ['daily_summary_time' => '08:00'])
            ->assertForbidden();
        $this->asCompany($restricted, $company, $branch->id)
            ->putJson('notifications/api/templates/new_sale', ['sms_body' => 'hi'])
            ->assertForbidden();
        $this->asCompany($restricted, $company, $branch->id)
            ->postJson('notifications/api/settings/test-email', ['email' => 'x@example.com'])
            ->assertForbidden();

        // Reads stay open.
        $this->asCompany($restricted, $company, $branch->id)
            ->getJson('notifications/api/settings')->assertOk();
        $this->asCompany($restricted, $company, $branch->id)
            ->getJson('notifications/api/templates')->assertOk();
    }

    // ---------------- N4: stored recipients filter unrestricted ----------------

    public function test_stored_internal_recipients_exclude_restricted_users(): void
    {
        $company = $this->makeCompany();
        $branch = $this->makeBranch($company, 'A');
        $restricted = $this->makeUser($company, [$branch]);
        $unrestricted = $this->makeUser($company, []);

        $settings = NtfSetting::forCompany($company->id);
        $settings->update(['internal_recipient_ids' => [$restricted->id, $unrestricted->id]]);

        NtfTemplate::withoutGlobalScopes()->updateOrCreate(
            ['company_id' => $company->id, 'template_for' => 'low_stock_alert'],
            ['label' => 'Low Stock', 'audience' => 'internal', 'is_active' => true, 'auto_send_in_app' => true, 'in_app_body' => 'low stock', 'in_app_title' => 'low']
        );

        $this->asCompany($unrestricted, $company);
        app(\Modules\Notifications\Services\DispatchService::class)
            ->triggerSystem('low_stock_alert', $company->id, ['product_count' => 1]);

        $addresses = NtfLog::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('template_for', 'low_stock_alert')
            ->where('channel', 'in_app')
            ->pluck('recipient_address')
            ->map(fn ($a) => (int) $a)->all();

        $this->assertContains($unrestricted->id, $addresses);
        $this->assertNotContains($restricted->id, $addresses);
    }

    // ---------------- N5: audit branch attribution ----------------

    public function test_module_audits_stamp_subject_branch_not_session(): void
    {
        $company = $this->makeCompany();
        $a = $this->makeBranch($company, 'A');
        $user = $this->makeUser($company, []);

        // Company-level settings write while pinned → NULL, not A.
        $this->asCompany($user, $company, $a->id)
            ->putJson('notifications/api/settings', ['daily_summary_time' => '08:00'])
            ->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'notifications',
            'action' => 'settings_updated',
            'branch_id' => null,
        ]);

        // Resend on a branch-A log → audit follows the log's branch.
        $log = $this->makeLog($company, $a->id);
        $this->asCompany($user, $company, $a->id)
            ->postJson("notifications/api/logs/{$log->id}/resend")->assertOk();
        $this->assertDatabaseHas('audit_logs', [
            'module' => 'notifications',
            'action' => 'log_resent',
            'subject_id' => $log->id,
            'branch_id' => $a->id,
        ]);
    }

    // ---------------- N6: mark-all-read stays in-session ----------------

    public function test_mark_all_read_only_clears_session_company(): void
    {
        $companyA = $this->makeCompany('A Co');
        $companyB = $this->makeCompany('B Co');
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach([$companyA->id, $companyB->id]);

        foreach (['A alert' => $companyA->id, 'B alert' => $companyB->id] as $title => $coId) {
            \DB::table('notifications')->insert([
                'id' => \Illuminate\Support\Str::uuid(),
                'type' => 'test',
                'notifiable_type' => 'App\\Models\\User',
                'notifiable_id' => $user->id,
                'data' => json_encode(['title' => $title, 'company_id' => $coId]),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $this->asCompany($user, $companyA)->postJson('api/notifications/read-all')->assertOk();

        $rows = \DB::table('notifications')->where('notifiable_id', $user->id)->get()
            ->keyBy(fn ($r) => json_decode($r->data, true)['company_id']);
        $this->assertNotNull($rows[$companyA->id]->read_at);
        $this->assertNull($rows[$companyB->id]->read_at);
    }
}
