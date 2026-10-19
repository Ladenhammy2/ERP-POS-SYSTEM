<?php

namespace Modules\Backup\Tests\Feature;

use App\Models\Company;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Session;
use Modules\Backup\Database\Seeders\BackupSeeder;
use Modules\Backup\Models\BackupRun;
use Modules\Backup\Models\BackupSetting;
use Modules\Backup\Services\BackupService;
use Tests\TestCase;

class BackupModuleTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): array
    {
        // backup.* is platform-reserved (F18) — only superadmins exercise it.
        $user = User::factory()->create(['role' => 'admin']);
        $user->forceFill(['is_superadmin' => true])->save();
        $company = Company::create([
            'name' => 'Test Company',
            'is_active' => true,
            'default_currency_code' => 'USD',
        ]);
        $user->companies()->attach($company);
        Session::put('current_company_id', $company->id);

        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin']);
        BackupSeeder::seedPermissions();

        return [$user, $company];
    }

    private function service(): BackupService
    {
        return app(BackupService::class);
    }

    public function test_seeder_creates_backup_permissions(): void
    {
        Role::firstOrCreate(['code' => 'admin'], ['name' => 'Admin']);
        BackupSeeder::seedPermissions();

        $this->assertDatabaseHas('permissions', ['code' => 'backup.view']);
        $this->assertDatabaseHas('permissions', ['code' => 'backup.manage']);

        $adminRole = Role::where('code', 'admin')->first();
        $this->assertTrue($adminRole->permissions->pluck('code')->contains('backup.view'));
    }

    public function test_settings_roundtrip_with_defaults(): void
    {
        // Fresh table → defaults apply
        $this->assertTrue(BackupSetting::getBool('enabled', true));
        $this->assertSame(60, BackupSetting::getInt('interval_minutes', 60));

        BackupSetting::set('enabled', false);
        BackupSetting::set('interval_minutes', 15);

        $this->assertFalse(BackupSetting::getBool('enabled', true));
        $this->assertSame(15, BackupSetting::getInt('interval_minutes', 60));
    }

    public function test_auto_due_logic(): void
    {
        // No successful run → due immediately
        $this->assertTrue($this->service()->autoDue());

        // Recent success within interval → not due
        BackupRun::create(['filename' => 'a.sql.gz', 'status' => 'success', 'created_at' => now()]);
        $this->assertFalse($this->service()->autoDue());

        // Backdated past interval → due
        $run = BackupRun::latest()->first();
        $run->created_at = now()->subMinutes(61);
        $run->save();
        $this->assertTrue($this->service()->autoDue());

        // Tick-boundary jitter: interval=1min, last run finished 52s ago after
        // a 3s dump → due (old completion-based logic would skip this tick and
        // produce the every-2-minute cadence).
        BackupSetting::set('interval_minutes', 1);
        $run->created_at = now()->subSeconds(52);
        $run->duration_ms = 3000;
        $run->save();
        $this->assertTrue($this->service()->autoDue());

        // Genuinely recent run is still not due — no double-firing within a minute
        $run->created_at = now()->subSeconds(20);
        $run->save();
        $this->assertFalse($this->service()->autoDue());

        // Disabled → never due
        BackupSetting::set('enabled', false);
        $this->assertFalse($this->service()->autoDue());
    }

    public function test_filename_validation_blocks_traversal(): void
    {
        $this->expectException(\Symfony\Component\HttpKernel\Exception\NotFoundHttpException::class);
        $this->service()->absolutePath('../../etc/passwd');
    }

    public function test_delete_removes_file_and_record(): void
    {
        $dir = $this->service()->storagePath();
        $name = 'test-'.uniqid().'.sql.gz';
        file_put_contents($dir.'/'.$name, 'x');
        BackupRun::create(['filename' => $name, 'status' => 'success']);

        $this->service()->delete($name);

        $this->assertFileDoesNotExist($dir.'/'.$name);
        $this->assertDatabaseMissing('backup_runs', ['filename' => $name]);
    }

    public function test_prune_caps_kept_files_at_max_files(): void
    {
        // Isolate storage so real backups on disk are untouched
        $tmp = sys_get_temp_dir().'/bkp-test-'.uniqid();
        mkdir($tmp, 0755, true);
        $this->app->useStoragePath($tmp);

        try {
            BackupSetting::set('max_files', 3);
            BackupSetting::set('retention_days', 365); // keep the age rule out of the way

            $dir = $this->service()->storagePath();
            for ($i = 1; $i <= 5; $i++) {
                $name = "bkp-cap-{$i}.sql.gz";
                file_put_contents("{$dir}/{$name}", 'x');
                touch("{$dir}/{$name}", time() - (5 - $i) * 60); // 1 = oldest
                BackupRun::create(['filename' => $name, 'status' => 'success']);
            }

            $this->assertSame(2, $this->service()->prune());

            $this->assertCount(3, glob("{$dir}/*.sql*"));
            $this->assertFileDoesNotExist("{$dir}/bkp-cap-1.sql.gz");
            $this->assertFileDoesNotExist("{$dir}/bkp-cap-2.sql.gz");
            $this->assertFileExists("{$dir}/bkp-cap-5.sql.gz");
            $this->assertDatabaseMissing('backup_runs', ['filename' => 'bkp-cap-1.sql.gz']);
            $this->assertDatabaseHas('backup_runs', ['filename' => 'bkp-cap-5.sql.gz']);
        } finally {
            array_map('unlink', glob("{$tmp}/app/backups/*.sql*") ?: []);
        }
    }

    public function test_routes_require_auth_and_permission(): void
    {
        $this->getJson('backup/api/backups')->assertStatus(401);

        [$admin] = $this->admin();
        $this->actingAs($admin)->getJson('backup/api/status')->assertOk();
        $this->actingAs($admin)->getJson('backup/api/settings')->assertOk();

        // Non-admin without the permission is rejected
        $plain = User::factory()->create(['role' => 'staff']);
        $this->actingAs($plain)->getJson('backup/api/backups')->assertStatus(403);
        $this->actingAs($plain)->postJson('backup/api/backups/run')->assertStatus(403);
    }

    public function test_settings_update_validates_and_persists(): void
    {
        [$admin] = $this->admin();

        $this->actingAs($admin)->putJson('backup/api/settings', [
            'enabled' => false,
            'interval_minutes' => 30,
            'retention_days' => 7,
        ])->assertOk();

        $this->assertFalse(BackupSetting::getBool('enabled', true));
        $this->assertSame(30, BackupSetting::getInt('interval_minutes', 60));

        $this->actingAs($admin)->putJson('backup/api/settings', [
            'interval_minutes' => 99999,
        ])->assertStatus(422);
    }

    public function test_download_requires_download_permission_and_is_audited(): void
    {
        [$admin, $company] = $this->admin();

        $dir = $this->service()->storagePath();
        $name = 'dl-'.uniqid().'.sql.gz';
        file_put_contents($dir.'/'.$name, 'x');
        BackupRun::create(['filename' => $name, 'status' => 'success']);

        // A tenant role holding backup.view grants nothing — backup codes are
        // platform-reserved (F18), so dumping the multi-tenant DB stays
        // superadmin-only.
        $role = Role::create(['code' => 'bviewer', 'name' => 'Backup Viewer']);
        $role->permissions()->attach(Permission::where('code', 'backup.view')->value('id'));
        $viewer = User::factory()->create(['role' => 'bviewer']);
        $viewer->companies()->attach($company);

        $this->actingAs($viewer)->getJson('backup/api/backups')->assertStatus(403);
        $this->actingAs($viewer)->get("backup/api/backups/{$name}/download")->assertStatus(403);

        // backup.manage covers download via the {ns}.manage expansion — and
        // every download is audited, reason captured when provided.
        $this->actingAs($admin)
            ->get("backup/api/backups/{$name}/download?reason=DR%20drill")
            ->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'module' => 'backup',
            'action' => 'downloaded',
            'user_id' => $admin->id,
        ]);

        @unlink($dir.'/'.$name);
    }

    public function test_mysqldump_path_is_not_a_runtime_setting(): void
    {
        [$admin] = $this->admin();

        // The old DB-settable binary path was a command-execution hole — it
        // must be ignored even when submitted by a manager (B1).
        $this->actingAs($admin)->putJson('backup/api/settings', [
            'mysqldump_path' => 'C:\\Windows\\Temp\\shell.bat',
        ])->assertOk();

        $this->assertNull(BackupSetting::get('mysqldump_path'));
    }

    public function test_disabling_backups_pages_ops(): void
    {
        Mail::fake();
        config(['backup.alert_email' => 'ops@example.com']);

        [$admin] = $this->admin();

        $this->actingAs($admin)->putJson('backup/api/settings', [
            'enabled' => false,
        ])->assertOk();

        Mail::assertSent(
            \Modules\Backup\Mail\BackupAlertMail::class,
            fn ($m) => str_contains($m->alertSubject, 'DISABLED')
        );

        // Already-off → no repeat page on the next save
        $this->actingAs($admin)->putJson('backup/api/settings', [
            'enabled' => false,
        ])->assertOk();

        Mail::assertSentTimes(\Modules\Backup\Mail\BackupAlertMail::class, 1);
    }

    public function test_encryption_roundtrip_and_tamper_detection(): void
    {
        config(['backup.encryption_key' => bin2hex(random_bytes(32))]);

        $dir = sys_get_temp_dir().'/bkp-enc-'.uniqid();
        mkdir($dir, 0755, true);

        try {
            $src = $dir.'/plain.gz';
            file_put_contents($src, gzencode("CREATE TABLE x;\n-- Dump completed\n"));

            \Modules\Backup\Support\BackupCrypto::encryptFile($src, $src.'.enc');
            \Modules\Backup\Support\BackupCrypto::decryptFile($src.'.enc', $dir.'/out.gz');
            $this->assertSame(file_get_contents($src), file_get_contents($dir.'/out.gz'));

            // Flip a ciphertext byte → HMAC must reject before decrypting
            $bin = file_get_contents($src.'.enc');
            $bin[40] = chr(ord($bin[40]) ^ 0xFF);
            file_put_contents($dir.'/evil.enc', $bin);

            $this->expectException(\RuntimeException::class);
            \Modules\Backup\Support\BackupCrypto::decryptFile($dir.'/evil.enc', $dir.'/evil.out');
        } finally {
            array_map('unlink', glob($dir.'/*') ?: []);
        }
    }

    public function test_offsite_publish_copies_to_configured_path(): void
    {
        $offsite = sys_get_temp_dir().'/bkp-off-'.uniqid();
        config(['backup.offsite_path' => $offsite]);

        try {
            $dir = $this->service()->storagePath();
            $name = 'off-'.uniqid().'.sql.gz';
            file_put_contents($dir.'/'.$name, gzencode('data'));
            $run = BackupRun::create(['filename' => $name, 'status' => 'success']);

            $this->assertTrue($this->service()->publishToOffsite($dir.'/'.$name, $run));
            $this->assertFileExists($offsite.'/dumps/'.$name);
            $this->assertNotNull($run->fresh()->uploaded_at);

            @unlink($dir.'/'.$name);
        } finally {
            array_map('unlink', glob($offsite.'/dumps/*') ?: []);
        }
    }

    public function test_files_backup_archives_uploads(): void
    {
        $tmp = sys_get_temp_dir().'/bkp-files-'.uniqid();
        mkdir($tmp.'/app/public', 0755, true);
        file_put_contents($tmp.'/app/public/logo.txt', 'doc');
        $this->app->useStoragePath($tmp);
        config(['backup.encryption_key' => null]); // inspect the plaintext archive

        try {
            $run = $this->service()->runFiles('cli');

            $this->assertNotNull($run);
            $this->assertSame('files', $run->kind);
            $this->assertNotNull($run->sha256);

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($tmp.'/app/backups/'.$run->filename) === true);
            $names = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = str_replace('\\', '/', $zip->getNameIndex($i));
            }
            $zip->close();

            $this->assertContains('public/logo.txt', $names);
            $this->assertEmpty(array_filter($names, fn ($n) => str_starts_with($n, 'backups/')));
        } finally {
            array_map('unlink', glob($tmp.'/app/backups/*') ?: []);
        }
    }

    public function test_verify_passes_good_dump_and_catches_corruption(): void
    {
        $dir = $this->service()->storagePath();
        $name = 'vfy-'.uniqid().'.sql.gz';
        $raw = gzencode("CREATE TABLE t(x INT);\n-- Dump completed on 2026-01-01\n");
        file_put_contents($dir.'/'.$name, $raw);
        BackupRun::create(['filename' => $name, 'status' => 'success', 'sha256' => hash_file('sha256', $dir.'/'.$name)]);

        $good = $this->service()->verify($name);
        $this->assertTrue($good['ok'], json_encode($good['checks']));

        // Corrupted bytes → stored hash no longer matches → not OK
        file_put_contents($dir.'/'.$name, $raw.'X');
        $bad = $this->service()->verify($name);
        $this->assertFalse($bad['ok']);
        $this->assertFalse($bad['checks']['sha256']);

        @unlink($dir.'/'.$name);
    }

    public function test_verify_endpoint_runs_checks_and_audits(): void
    {
        [$admin] = $this->admin();
        $dir = $this->service()->storagePath();
        $name = 've-'.uniqid().'.sql.gz';
        file_put_contents($dir.'/'.$name, gzencode("x\n-- Dump completed\n"));
        BackupRun::create(['filename' => $name, 'status' => 'success']);

        $this->actingAs($admin)->postJson("backup/api/backups/{$name}/verify")->assertOk();
        $this->assertDatabaseHas('audit_logs', ['module' => 'backup', 'action' => 'verified']);

        @unlink($dir.'/'.$name);
    }

    public function test_download_of_encrypted_backup_returns_plaintext(): void
    {
        [$admin] = $this->admin();
        config(['backup.encryption_key' => bin2hex(random_bytes(32))]);

        $dir = $this->service()->storagePath();
        $raw = gzencode("CREATE TABLE z;\n-- Dump completed\n");
        $gzPath = $dir.'/raw-'.uniqid().'.gz';
        file_put_contents($gzPath, $raw);

        $name = 'enc-'.uniqid().'.sql.gz.enc';
        \Modules\Backup\Support\BackupCrypto::encryptFile($gzPath, $dir.'/'.$name);
        BackupRun::create(['filename' => $name, 'status' => 'success', 'encrypted' => true, 'sha256' => hash_file('sha256', $dir.'/'.$name)]);

        $response = $this->actingAs($admin)->get("backup/api/backups/{$name}/download");
        $response->assertOk();

        $tmp = $response->baseResponse->getFile()->getPathname();
        $this->assertSame($raw, file_get_contents($tmp));

        @unlink($tmp);
        @unlink($dir.'/'.$name);
        @unlink($gzPath);
    }

    public function test_interval_floor_is_five_minutes(): void
    {
        [$admin] = $this->admin();

        $this->actingAs($admin)->putJson('backup/api/settings', [
            'interval_minutes' => 1,
        ])->assertStatus(422);
    }
}
