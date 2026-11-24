<?php

namespace Modules\Repair\Services;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Repair\Models\RepDevice;
use Modules\Repair\Models\RepImeiFlag;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepJobStatusLog;
use Modules\Repair\Models\RepSetting;
use Modules\Repair\Models\RepStatus;
use Modules\Repair\Support\RepairSerial;

class JobSheetService
{
    /**
     * Create a job sheet: allocate a unique number, link/create the reusable
     * device row, persist parts as soft allocations, open the status log,
     * and fire the intake notification when the status calls for it.
     */
    public static function create(array $data): RepJobSheet
    {
        return DB::transaction(function () use ($data) {
            $companyId = (int) session('current_company_id');
            // The controller resolves branch_id through
            // BranchScope::writableBranchId (submitted value wins, access
            // checked, 0 = company-level). Explicit NULL stays NULL.
            $branchId = array_key_exists('branch_id', $data)
                ? $data['branch_id']
                : session('current_branch_id');

            $statusId = $data['status_id'] ?? self::defaultStatusId($companyId);

            // A job can't be born closed or released — that would skip
            // billing entirely. Terminal statuses are reached via changeStatus.
            if ($statusId && RepStatus::withoutGlobalScopes()->whereKey($statusId)->value('is_terminal')) {
                self::deny(__('A new job sheet cannot start in a closed status.'), 422);
            }

            self::assertSerialAllowed($data['serial_imei'] ?? null);

            // Reusable device registry — same customer + serial reuses the row.
            $deviceId = null;
            if (! empty($data['serial_imei'])) {
                $device = RepDevice::withoutGlobalScopes()->firstOrCreate(
                    [
                        'company_id' => $companyId,
                        'customer_id' => $data['customer_id'],
                        'serial_imei' => $data['serial_imei'],
                    ],
                    [
                        'brand_id' => $data['brand_id'] ?? null,
                        'model_id' => $data['model_id'] ?? null,
                    ]
                );
                $deviceId = $device->id;
            }

            $jobSheet = RepJobSheet::create([
                'company_id' => $companyId,
                'branch_id' => $branchId,
                'client_request_id' => $data['client_request_id'] ?? null,
                'job_sheet_no' => RepSetting::allocateJobSheetNo($companyId),
                'customer_id' => $data['customer_id'],
                'device_id' => $deviceId,
                'brand_id' => $data['brand_id'] ?? null,
                'model_id' => $data['model_id'] ?? null,
                'serial_imei' => $data['serial_imei'] ?? null,
                'device_password' => $data['device_password'] ?? null,
                'condition_notes' => $data['condition_notes'] ?? null,
                'checklist_id' => $data['checklist_id'] ?? null,
                'checklist_results' => $data['checklist_results'] ?? null,
                'issue_description' => $data['issue_description'] ?? null,
                'technician_notes' => $data['technician_notes'] ?? null,
                'technician_id' => $data['technician_id'] ?? null,
                'status_id' => $statusId,
                'expected_delivery_at' => $data['expected_delivery_at'] ?? null,
                'estimated_charge' => $data['estimated_charge'] ?? null,
                'serial_imei_hash' => RepairSerial::hash($data['serial_imei'] ?? null),
                'warranty_days' => array_key_exists('warranty_days', $data)
                    ? $data['warranty_days']
                    : (int) (RepSetting::forCompany($companyId)->default_warranty_days ?? 0),
                'created_by' => Auth::id(),
            ]);

            foreach ($data['parts'] ?? [] as $part) {
                $jobPart = $jobSheet->parts()->create([
                    'company_id' => $companyId,
                    'product_id' => $part['product_id'],
                    'quantity' => $part['quantity'],
                    'unit_price' => $part['unit_price'] ?? 0,
                    'status' => $part['status'] ?? 'allocated',
                ]);

                if (($part['status'] ?? 'allocated') === 'allocated') {
                    $jobPart->loadMissing('product');
                    RepairStock::reserve($jobPart, $jobSheet);
                }
            }

            if (($duplicate = self::duplicateJobWarning($companyId, $data['serial_imei'] ?? null, $jobSheet->id)) !== null) {
                self::logStatus($jobSheet, null, $statusId, "Intake warning: {$duplicate}");
            }

            self::logStatus($jobSheet, null, $statusId, 'Job sheet created');

            $jobSheet->refresh();
            RepairNotifier::statusChanged($jobSheet);

            return $jobSheet;
        });
    }

    /**
     * Transition the job to a new status with an audit log entry and, when
     * the new status flags it, an automated customer notification.
     */
    public static function changeStatus(RepJobSheet $jobSheet, int $toStatusId, ?string $note = null): RepJobSheet
    {
        $result = DB::transaction(function () use ($jobSheet, $toStatusId, $note) {
            // Serialize transitions on this job — two clerks racing a
            // release (or a release racing a void) see each other's commit.
            $locked = RepJobSheet::withoutGlobalScopes()
                ->where('company_id', $jobSheet->company_id)
                ->whereKey($jobSheet->id)->lockForUpdate()->first();
            if (! $locked || $locked->trashed()) {
                self::deny(__('This job sheet no longer exists.'), 404);
            }
            $jobSheet->setRawAttributes($locked->getAttributes(), true);

            $to = RepStatus::withoutGlobalScopes()
                ->where('company_id', $jobSheet->company_id)
                ->findOrFail($toStatusId);

            if ((int) $jobSheet->status_id === (int) $to->id) {
                return false; // no-op transition
            }

            $from = $jobSheet->status_id;
            $current = $from ? RepStatus::withoutGlobalScopes()->find($from) : null;
            $user = Auth::user();
            $note = $note !== null ? trim($note) : null;

            // Closed jobs stay closed — reopening a delivered/cancelled job
            // would let it be re-billed or re-released.
            if ($current?->is_terminal && ! $user?->hasPermission('repair.manage')) {
                self::deny(__('Job :no is closed (:status). Only a repair manager can reopen it.', ['no' => $jobSheet->job_sheet_no, 'status' => $current->name]), 403);
            }

            // Closing/cancelling/releasing is a managed act; status-only
            // holders (technicians) move work between in-progress statuses.
            if ($to->is_terminal && ! $user?->hasPermission('repair.job_sheets.manage')) {
                self::deny(__('Setting ":status" requires the repair.job_sheets.manage permission.', ['status' => $to->name]), 403);
            }

            // Closing with customer money still held would strand it.
            if ($to->is_terminal && ($held = RepairDepositService::heldBalance($jobSheet)) > 0.0001) {
                self::deny(__('Job :no still holds a deposit balance of :amount — apply it to the invoice or refund it before closing.', ['no' => $jobSheet->job_sheet_no, 'amount' => number_format($held, 2)]), 422, ['deposit_held' => true]);
            }

            // Release = the device leaves the counter. Without a fully paid
            // invoice that is free work, unless a manager deliberately
            // releases on credit and says why.
            if ($to->releases_device) {
                $sale = $jobSheet->sale_id
                    ? \App\Models\POSbot\Sale::withoutGlobalScopes()->whereKey($jobSheet->sale_id)->whereNull('deleted_at')->first()
                    : null;
                $outstanding = $sale ? (float) $sale->balance_due : null;

                if ($sale === null || $outstanding > 0.0001) {
                    if (! $user?->hasPermission('repair.release_unpaid')) {
                        self::deny($sale === null
                            ? __('Job :no has no invoice — bill it before releasing the device.', ['no' => $jobSheet->job_sheet_no])
                            : __('Invoice :invoice still owes :amount — collect payment before releasing the device.', ['invoice' => $sale->invoice_no, 'amount' => number_format($outstanding, 2)]),
                            422, ['payment_required' => true]);
                    }
                    if (mb_strlen((string) $note) < 5) {
                        self::deny(__('Releasing an unpaid repair requires a note explaining why (min. 5 characters).'), 422, ['note_required' => true]);
                    }

                    \App\Models\HRMbot\AuditLog::create([
                        'company_id' => $jobSheet->company_id,
                        'branch_id' => $jobSheet->branch_id,
                        'user_id' => Auth::id(),
                        'module' => 'repair',
                        'action' => 'released_unpaid',
                        'subject_type' => 'JobSheet',
                        'subject_id' => $jobSheet->id,
                        'subject_name' => $jobSheet->job_sheet_no,
                        'description' => "Device released before payment ({$to->name}): {$note}",
                        'new_values' => [
                            'invoice_no' => $sale?->invoice_no,
                            'balance_due' => $outstanding,
                            'note' => $note,
                        ],
                        'ip_address' => request()->ip(),
                        'user_agent' => request()->userAgent(),
                    ]);
                }
            }

            $updates = ['status_id' => $to->id];
            // Credentials are only needed while the device is on the bench —
            // a closed job keeps no customer PIN/passcode at rest.
            $purgeCredentials = $to->is_terminal && $jobSheet->getRawOriginal('device_password');
            if ($purgeCredentials) {
                $updates['device_password'] = null;
            }

            // Closing frees every part the job still holds — a cancelled job
            // must not keep units reserved forever.
            if ($to->is_terminal) {
                RepairStock::releaseAll($jobSheet);
            }

            // Releasing the device starts the warranty clock — once set,
            // warranty_until is evidence and is never recomputed.
            if ($to->releases_device && $jobSheet->warranty_until === null && (int) $jobSheet->warranty_days > 0) {
                $updates['warranty_until'] = now()->addDays((int) $jobSheet->warranty_days)->toDateString();
                RepairAudit::log('warranty_started', $jobSheet,
                    "Warranty started on {$jobSheet->job_sheet_no}: {$jobSheet->warranty_days} days, expires {$updates['warranty_until']}");
            }

            $jobSheet->update($updates);
            self::logStatus($jobSheet, $from, $to->id, $note);
            if ($purgeCredentials) {
                RepairAudit::log('device_credentials_purged', $jobSheet,
                    "Stored device credentials purged on closing {$jobSheet->job_sheet_no} ({$to->name})");
            }

            return true;
        });

        // Customer notification only after the transition committed.
        if ($result) {
            $jobSheet->refresh();
            RepairNotifier::statusChanged($jobSheet);
        }

        return $jobSheet;
    }

    /**
     * R17 — refuse a serial the company has flagged (stolen, fraud return,
     * refused service). Company-scoped by global scope; normalized so
     * "123-456" and "123456" match the same flag.
     */
    public static function assertSerialAllowed(?string $serial): void
    {
        $normalized = RepairSerial::normalize($serial);
        if ($normalized === null) {
            return;
        }

        $flag = RepImeiFlag::where('serial_imei', $normalized)->first();
        if ($flag) {
            self::deny(__('This device (…:serial) is flagged and cannot be accepted: :reason', ['serial' => mb_substr($normalized, -4), 'reason' => $flag->reason]), 422, ['imei_flagged' => true]);
        }
    }

    /**
     * R17 — warn when another open job already holds this serial: usually a
     * double intake, occasionally a flag-worthy repeat. Non-blocking; the
     * caller decides whether to surface the warning.
     */
    public static function duplicateJobWarning(int $companyId, ?string $serial, ?int $exceptId = null): ?string
    {
        $hash = RepairSerial::hash($serial);
        if ($hash === null) {
            return null;
        }

        $other = RepJobSheet::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('serial_imei_hash', $hash)
            ->whereNull('deleted_at')
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->whereDoesntHave('status', fn ($q) => $q->where('is_terminal', true))
            ->first();

        return $other ? __('serial …:serial is also open on :job', ['serial' => mb_substr(RepairSerial::normalize($serial), -4), 'job' => $other->job_sheet_no]) : null;
    }

    private static function deny(string $message, int $status, array $extra = []): never
    {
        throw new HttpResponseException(response()->json(['message' => $message] + $extra, $status));
    }

    public static function logStatus(RepJobSheet $jobSheet, ?int $from, ?int $to, ?string $note = null): void
    {
        RepJobStatusLog::create([
            'company_id' => $jobSheet->company_id,
            'job_sheet_id' => $jobSheet->id,
            'from_status_id' => $from,
            'to_status_id' => $to,
            'changed_by' => Auth::id(),
            'note' => $note,
        ]);
    }

    private static function defaultStatusId(int $companyId): ?int
    {
        return RepStatus::withoutGlobalScopes()
            ->where('company_id', $companyId)
            ->where('is_default', true)
            ->value('id');
    }
}
