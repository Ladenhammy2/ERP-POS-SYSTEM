<?php

namespace Modules\Backup\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Modules\Backup\Models\BackupSetting;
use Modules\Backup\Services\BackupService;
use Modules\Backup\Support\BackupCrypto;

class BackupController extends Controller
{
    public function __construct(private BackupService $service) {}

    public function index(): JsonResponse
    {
        return response()->json(['data' => $this->service->list()]);
    }

    public function run(): JsonResponse
    {
        try {
            $run = $this->service->run('manual');
        } catch (\Throwable $e) {
            return response()->json(['message' => __('Backup failed: :error', ['error' => $e->getMessage()])], 500);
        }

        $this->audit('created', "Ran database backup {$run->filename}");

        return response()->json(['message' => __('Backup created.'), 'data' => $run], 201);
    }

    public function download(Request $request, string $filename)
    {
        $path = $this->service->absolutePath($filename);

        // Audit BEFORE streaming — a download is a bulk-PII exfiltration
        // event and must be attributable even if the transfer aborts.
        $reason = mb_substr((string) $request->input('reason', ''), 0, 500);
        $this->audit('downloaded', "Downloaded database backup {$filename}"
            .($reason !== '' ? " — reason: {$reason}" : ''));

        // Encrypted artifacts are decrypted to a temp file (HMAC-verified),
        // delivered under the plaintext name, then deleted after send.
        if (str_ends_with($filename, '.enc')) {
            $tmp = tempnam(sys_get_temp_dir(), 'bkpdl').'.out';
            BackupCrypto::decryptFile($path, $tmp);

            return response()->download($tmp, substr($filename, 0, -4))
                ->deleteFileAfterSend();
        }

        return response()->download($path, $filename);
    }

    public function verify(string $filename): JsonResponse
    {
        $result = $this->service->verify($filename);

        $this->audit('verified', sprintf(
            'Verified backup %s — %s (%s)',
            $filename,
            $result['ok'] ? 'PASSED' : 'FAILED',
            collect($result['checks'])->map(fn ($v, $k) => "{$k}:".($v === null ? 'n/a' : ($v ? 'ok' : 'fail')))->implode(', ')
        ));

        return response()->json(['data' => $result], $result['ok'] ? 200 : 422);
    }

    public function destroy(string $filename): JsonResponse
    {
        $this->service->delete($filename);

        $this->audit('deleted', "Deleted database backup {$filename}");

        return response()->json(['message' => __('Backup deleted.')]);
    }

    public function settingsShow(): JsonResponse
    {
        return response()->json(['data' => [
            'enabled' => BackupSetting::getBool('enabled', true),
            'interval_minutes' => BackupSetting::getInt('interval_minutes', 60),
            'retention_days' => BackupSetting::getInt('retention_days', 14),
            'max_files' => BackupSetting::getInt('max_files', 20),
            'max_total_mb' => BackupSetting::getInt('max_total_mb', 2048),
            'offsite_max_files' => BackupSetting::getInt('offsite_max_files', 60),
        ]]);
    }

    public function settingsUpdate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => 'nullable|boolean',
            'interval_minutes' => 'nullable|integer|min:5|max:1440',
            'retention_days' => 'nullable|integer|min:1|max:365',
            'max_files' => 'nullable|integer|min:1|max:1000',
            'max_total_mb' => 'nullable|integer|min:256|max:102400',
            'offsite_max_files' => 'nullable|integer|min:5|max:10000',
        ]);

        $old = [];
        foreach (array_keys($validated) as $key) {
            $old[$key] = BackupSetting::get($key);
        }

        foreach ($validated as $key => $value) {
            BackupSetting::set($key, $value);
        }

        $this->audit('updated', 'Updated backup settings', $old, $validated);

        // Anti-forensics: disabling backups is an attack-preparation step —
        // page ops on the on→off transition, not just an audit row.
        if (array_key_exists('enabled', $validated)
            && ! filter_var($validated['enabled'], FILTER_VALIDATE_BOOLEAN)
            && filter_var($old['enabled'] ?? '1', FILTER_VALIDATE_BOOLEAN)) {
            $this->service->alert(
                __('Automatic backups DISABLED'),
                __('Auto backups were switched off by user #:id from :ip', ['id' => Auth::id(), 'ip' => $request->ip()])
            );
        }

        return response()->json(['message' => __('Backup settings saved.')]);
    }

    public function status(): JsonResponse
    {
        return response()->json(['data' => $this->service->status()]);
    }

    private function audit(string $action, string $description, array $old = [], array $new = []): void
    {
        \App\Models\HRMbot\AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'backup',
            'action' => $action,
            'subject_type' => 'DatabaseBackup',
            'description' => $description,
            'old_values' => $old ?: null,
            'new_values' => $new ?: null,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
