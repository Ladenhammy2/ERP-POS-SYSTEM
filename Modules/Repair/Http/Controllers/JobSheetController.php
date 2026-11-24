<?php

namespace Modules\Repair\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Support\BranchScope;
use App\Support\Idempotent;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepSetting;
use Modules\Repair\Services\JobSheetService;
use Modules\Repair\Services\RepairAudit;
use App\Support\TableParams;

class JobSheetController extends Controller
{
    use ExportsTable;
    use SortsTable;

    /**
     * Bulk exports leave the system for good — device identifiers are
     * masked to the last 4 characters unless the exporter is a repair
     * manager (IMEI + owner name is exactly what a fence wants).
     */
    protected function indexExportColumns(bool $unmasked = false): array
    {
        return [
            ['key' => 'job_sheet_no', 'label' => __('Job Sheet')],
            ['key' => 'customer.name', 'label' => __('Customer')],
            ['label' => __('Device'), 'value' => fn ($row) => trim(collect([$row->brand?->name, $row->deviceModel?->name])->filter()->implode(' ')) ?: '—'],
            ['label' => __('Serial / IMEI'), 'value' => fn ($row) => $unmasked ? ($row->serial_imei ?? '') : self::maskIdentifier($row->serial_imei)],
            ['key' => 'technician.name', 'label' => __('Technician')],
            ['key' => 'status.name', 'label' => __('Status')],
            ['key' => 'expected_delivery_at', 'label' => __('Expected'), 'format' => 'date'],
            ['key' => 'sale.invoice_no', 'label' => __('Invoice')],
        ];
    }

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $query = RepJobSheet::query()
            ->with([
                'customer:id,name,code,phone,email',
                'status:id,name,color,is_terminal',
                'technician:id,name',
                'brand:id,name',
                'deviceModel:id,name',
                'sale:id,invoice_no,grand_total,payment_status',
            ])
            ->leftJoin('customers as customers', 'rep_job_sheets.customer_id', '=', 'customers.id')
            ->leftJoin('users as technicians', 'rep_job_sheets.technician_id', '=', 'technicians.id')
            ->leftJoin('rep_brands as brands', 'rep_job_sheets.brand_id', '=', 'brands.id')
            ->leftJoin('rep_device_models as device_models', 'rep_job_sheets.model_id', '=', 'device_models.id')
            ->leftJoin('rep_statuses as statuses', 'rep_job_sheets.status_id', '=', 'statuses.id')
            ->leftJoin('sales as sales', 'rep_job_sheets.sale_id', '=', 'sales.id')
            ->select('rep_job_sheets.*')
            ->selectRaw(DB::connection()->getDriverName() === 'sqlite'
                ? "TRIM(IFNULL(brands.name, '') || ' ' || IFNULL(device_models.name, '')) as device_name"
                : "TRIM(CONCAT(IFNULL(brands.name, ''), ' ', IFNULL(device_models.name, ''))) as device_name");

        if ($search = trim((string) $request->get('search'))) {
            $query->where(function ($q) use ($search) {
                $q->where('rep_job_sheets.job_sheet_no', 'like', "%{$search}%")
                    ->orWhere('rep_job_sheets.serial_imei', 'like', "%{$search}%")
                    ->orWhere('customers.name', 'like', "%{$search}%")
                    ->orWhere('technicians.name', 'like', "%{$search}%")
                    ->orWhere('brands.name', 'like', "%{$search}%")
                    ->orWhere('device_models.name', 'like', "%{$search}%")
                    ->orWhere('sales.invoice_no', 'like', "%{$search}%");
            });
        }
        foreach (['status_id', 'technician_id', 'brand_id'] as $filter) {
            if ($request->filled($filter)) {
                $query->where("rep_job_sheets.{$filter}", $request->get($filter));
            }
        }
        if ($request->filled('branch_id')) {
            BranchScope::assertCanAccess((int) $request->branch_id);
            $query->where('rep_job_sheets.branch_id', $request->get('branch_id'));
        }
        if ($request->filled('from')) {
            $query->whereDate('rep_job_sheets.created_at', '>=', $request->get('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('rep_job_sheets.created_at', '<=', $request->get('to'));
        }
        if ($request->boolean('active_only')) {
            $query->whereHas('status', fn ($s) => $s->where('is_terminal', false));
        }

        $this->applySort($query, $request, [
            'job_sheet_no' => 'rep_job_sheets.job_sheet_no',
            'customer' => 'customers.name',
            'device' => 'device_name',
            'serial_imei' => 'rep_job_sheets.serial_imei',
            'technician' => 'technicians.name',
            'status' => 'statuses.name',
            'expected_delivery_at' => 'rep_job_sheets.expected_delivery_at',
            'sale' => 'sales.invoice_no',
        ], 'rep_job_sheets.created_at', 'desc');

        if (in_array($request->input('export'), ['csv', 'json', 'pdf', 'print'], true)) {
            $user = Auth::user();
            abort_unless($user->hasPermission('repair.export'), 403, 'Exporting repair records requires the repair.export permission.');
            $unmasked = $user->hasPermission('repair.manage');

            RepairAudit::log('job_sheets_exported', null,
                'Repair job sheets exported ('.$request->input('export').($unmasked ? ', unmasked' : ', IMEI masked').')',
                null, [
                    'format' => $request->input('export'),
                    'unmasked' => $unmasked,
                    'rows' => (clone $query)->count(),
                    'filters' => $request->except(['export', 'page']),
                ], 'JobSheetExport', 'Repair job sheets');

            if ($resp = $this->maybeExport($request, $query, $this->indexExportColumns($unmasked), 'repair-job-sheets', 'Repair Job Sheets')) {
                return $resp;
            }
        }

        return response()->json($query->paginate(TableParams::perPage($request, 15)));
    }

    public function store(Request $request): JsonResponse
    {
        // Replayed submission (double-click, network retry) — return the
        // job sheet this request already created instead of minting a
        // second ticket.
        if ($existing = Idempotent::existing(RepJobSheet::class, $request)) {
            return $this->createdResponse($existing, $request, true);
        }

        $validated = $request->validate([
            Idempotent::FIELD => Idempotent::rule(),
            ...$this->rules(),
        ]);

        // Branch resolution BEFORE the transaction: a submitted id/0 is
        // access-gated (0 = company-level, unrestricted only), absent =
        // session branch — and a restricted user resolving to nothing may
        // not mint a NULL-branch ticket they'd never see again (the model
        // hard-narrows, shared rows are off).
        $branchId = BranchScope::writableBranchId($request, session('current_branch_id'));
        if ($branchId === null && BranchScope::accessibleIds() !== null) {
            throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                'message' => __('Select a branch to create this job sheet under.'),
                'branch_required' => true,
            ], 422));
        }

        // Create + audit inside ONE transaction — a failed audit write
        // rolls the ticket back (fail-closed #22), and a duplicate-key
        // race loser replays the winner's row via Idempotent::run.
        $jobSheet = Idempotent::run($request, RepJobSheet::class, fn () => DB::transaction(function () use ($request, $validated, $branchId) {
            $jobSheet = JobSheetService::create([
                ...$validated,
                'branch_id' => $branchId,
                ...Idempotent::attribute($request),
            ]);

            if ($jobSheet->wasRecentlyCreated) {
                RepairAudit::log('job_created', $jobSheet, "Job sheet {$jobSheet->job_sheet_no} created", null, [
                    'customer_id' => $jobSheet->customer_id,
                    'brand_id' => $jobSheet->brand_id,
                    'model_id' => $jobSheet->model_id,
                    'status_id' => $jobSheet->status_id,
                    'estimated_charge' => $jobSheet->estimated_charge,
                    'warranty_days' => $jobSheet->warranty_days,
                    'has_password' => $jobSheet->device_password !== null,
                ]);
            }

            return $jobSheet;
        }));

        return $this->createdResponse($jobSheet, $request, ! $jobSheet->wasRecentlyCreated);
    }

    private function createdResponse(RepJobSheet $jobSheet, Request $request, bool $replayed): JsonResponse
    {
        return response()->json([
            'message' => __('Job sheet :no :state.', ['no' => $jobSheet->job_sheet_no, 'state' => $replayed ? __('already exists') : __('created')]),
            'replayed' => $replayed,
            'data' => $jobSheet->fresh($this->detailRelations()),
            // Non-blocking heads-up — e.g. the same device already has an
            // open job at another branch. The status log records it too.
            'imei_warning' => JobSheetService::duplicateJobWarning($jobSheet->company_id, $request->input('serial_imei'), $jobSheet->id),
        ], $replayed ? 200 : 201);
    }

    public function show(RepJobSheet $jobSheet): JsonResponse
    {
        return response()->json([
            'data' => $jobSheet->load($this->detailRelations()),
        ]);
    }

    /**
     * Fields that remain editable once a job is invoiced or closed — the
     * rest (customer, device identity, intake condition, estimate) is
     * evidence for disputes and must not change after the fact.
     */
    private const EDITABLE_WHEN_LOCKED = ['technician_notes'];

    public function update(Request $request, RepJobSheet $jobSheet): JsonResponse
    {
        $validated = $request->validate($this->rules(true));

        DB::transaction(function () use ($jobSheet, $validated) {
            $locked = RepJobSheet::withoutGlobalScopes()
                ->where('company_id', $jobSheet->company_id)
                ->whereKey($jobSheet->id)->lockForUpdate()->firstOrFail();
            $jobSheet->setRawAttributes($locked->getAttributes(), true);
            $isLocked = $jobSheet->sale_id || $jobSheet->status?->is_terminal;

            // status_id is never written directly — it goes through the
            // guarded transition below (permissions, paid-before-release).
            $fields = collect($validated)->except(['parts', 'status_id'])->toArray();

            // Blank password on the edit form means "keep the stored one" —
            // never wipe credentials by accident.
            if (array_key_exists('device_password', $fields) && ($fields['device_password'] === null || $fields['device_password'] === '')) {
                unset($fields['device_password']);
            }

            $jobSheet->fill($fields);
            $dirty = array_keys($jobSheet->getDirty());

            if ($isLocked && ($blocked = array_values(array_diff($dirty, self::EDITABLE_WHEN_LOCKED))) !== []) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('This job is invoiced or closed — only technician notes can be changed. Locked: :list.', ['list' => implode(', ', $blocked)]),
                    'job_locked' => true,
                    'locked_fields' => $blocked,
                ], 422));
            }

            // A serial change re-runs the flag check and keeps the
            // anonymization-proof hash in step.
            if (in_array('serial_imei', $dirty, true)) {
                JobSheetService::assertSerialAllowed($jobSheet->serial_imei);
                $jobSheet->serial_imei_hash = \Modules\Repair\Support\RepairSerial::hash($jobSheet->serial_imei);
            }

            $old = array_intersect_key($jobSheet->getOriginal(), array_flip($dirty));
            $new = array_intersect_key($jobSheet->getAttributes(), array_flip($dirty));
            // Never write a credential (or its ciphertext) to the audit log.
            foreach (['device_password'] as $secret) {
                if (array_key_exists($secret, $new)) {
                    $old[$secret] = $jobSheet->getRawOriginal($secret) ? '[set]' : null;
                    $new[$secret] = '[changed]';
                }
            }

            $jobSheet->save();

            $partsChanged = false;
            if (array_key_exists('parts', $validated)) {
                $current = $jobSheet->parts()->whereIn('status', ['estimated', 'allocated'])->get();
                $partsChanged = self::partSignature($current->toArray()) !== self::partSignature($validated['parts'] ?? []);

                if ($partsChanged && $isLocked) {
                    throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                        'message' => __('This job is invoiced or closed — its parts can no longer be changed.'),
                        'job_locked' => true,
                        'locked_fields' => ['parts'],
                    ], 422));
                }

                if ($partsChanged) {
                    // Replace pending allocations — used parts are locked.
                    $old['parts'] = self::partSignature($current->toArray());
                    // Release each held reservation before deleting the lines
                    // (used parts are untouched — their reservation converted
                    // to a deduction at billing).
                    $current->where('status', 'allocated')->each(
                        fn ($p) => \Modules\Repair\Services\RepairStock::release($p->loadMissing('product'), $jobSheet)
                    );
                    $jobSheet->parts()->whereIn('status', ['estimated', 'allocated'])->delete();
                    foreach ($validated['parts'] ?? [] as $part) {
                        $jobPart = $jobSheet->parts()->create([
                            'company_id' => $jobSheet->company_id,
                            'product_id' => $part['product_id'],
                            'quantity' => $part['quantity'],
                            'unit_price' => $part['unit_price'] ?? 0,
                            'status' => $part['status'] ?? 'allocated',
                        ]);
                        if (($part['status'] ?? 'allocated') === 'allocated') {
                            $jobPart->loadMissing('product');
                            \Modules\Repair\Services\RepairStock::reserve($jobPart, $jobSheet);
                        }
                    }
                    $new['parts'] = self::partSignature($validated['parts'] ?? []);
                }
            }

            if ($dirty !== [] || $partsChanged) {
                RepairAudit::log('job_updated', $jobSheet,
                    "Job sheet {$jobSheet->job_sheet_no} edited: ".implode(', ', array_keys($new)), $old, $new);
            }

            if (($validated['status_id'] ?? null) && (int) $validated['status_id'] !== (int) $jobSheet->status_id) {
                JobSheetService::changeStatus($jobSheet, (int) $validated['status_id']);
            }
        });

        return response()->json([
            'message' => __('Job sheet updated.'),
            'data' => $jobSheet->fresh($this->detailRelations()),
        ]);
    }

    /** "356938035643809" → "***********3809". */
    public static function maskIdentifier(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $len = mb_strlen($value);

        return $len <= 4 ? str_repeat('*', $len) : str_repeat('*', $len - 4).mb_substr($value, -4);
    }

    /** Order-independent fingerprint of pending part lines. */
    private static function partSignature(array $parts): array
    {
        $rows = array_map(fn ($p) => sprintf('%d|%.4f|%.4f', $p['product_id'], (float) $p['quantity'], (float) ($p['unit_price'] ?? 0)), $parts);
        sort($rows);

        return $rows;
    }

    /**
     * Archive (soft-delete) a job sheet. Deleting a ticket is how an
     * off-book repair disappears, so it needs its own permission, a reason,
     * an open (never-invoiced, not closed) job, and an audit row.
     */
    public function destroy(Request $request, RepJobSheet $jobSheet): JsonResponse
    {
        $reason = trim($request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ])['reason']);

        DB::transaction(function () use ($jobSheet, $reason) {
            $locked = RepJobSheet::withoutGlobalScopes()
                ->where('company_id', $jobSheet->company_id)
                ->whereKey($jobSheet->id)->lockForUpdate()->firstOrFail();
            $jobSheet->setRawAttributes($locked->getAttributes(), true);

            if ($jobSheet->sale_id) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('This job sheet has an invoice — billed jobs stay on record.'),
                ], 422));
            }
            if ($jobSheet->status?->is_terminal) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('Closed jobs cannot be archived.'),
                ], 422));
            }
            // A deposit is a money record — the job carrying it stays visible.
            if (\Modules\Repair\Models\RepDeposit::withoutGlobalScopes()
                ->where('company_id', $jobSheet->company_id)
                ->where('job_sheet_id', $jobSheet->id)->exists()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('This job has deposit records — refund any balance and keep the job on record.'),
                ], 422));
            }
            if ($jobSheet->parts()->where('status', 'used')->exists()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('This job has consumed parts — it cannot be archived.'),
                ], 422));
            }

            // Free everything this job still holds — an archived job must
            // not keep units reserved forever.
            \Modules\Repair\Services\RepairStock::releaseAll($jobSheet);

            JobSheetService::logStatus($jobSheet, $jobSheet->status_id, $jobSheet->status_id, "Archived: {$reason}");
            RepairAudit::log('job_archived', $jobSheet, "Job sheet {$jobSheet->job_sheet_no} archived: {$reason}",
                collect($jobSheet->getAttributes())->except('device_password')->all(), ['reason' => $reason]);

            $jobSheet->delete();
        });

        return response()->json(['message' => __('Job sheet archived.')]);
    }

    public function changeStatus(Request $request, RepJobSheet $jobSheet): JsonResponse
    {
        $validated = $request->validate([
            'status_id' => ['required', \App\Support\TenantRule::exists('rep_statuses')],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        JobSheetService::changeStatus($jobSheet, (int) $validated['status_id'], $validated['note'] ?? null);

        return response()->json([
            'message' => __('Status updated.'),
            'data' => $jobSheet->fresh($this->detailRelations()),
        ]);
    }

    /**
     * Credential reveal — the API otherwise only exposes has_password.
     * Dedicated permission, assigned technician only (repair.manage
     * excepted), a stated reason, throttled, and FAIL-CLOSED: no audit row,
     * no password. Credentials are purged automatically when the job closes.
     */
    public function revealCredentials(Request $request, RepJobSheet $jobSheet): JsonResponse
    {
        $reason = trim($request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:255'],
        ])['reason']);

        $user = Auth::user();
        if ($jobSheet->technician_id && (int) $jobSheet->technician_id !== (int) $user->id && ! $user->hasPermission('repair.manage')) {
            return response()->json(['message' => __('Only the assigned technician can view this device\'s credentials.')], 403);
        }
        if (! $jobSheet->has_password) {
            return response()->json(['message' => __('No device credentials are stored for this job.')], 404);
        }

        // Audit first — if it can't be written, the reveal doesn't happen.
        RepairAudit::log('reveal_device_credentials', $jobSheet,
            "Device password revealed for job sheet {$jobSheet->job_sheet_no}: {$reason}", null, ['reason' => $reason]);

        return response()->json([
            'data' => ['device_password' => $jobSheet->device_password],
        ])->header('Cache-Control', 'no-store, private');
    }

    /**
     * Intake receipt PDF — barcode/QR encodes the job-sheet number for
     * counter scan-back at pickup.
     */
    public function printReceipt(RepJobSheet $jobSheet)
    {
        // The receipt carries name, phone, email and IMEI — every copy is logged.
        RepairAudit::log('intake_receipt_printed', $jobSheet, "Intake receipt printed for {$jobSheet->job_sheet_no}");

        $jobSheet->load($this->detailRelations());
        $settings = RepSetting::forCompany($jobSheet->company_id);
        $company = \App\Models\Company::withoutGlobalScopes()->find($jobSheet->company_id);

        // The PDF embeds a CODE128 barcode (scannable job-sheet number). The
        // QR variant is rendered client-side by the browser print view, which
        // has qrcode.react available — no server-side QR dependency needed.
        $barcodeSvg = $settings->barcode_type !== 'none'
            ? $this->code128Svg($jobSheet->job_sheet_no)
            : null;

        $pdf = Pdf::loadView('repair::intake-receipt', [
            'job' => $jobSheet,
            'settings' => $settings,
            'company' => $company,
            'barcodeSvg' => $barcodeSvg,
        ])->setPaper(strtolower($settings->paper_size) === 'thermal' ? [0, 0, 226.77, 841.89] : $settings->paper_size);

        return $pdf->download("intake-{$jobSheet->job_sheet_no}.pdf");
    }

    private function rules(bool $updating = false): array
    {
        return [
            'customer_id' => [$updating ? 'sometimes' : 'required', \App\Support\TenantRule::existsForBranch('customers')],
            // Branch is chosen at intake and locked afterwards — moving a
            // job would strand its part reservations on the wrong shelf.
            'branch_id' => $updating
                ? ['prohibited']
                : ['nullable', 'integer', 'min:0'],
            'brand_id' => ['nullable', \App\Support\TenantRule::existsForBranch('rep_brands')],
            'model_id' => ['nullable', \App\Support\TenantRule::exists('rep_device_models')],
            'serial_imei' => ['nullable', 'string', 'max:50'],
            'device_password' => ['nullable', 'string', 'max:100'],
            'condition_notes' => ['nullable', 'string', 'max:5000'],
            'checklist_id' => ['nullable', \App\Support\TenantRule::exists('rep_checklists')],
            'checklist_results' => ['nullable', 'array', 'max:200'],
            'checklist_results.*.label' => ['required_with:checklist_results', 'string', 'max:255'],
            'checklist_results.*.checked' => ['nullable', 'boolean'],
            'checklist_results.*.note' => ['nullable', 'string', 'max:255'],
            'issue_description' => ['nullable', 'string', 'max:5000'],
            'technician_notes' => ['nullable', 'string', 'max:5000'],
            'technician_id' => ['nullable', \App\Support\TenantRule::companyUser()],
            'status_id' => ['nullable', \App\Support\TenantRule::exists('rep_statuses')],
            'expected_delivery_at' => ['nullable', 'date', 'after:2020-01-01', 'before:2100-01-01'],
            'estimated_charge' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            // NULL keeps the company default; 0 = no warranty on this job.
            'warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'parts' => ['nullable', 'array', 'max:200'],
            'parts.*.product_id' => ['required_with:parts', \App\Support\TenantRule::exists('products')],
            'parts.*.quantity' => ['required_with:parts', 'numeric', 'min:0.01', 'max:999999.9999'],
            'parts.*.unit_price' => ['nullable', 'numeric', 'min:0', 'max:99999999.9999'],
            // 'used' is set only by invoicing (when stock is deducted) — a
            // client can never mark a part consumed directly.
            'parts.*.status' => ['nullable', 'in:estimated,allocated'],
        ];
    }

    private function detailRelations(): array
    {
        return [
            'customer:id,name,code,phone,email,address',
            'status:id,name,color,is_terminal',
            'technician:id,name',
            'brand:id,name',
            'deviceModel:id,name',
            'checklist:id,name,items',
            'parts.product:id,name,sku,selling_price',
            'statusLogs.fromStatus:id,name',
            'statusLogs.toStatus:id,name',
            'statusLogs.changedBy:id,name',
            'sale:id,invoice_no,grand_total,amount_paid,balance_due,payment_status',
            'deposits.receiver:id,name',
            'deposits.refunds.refunder:id,name',
        ];
    }

    /**
     * Minimal inline CODE128-B barcode as SVG — no extra composer dep;
     * QR is rendered client-side on the React print view.
     */
    private function code128Svg(string $text): string
    {
        // Bar widths for CODE128-B values 0..94 (space..~), plus start/stop.
        $patterns = [
            '212222','222122','222221','121223','121322','131222','122213','122312','132212','221213',
            '221312','231212','112232','122132','122231','113222','123122','123221','223211','221132',
            '221231','213212','223112','312131','311222','321122','321221','312212','322112','322211',
            '212123','212321','232121','111323','131123','131321','112313','132113','132311','211313',
            '231113','231311','112133','112331','132131','113123','113321','133121','313121','211331',
            '231131','213113','213311','213131','311123','311321','331121','312113','312311','332111',
            '314111','221411','431111','111224','111422','121124','121421','141122','141221','112214',
            '112412','122114','122411','142112','142211','241211','221114','413111','241112','134111',
            '111242','121142','121241','114212','124112','124211','411212','421112','421211','212141',
            '214121','412121','111143','111341','131141','114113','114311','411113','411311','113141',
            '114131','311141','411131','211412','211214','211232','2331112',
        ];
        $start = 104; // Start B
        $chars = array_map('ord', str_split($text));
        $checksum = $start;
        $codes = [$start];
        foreach ($chars as $i => $ord) {
            $v = $ord - 32;
            $codes[] = $v;
            $checksum += $v * ($i + 1);
        }
        $codes[] = $checksum % 103;
        $codes[] = 106; // stop

        $x = 0;
        $svg = '';
        foreach ($codes as $code) {
            $pattern = $patterns[$code];
            for ($i = 0; $i < strlen($pattern); $i++) {
                $w = (int) $pattern[$i] * 2;
                if ($i % 2 === 0) {
                    $svg .= "<rect x=\"{$x}\" y=\"0\" width=\"{$w}\" height=\"50\" fill=\"#000\"/>";
                }
                $x += $w;
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" width="'.$x.'" height="50">'.$svg.'</svg>';
    }
}
