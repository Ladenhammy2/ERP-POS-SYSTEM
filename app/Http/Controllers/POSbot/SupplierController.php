<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Support\NumberSequence;
use App\Models\POSbot\Supplier;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class SupplierController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $search = trim((string) $request->input('search', ''));
        $isTableRequest = $request->filled('page') || $request->filled('per_page')
            || $request->filled('sort') || $request->filled('export');

        if ($isTableRequest) {
            $query = $this->indexQuery($request, $search);
            $this->applySort($query, $request, [
                'name' => 'suppliers.name',
                'code' => 'suppliers.code',
                'type' => 'suppliers.type',
                'contact_person' => 'suppliers.contact_person',
                'phone' => 'suppliers.phone',
                'email' => 'suppliers.email',
                'city' => 'suppliers.city',
                'lead_time_days' => 'suppliers.lead_time_days',
                'opening_balance' => 'suppliers.opening_balance',
                'is_active' => 'suppliers.is_active',
                'created_at' => 'suppliers.created_at',
            ], 'suppliers.name');

            if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'suppliers', 'Suppliers')) {
                return $response;
            }

            $perPage = TableParams::perPage($request, 25);

            return response()->json($query->paginate($perPage));
        }

        $payload = Cache::remember('lookup:suppliers:' . sha1(json_encode([
            'company_id' => (int) session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => (int) Auth::id(),
            'search' => $search,
            'type' => $request->input('type'),
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : null,
            'branch_id' => $request->input('branch_id'),
        ])), now()->addSeconds(60), function () use ($request, $search) {
            return ['data' => $this->indexQuery($request, $search)->orderBy('suppliers.name')->get()];
        });

        return response()->json($payload);
    }

    private function indexQuery(Request $request, string $search)
    {
        $query = Supplier::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('suppliers.name', 'like', "%{$search}%")
                    ->orWhere('suppliers.code', 'like', "%{$search}%")
                    ->orWhere('suppliers.phone', 'like', "%{$search}%")
                    ->orWhere('suppliers.email', 'like', "%{$search}%")
                    ->orWhere('suppliers.contact_person', 'like', "%{$search}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('suppliers.type', $request->type);
        }

        if ($request->has('is_active')) {
            $query->where('suppliers.is_active', $request->boolean('is_active'));
        }

        if ($request->filled('branch_id')) {
            $locationId = (int) $request->branch_id;
            if ($locationId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('suppliers.branch_id');
            } else {
                // Suppliers are shared masters — a branch filter narrows to
                // that branch's own rows plus company-level (NULL) rows.
                BranchScope::assertCanAccess($locationId);
                $query->where(function ($q) use ($locationId) {
                    $q->where('suppliers.branch_id', $locationId)
                        ->orWhereNull('suppliers.branch_id');
                });
            }
        }

        return $query;
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn($row) => $row->name],
            ['name' => 'code', 'label' => __('Code'), 'accessor' => fn($row) => $row->code],
            ['name' => 'type', 'label' => __('Type'), 'accessor' => fn($row) => $row->type],
            ['name' => 'contact_person', 'label' => __('Contact Person'), 'accessor' => fn($row) => $row->contact_person],
            ['name' => 'phone', 'label' => __('Phone'), 'accessor' => fn($row) => $row->phone],
            ['name' => 'email', 'label' => __('Email'), 'accessor' => fn($row) => $row->email],
            ['name' => 'city', 'label' => __('City'), 'accessor' => fn($row) => $row->city],
            ['name' => 'opening_balance', 'label' => __('Opening Balance'), 'accessor' => fn($row) => $row->opening_balance],
            ['name' => 'is_active', 'label' => __('Status'), 'accessor' => fn($row) => $row->is_active ? 'Active' : 'Inactive'],
            ['name' => 'created_at', 'label' => __('Added On'), 'accessor' => fn($row) => $row->created_at],
        ];
    }

    /**
     * Lightweight search endpoint optimized for autocomplete/select dropdowns.
     */
    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = Supplier::query()->where('is_active', true);

        if ($search !== '') {
            if (DB::getDriverName() !== 'sqlite') {
                $query->where(function ($q) use ($search) {
                    $q->whereFullText(['name', 'code', 'phone', 'email', 'contact_person'], $search)
                      ->orWhere('name', 'like', "%{$search}%")
                      ->orWhere('code', 'like', "%{$search}%")
                      ->orWhere('phone', 'like', "%{$search}%")
                      ->orWhere('contact_person', 'like', "%{$search}%");
                });
            } else {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('code', 'like', "%{$search}%")
                      ->orWhere('phone', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%")
                      ->orWhere('contact_person', 'like', "%{$search}%");
                });
            }
        }

        $suppliers = $query
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'code', 'phone']);

        return response()->json(['data' => $suppliers]);
    }

    public function nextCode(): JsonResponse
    {
        return response()->json(['data' => ['code' => $this->peekSupplierCode()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'in:individual,business'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'alt_phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255'],
            'tax_number' => ['nullable', 'string', 'max:100'],
            'registration_number' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'opening_balance' => ['nullable', 'numeric', 'max:999999999999'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account' => ['nullable', 'string', 'max:100'],
            'lead_time_days' => ['nullable', 'integer', 'min:0'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'notification_opt_out' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        // Submitted branch wins ('0' = company-level, unrestricted-gated),
        // else the session pin — company-level create is unrestricted-only.
        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );
        if ($branchId === null) {
            BranchScope::assertCanViewCompanyLevel();
        }

        $code = $this->generateSupplierCode();

        $supplier = DB::transaction(function () use ($validated, $code, $branchId) {
            $supplier = Supplier::create(array_merge($validated, [
                'code' => $code,
                'branch_id' => $branchId,
            ]));

            $this->logAudit('created', $supplier, null, $supplier->getAttributes());

            return $supplier;
        });

        return response()->json([
            'message' => __('Supplier created successfully'),
            'data' => $supplier,
        ], 201);
    }

    public function show(Supplier $supplier): JsonResponse
    {
        return response()->json(['data' => $supplier]);
    }

    public function update(Request $request, Supplier $supplier): JsonResponse
    {
        BranchScope::assertWritable($supplier->branch_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'in:individual,business'],
            'contact_person' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'alt_phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255'],
            'tax_number' => ['nullable', 'string', 'max:100'],
            'registration_number' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'opening_balance' => ['nullable', 'numeric', 'max:999999999999'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account' => ['nullable', 'string', 'max:100'],
            'lead_time_days' => ['nullable', 'integer', 'min:0'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'notification_opt_out' => ['nullable', 'boolean'],
        ]);

        $oldValues = $supplier->getAttributes();

        DB::transaction(function () use ($supplier, $validated, $oldValues) {
            $supplier->update($validated);

            $this->logAudit('updated', $supplier, $oldValues, $supplier->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Supplier updated successfully'),
            'data' => $supplier->fresh(),
        ]);
    }

    public function destroy(Supplier $supplier): JsonResponse
    {
        BranchScope::assertWritable($supplier->branch_id);

        // Transaction-linked suppliers are referenced by documents and
        // products whose FKs are nullOnDelete — deleting would silently
        // strip the link. Table-level checks so trashed documents count
        // too (restoring a trashed PO would resurrect the reference).
        $usage = collect([
            'purchase orders' => DB::table('purchase_orders')->where('supplier_id', $supplier->id)->exists(),
            'goods received notes' => DB::table('goods_received_notes')->where('supplier_id', $supplier->id)->exists(),
            'expenses' => DB::table('expenses')->where('supplier_id', $supplier->id)->exists(),
            'products' => DB::table('products')->where('supplier_id', $supplier->id)->exists(),
        ])->filter()->keys();

        if ($usage->isNotEmpty()) {
            return response()->json([
                'message' => "Cannot delete a supplier that has {$usage->implode(', ')}. Deactivate it instead (is_active=false removes it from pickers).",
            ], 422);
        }

        $oldValues = $supplier->getAttributes();
        $name = $supplier->name;

        DB::transaction(function () use ($supplier, $oldValues, $name) {
            $supplier->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Supplier deleted successfully')]);
    }

    private function generateSupplierCode(): string
    {
        $companyId = session('current_company_id');
        $next = NumberSequence::nextForColumn(
            "posbot.supplier.code:{$companyId}",
            (new Supplier)->getTable(),
            'code',
            'SP-',
            ['company_id' => $companyId]
        );

        return 'SP-' . str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    private function peekSupplierCode(): string
    {
        $companyId = session('current_company_id');
        $next = NumberSequence::peekForColumn(
            "posbot.supplier.code:{$companyId}",
            (new Supplier)->getTable(),
            'code',
            'SP-',
            ['company_id' => $companyId]
        );

        return 'SP-' . str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    private function logAudit(string $action, ?Supplier $supplier, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $supplier?->company_id ?? session('current_company_id'),
            'branch_id' => $supplier?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'supplier',
            'action' => $action,
            'subject_type' => 'Supplier',
            'subject_id' => $supplier?->id,
            'subject_name' => $subjectName ?? ($supplier?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $supplier?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown supplier';

        return match ($action) {
            'created' => "Created supplier \"{$name}\"",
            'updated' => "Updated supplier \"{$name}\"",
            'deleted' => "Deleted supplier \"{$name}\"",
            default => "{$action} supplier \"{$name}\"",
        };
    }
}
