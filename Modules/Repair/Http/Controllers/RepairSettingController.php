<?php

namespace Modules\Repair\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Modules\Repair\Models\RepChecklist;
use Modules\Repair\Models\RepJobSheet;
use Modules\Repair\Models\RepSetting;
use Modules\Repair\Models\RepStatus;
use Modules\Repair\Services\RepairAudit;

class RepairSettingController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json([
            'data' => RepSetting::forCompany(),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        // Settings/statuses/checklists are company-level objects — a
        // branch-restricted holder must not reconfigure every branch's
        // pipeline (same gate as Accounting's company-wide levers).
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            // Safe on receipts/document numbers: letters, digits, dash only.
            'job_sheet_prefix' => ['nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9\-]*$/'],
            'terms_and_conditions' => ['nullable', 'string', 'max:10000'],
            'barcode_type' => ['nullable', 'in:qr,code128,none'],
            'paper_size' => ['nullable', 'in:A4,A5,thermal'],
            'labor_product_id' => ['nullable', self::serviceProductRule()],
            'diagnostic_product_id' => ['nullable', self::serviceProductRule()],
            'post_invoice_status_id' => ['nullable', \App\Support\TenantRule::exists('rep_statuses')],
            // 0 = no suggestion; a hint pre-filling the deposit form, never enforced.
            'deposit_suggest_percent' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // 0 = no default warranty; intake can still override per job.
            'default_warranty_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            // 0 = keep closed-job PII forever; otherwise anonymize after N days.
            'data_retention_days' => ['nullable', 'integer', 'min:0', 'max:3650'],
            'notify_subject' => ['nullable', 'string', 'max:255'],
            'notify_email_body' => ['nullable', 'string', 'max:5000'],
            'notify_sms_body' => ['nullable', 'string', 'max:1000'],
            'notify_whatsapp_body' => ['nullable', 'string', 'max:2000'],
            'notify_email_enabled' => ['nullable', 'boolean'],
            'notify_sms_enabled' => ['nullable', 'boolean'],
            'notify_whatsapp_enabled' => ['nullable', 'boolean'],
            'notify_in_app_enabled' => ['nullable', 'boolean'],
        ]);

        $settings = \Illuminate\Support\Facades\DB::transaction(function () use ($validated) {
            $settings = RepSetting::forCompany();
            $before = $settings->only(array_keys($validated));
            $settings->update($validated);
            RepairAudit::log('settings_updated', $settings, 'Repair settings updated', $before, $settings->only(array_keys($validated)), 'Setting', 'repair-settings');

            return $settings;
        });

        return response()->json(['message' => __('Repair settings saved.'), 'data' => $settings->fresh()]);
    }

    // ---- Statuses ----

    public function statuses(): JsonResponse
    {
        $payload = Cache::remember('lookup:repair-statuses:v2:' . sha1(json_encode([
            'company_id' => (int) session('current_company_id'),
            // RepStatus is branch-scoped — key on the caller's accessible
            // union or a restricted user receives another scope's list.
            'branches' => \App\Support\BranchScope::accessibleIds(),
        ])), now()->addSeconds(60), fn () => [
            'data' => RepStatus::orderBy('sort_order')->get(),
        ]);

        return response()->json($payload);
    }

    public function storeStatus(Request $request): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        $validated = $this->normalizeStatus($request->validate($this->statusRules()));

        $status = \Illuminate\Support\Facades\DB::transaction(function () use ($validated) {
            $status = RepStatus::create($validated + ['sort_order' => (int) (RepStatus::max('sort_order') ?? 0) + 10]);
            $this->enforceSingleDefault($status);
            RepairAudit::log('status_created', $status, "Status '{$status->name}' created", null, $status->getAttributes(), 'Status', $status->name);

            return $status;
        });

        return response()->json(['message' => __('Status created.'), 'data' => $status], 201);
    }

    public function updateStatus(Request $request, RepStatus $status): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        $validated = $this->normalizeStatus($request->validate($this->statusRules()));

        $status = \Illuminate\Support\Facades\DB::transaction(function () use ($status, $validated) {
            $locked = RepStatus::whereKey($status->id)->lockForUpdate()->firstOrFail();
            // In-use check is scope-free — a foreign-branch job using this
            // shared status must still block its semantic change.
            $inUse = RepJobSheet::withoutGlobalScopes()->where('company_id', $locked->company_id)
                ->where('status_id', $locked->id)->exists();

            // Jobs already closed under this status inherit its semantics —
            // removing terminal/release retroactively would reopen them.
            if ($inUse && (($validated['is_terminal'] ?? false) !== (bool) $locked->is_terminal
                    || ($validated['releases_device'] ?? false) !== (bool) $locked->releases_device)) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(response()->json([
                    'message' => __('Status \':name\' is used by job sheets — its terminal/release behaviour can\'t be changed. Create a new status instead.', ['name' => $locked->name]),
                ], 422));
            }

            $before = $locked->only(array_keys($validated));
            $locked->update($validated);
            $this->enforceSingleDefault($locked);
            RepairAudit::log('status_updated', $locked, "Status '{$locked->name}' updated", $before, $locked->only(array_keys($validated)), 'Status', $locked->name);

            return $locked;
        });

        return response()->json(['message' => __('Status updated.'), 'data' => $status]);
    }

    public function destroyStatus(RepStatus $status): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        \Illuminate\Support\Facades\DB::transaction(function () use ($status) {
            $locked = RepStatus::whereKey($status->id)->lockForUpdate()->firstOrFail();

            if (RepJobSheet::withoutGlobalScopes()->where('company_id', $locked->company_id)
                ->where('status_id', $locked->id)->exists()) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    response()->json(['message' => __('Status is in use by job sheets — reassign them first.')], 422));
            }
            if ($locked->is_default) {
                throw new \Illuminate\Http\Exceptions\HttpResponseException(
                    response()->json(['message' => __('The default status can\'t be deleted — set another status as default first.')], 422));
            }
            RepairAudit::log('status_deleted', $locked, "Status '{$locked->name}' deleted", $locked->getAttributes(), null, 'Status', $locked->name);
            $locked->delete();
        });

        return response()->json(['message' => __('Status deleted.')]);
    }

    // ---- Checklists ----

    public function checklists(): JsonResponse
    {
        return response()->json([
            'data' => RepChecklist::with('brand:id,name')->orderBy('name')->get(),
        ]);
    }

    public function storeChecklist(Request $request): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        $checklist = \Illuminate\Support\Facades\DB::transaction(function () use ($request) {
            $checklist = RepChecklist::create($request->validate($this->checklistRules()));
            RepairAudit::log('checklist_created', $checklist, "Checklist '{$checklist->name}' created", null, $checklist->getAttributes(), 'Checklist', $checklist->name);

            return $checklist;
        });

        return response()->json(['message' => __('Checklist created.'), 'data' => $checklist], 201);
    }

    public function updateChecklist(Request $request, RepChecklist $checklist): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        $checklist = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $checklist) {
            $before = $checklist->getAttributes();
            $checklist->update($request->validate($this->checklistRules()));
            RepairAudit::log('checklist_updated', $checklist, "Checklist '{$checklist->name}' updated", $before, $checklist->getAttributes(), 'Checklist', $checklist->name);

            return $checklist;
        });

        return response()->json(['message' => __('Checklist updated.'), 'data' => $checklist]);
    }

    public function destroyChecklist(RepChecklist $checklist): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();
        if (RepJobSheet::withoutGlobalScopes()->where('company_id', $checklist->company_id)
            ->where('checklist_id', $checklist->id)->exists()) {
            return response()->json(['message' => __('Checklist is used by job sheets — deactivate it instead.')], 422);
        }
        \Illuminate\Support\Facades\DB::transaction(function () use ($checklist) {
            RepairAudit::log('checklist_deleted', $checklist, "Checklist '{$checklist->name}' deleted", $checklist->getAttributes(), null, 'Checklist', $checklist->name);
            $checklist->delete();
        });

        return response()->json(['message' => __('Checklist deleted.')]);
    }

    /** A status that hands the device back always closes the job. */
    private function normalizeStatus(array $validated): array
    {
        if (! empty($validated['releases_device'])) {
            $validated['is_terminal'] = true;
        }

        return $validated;
    }

    /** Exactly one default status per company — newest one wins. */
    private function enforceSingleDefault(RepStatus $status): void
    {
        if ($status->is_default) {
            RepStatus::whereKeyNot($status->id)->where('is_default', true)->update(['is_default' => false]);
        }
    }

    /**
     * Labour/diagnostic charges must be real service items: same company
     * (TenantRule), active, non-stock, service type — pointing the settings
     * at a stockable physical product would silently deduct stock.
     */
    private static function serviceProductRule(): \Illuminate\Validation\Rules\Exists
    {
        return \App\Support\TenantRule::exists('products')
            ->where('type', 'service')
            ->where('is_active', 1)
            ->where('track_stock', 0);
    }

    private function statusRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:20', 'regex:/^(#[0-9a-fA-F]{3,8}|[a-zA-Z-]+)$/'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'is_default' => ['nullable', 'boolean'],
            'is_terminal' => ['nullable', 'boolean'],
            'releases_device' => ['nullable', 'boolean'],
            'notify_customer' => ['nullable', 'boolean'],
        ];
    }

    private function checklistRules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'brand_id' => ['nullable', \App\Support\TenantRule::existsForBranch('rep_brands')],
            'items' => ['required', 'array', 'min:1', 'max:200'],
            'items.*.label' => ['required', 'string', 'max:255'],
            'items.*.required' => ['nullable', 'boolean'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
