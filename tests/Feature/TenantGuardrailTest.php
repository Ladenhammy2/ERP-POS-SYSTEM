<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Company;
use App\Models\HRMbot\Activity;
use App\Models\HRMbot\ActivityMedia;
use App\Models\HRMbot\Employee;
use App\Models\POSbot\Customer;
use App\Models\POSbot\Sale;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Assets\Models\AssetSetting;
use Tests\TestCase;

/**
 * R-series — the six audit residuals:
 *  R1 notifications.company_id is a real column (listener-stamped,
 *     JSON-key fallback kept for legacy rows)
 *  R2 company_id can no longer drift on create/update inside a tenant
 *     HTTP context (BelongsToCompany normalizes / reverts + logs)
 *  R3 employee photos + activity media serve through scoped endpoints
 *     on private storage; file_url always resolves to the endpoint
 *  R5 AssetSetting refuses to mint company_id=0 orphans
 *  R6 customer balance reports company-wide exposure (branch slice kept
 *     as a secondary metric)
 */
class TenantGuardrailTest extends TestCase
{
    use RefreshDatabase;

    private function makeCompany(string $name): Company
    {
        return Company::create(['name' => $name, 'is_active' => true, 'default_currency_code' => 'USD']);
    }

    private function makeBranch(Company $company, string $name): Branch
    {
        return Branch::create(['company_id' => $company->id, 'name' => $name, 'is_active' => true]);
    }

    private function makeUser(Company $company): User
    {
        $user = User::factory()->create(['role' => 'admin']);
        $user->companies()->attach($company);

        return $user;
    }

    // ---------------- R1: notification column ----------------

    public function test_database_notification_column_is_stamped_from_payload_or_session(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $user = $this->makeUser($companyA);

        // Payload-keyed notification → column mirrors the payload.
        NotificationFacade::send($user, new GuardrailProbeNotification(['title' => 'tagged', 'company_id' => $companyB->id]));

        // Unkeyed notification inside a company-A session → column falls
        // back to the acting company instead of staying global.
        Session::put('current_company_id', $companyA->id);
        NotificationFacade::send($user, new GuardrailProbeNotification(['title' => 'untagged']));

        $rows = \DB::table('notifications')->orderBy('created_at')->get();
        $this->assertSame($companyB->id, (int) $rows[0]->company_id);
        $this->assertSame($companyA->id, (int) $rows[1]->company_id);
    }

    public function test_bell_uses_column_and_keeps_json_fallback(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $user = $this->makeUser($companyA);
        $user->companies()->attach($companyB);

        // Column-stamped row for B (new shape).
        \DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'probe',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['title' => 'column-B']),
            'company_id' => $companyB->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // Legacy row: no column, only the JSON key (pre-migration shape).
        \DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'probe',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['title' => 'legacy-B', 'company_id' => $companyB->id]),
            'company_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        // User-level row: no company anywhere — always visible.
        \DB::table('notifications')->insert([
            'id' => (string) Str::uuid(),
            'type' => 'probe',
            'notifiable_type' => User::class,
            'notifiable_id' => $user->id,
            'data' => json_encode(['title' => 'user-level']),
            'company_id' => null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $asA = $this->actingAs($user)->withSession(['current_company_id' => $companyA->id])
            ->getJson('api/notifications');
        $asA->assertOk()
            ->assertJsonMissing(['title' => 'column-B'])
            ->assertJsonMissing(['title' => 'legacy-B'])
            ->assertJsonFragment(['title' => 'user-level']);

        $asB = $this->actingAs($user)->withSession(['current_company_id' => $companyB->id])
            ->getJson('api/notifications');
        $asB->assertOk()
            ->assertJsonFragment(['title' => 'column-B'])
            ->assertJsonFragment(['title' => 'legacy-B'])
            ->assertJsonFragment(['title' => 'user-level']);
    }

    // ---------------- R2: company_id drift guard ----------------

    public function test_create_normalizes_foreign_company_id_to_context(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $user = $this->makeUser($companyA);

        $this->actingAs($user);
        Session::put('current_company_id', $companyA->id);

        // A write path feeding raw input smuggles company_id=B → the
        // guard normalizes it to the acting tenant.
        $customer = Customer::create([
            'company_id' => $companyB->id,
            'name' => 'Smuggled',
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ]);

        $this->assertSame($companyA->id, $customer->company_id);
        $this->assertDatabaseHas('customers', ['id' => $customer->id, 'company_id' => $companyA->id]);
    }

    public function test_update_reverts_company_id_drift(): void
    {
        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $user = $this->makeUser($companyA);

        $this->actingAs($user);
        Session::put('current_company_id', $companyA->id);

        $customer = Customer::create([
            'name' => 'Owned',
            'code' => 'CUST-' . uniqid(),
            'is_active' => true,
        ]);
        $this->assertSame($companyA->id, $customer->company_id);

        $customer->update(['company_id' => $companyB->id, 'name' => 'Owned renamed']);
        $customer->refresh();

        $this->assertSame($companyA->id, $customer->company_id);
        $this->assertSame('Owned renamed', $customer->name); // the rest still updates
    }

    // ---------------- R3: private-media serving ----------------

    public function test_employee_photo_serves_through_scoped_endpoint(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $user = $this->makeUser($companyA);
        $user->companies()->attach($companyB);
        $branch = $this->makeBranch($companyA, 'Main');

        $employee = Employee::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'branch_id' => $branch->id,
            'employee_number' => 'EMP-' . uniqid(),
            'first_name' => 'Foto',
            'last_name' => 'Subject',
            'email' => 'foto@example.com',
            'job_title' => 'Staff',
            'salary_1' => 0,
            'currency_1' => 'USD',
            'date_of_hire' => '2026-01-01',
            'employment_type' => 'full_time',
            'status' => 'active',
            'profile_picture' => 'employee-photos/' . uniqid() . '.png',
        ]);
        Storage::disk('local')->put($employee->profile_picture, 'PNG-BYTES');

        // Own company → 200 with the bytes.
        $this->actingAs($user)->withSession(['current_company_id' => $companyA->id])
            ->get("api/employees/{$employee->id}/photo")
            ->assertOk();

        // Switched to company B → the scoped binding hides the row (404).
        $this->actingAs($user)->withSession(['current_company_id' => $companyB->id])
            ->get("api/employees/{$employee->id}/photo")
            ->assertNotFound();

        // The model exposes the endpoint URL, never a raw storage path.
        $this->assertStringContainsString("api/employees/{$employee->id}/photo", $employee->photo_url);
    }

    public function test_activity_media_serves_through_scoped_endpoint(): void
    {
        Storage::fake('local');
        Storage::fake('public');

        $companyA = $this->makeCompany('A');
        $companyB = $this->makeCompany('B');
        $user = $this->makeUser($companyA);
        $user->companies()->attach($companyB);
        $branch = $this->makeBranch($companyA, 'Main');

        $activity = Activity::withoutGlobalScopes()->create([
            'company_id' => $companyA->id,
            'title' => 'Meetup',
            'category' => 'Social',
            'start_datetime' => '2026-12-01 10:00:00',
            'end_datetime' => '2026-12-01 12:00:00',
            'status' => 'Published',
            'created_by' => $user->id,
        ]);
        $media = ActivityMedia::withoutGlobalScopes()->create([
            'activity_id' => $activity->id,
            'uploader_id' => $user->id,
            'company_id' => $companyA->id,
            'branch_id' => $branch->id,
            'media_type' => 'Image',
            'file_url' => 'activity-media/' . uniqid() . '.png',
            'is_approved' => true,
        ]);
        Storage::disk('local')->put('activity-media/' . basename($media->getRawOriginal('file_url')), 'IMG');

        // file_url now resolves to the scoped endpoint.
        $this->assertStringContainsString("api/activity-media/{$media->id}/file", $media->file_url);

        $this->actingAs($user)->withSession(['current_company_id' => $companyA->id])
            ->get("api/activity-media/{$media->id}/file")
            ->assertOk();
        $this->actingAs($user)->withSession(['current_company_id' => $companyB->id])
            ->get("api/activity-media/{$media->id}/file")
            ->assertNotFound();
    }

    // ---------------- R5: AssetSetting null-company guard ----------------

    public function test_asset_setting_never_writes_company_zero(): void
    {
        Session::forget('current_company_id');

        AssetSetting::set('asset_code_prefix', 'AST');
        $this->assertDatabaseMissing('ast_settings', ['company_id' => 0]);
        $this->assertSame(0, AssetSetting::query()->count());

        // With a real company the write lands normally.
        $company = $this->makeCompany('A');
        Session::put('current_company_id', $company->id);
        AssetSetting::set('asset_code_prefix', 'AST');
        $this->assertDatabaseHas('ast_settings', ['company_id' => $company->id, 'key' => 'asset_code_prefix']);

        // Reads without context fall back to the default, not a 0-bucket.
        Session::forget('current_company_id');
        $this->assertSame('DEF', AssetSetting::get('nonexistent', 'DEF'));
    }

    // ---------------- R6: company-wide balance ----------------

    public function test_customer_balance_reports_company_wide_exposure(): void
    {
        $company = $this->makeCompany('A');
        $branchA = $this->makeBranch($company, 'A');
        $branchB = $this->makeBranch($company, 'B');
        $user = $this->makeUser($company);

        $customer = Customer::withoutGlobalScopes()->create([
            'company_id' => $company->id,
            'branch_id' => $branchA->id,
            'name' => 'Debtor',
            'code' => 'CUST-' . uniqid(),
            'opening_balance' => 100,
            'is_active' => true,
        ]);

        // Unpaid sales on BOTH branches — debt at B must not be hidden
        // from a viewer scoped to A.
        foreach ([$branchA, $branchB] as $branch) {
            Sale::withoutGlobalScopes()->create([
                'company_id' => $company->id,
                'branch_id' => $branch->id,
                'customer_id' => $customer->id,
                'invoice_no' => 'INV-' . uniqid(),
                'sale_date' => now()->toDateString(),
                'status' => 'COMPLETED',
                'payment_status' => 'UNPAID',
                'gross_subtotal' => 50, 'discount_total' => 0, 'net_subtotal' => 50,
                'tax_total' => 0, 'grand_total' => 50, 'amount_paid' => 0,
                'balance_due' => 50, 'total_returned_amount' => 0,
            ]);
        }

        // Pinned to branch A — the company-wide total still includes B.
        $res = $this->actingAs($user)
            ->withSession(['current_company_id' => $company->id, 'current_branch_id' => $branchA->id])
            ->getJson("api/customers/{$customer->id}/balance")
            ->assertOk()->json('data');

        $this->assertSame(200.0, (float) $res['total_outstanding']); // 100 opening + 50 + 50
        $this->assertSame(150.0, (float) $res['branch_outstanding']); // 100 opening + 50 (A only)
        $this->assertSame(100.0, (float) $res['sales_balance']);
        $this->assertSame(50.0, (float) $res['branch_sales_balance']);
    }
}

/** Minimal probe notification for the R1 listener assertions. */
class GuardrailProbeNotification extends Notification
{
    public function __construct(private array $payload) {}

    public function via(): array
    {
        return ['database'];
    }

    public function toArray($notifiable): array
    {
        return $this->payload;
    }
}
