<?php

namespace App\Http\Controllers\POSbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;
use App\Support\BranchScope;
use App\Support\NumberSequence;
use App\Models\POSbot\Customer;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class CustomerController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $search = trim((string) $request->input('search', ''));
        $limit = $request->filled('limit') ? min((int) $request->limit, 100) : null;
        $isTableRequest = $request->filled('page') || $request->filled('per_page')
            || $request->filled('sort') || $request->filled('export');

        if ($isTableRequest) {
            $query = $this->indexQuery($request, $search);
            $this->applySort($query, $request, [
                'name' => 'customers.name',
                'code' => 'customers.code',
                'type' => 'customers.type',
                'phone' => 'customers.phone',
                'email' => 'customers.email',
                'city' => 'customers.city',
                'opening_balance' => 'customers.opening_balance',
                'is_active' => 'customers.is_active',
                'created_at' => 'customers.created_at',
            ], 'customers.name');

            if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'customers', 'Customers')) {
                return $response;
            }

            $perPage = TableParams::perPage($request, 25);

            return response()->json($query->paginate($perPage));
        }

        $payload = Cache::remember('lookup:customers:' . sha1(json_encode([
            'company_id' => (int) session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => (int) Auth::id(),
            'search' => $search,
            'type' => $request->input('type'),
            'is_active' => $request->has('is_active') ? $request->boolean('is_active') : null,
            'branch_id' => $request->input('branch_id'),
            'limit' => $limit,
        ])), now()->addSeconds(60), function () use ($request, $search, $limit) {
            $query = $this->indexQuery($request, $search)->orderBy('customers.name');
            $customers = $limit ? $query->limit($limit)->get() : $query->get();

            return ['data' => $customers];
        });

        return response()->json($payload);
    }

    private function indexQuery(Request $request, string $search)
    {
        $query = Customer::query();

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('customers.name', 'like', "%{$search}%")
                    ->orWhere('customers.code', 'like', "%{$search}%")
                    ->orWhere('customers.phone', 'like', "%{$search}%")
                    ->orWhere('customers.email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('type')) {
            $query->where('customers.type', $request->type);
        }

        if ($request->has('is_active')) {
            $query->where('customers.is_active', $request->boolean('is_active'));
        }

        if ($request->filled('branch_id')) {
            $locationId = (int) $request->branch_id;
            if ($locationId === 0) {
                BranchScope::assertCanViewCompanyLevel();
                $query->whereNull('customers.branch_id');
            } else {
                // Customers are shared masters — a branch filter narrows to
                // that branch's own rows plus company-level (NULL) rows.
                BranchScope::assertCanAccess($locationId);
                $query->where(function ($q) use ($locationId) {
                    $q->where('customers.branch_id', $locationId)
                        ->orWhereNull('customers.branch_id');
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
     * Returns a limited set of matching customers with only the fields needed.
     */
    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);

        $query = Customer::query()->where('is_active', true);

        if ($search !== '') {
            // Use FULLTEXT search on MySQL for better performance, fall back to LIKE on SQLite
            if (DB::getDriverName() !== 'sqlite') {
                $query->where(function ($q) use ($search) {
                    $q->whereFullText(['name', 'code', 'phone', 'email'], $search)
                      ->orWhere('name', 'like', "%{$search}%")
                      ->orWhere('code', 'like', "%{$search}%")
                      ->orWhere('phone', 'like', "%{$search}%");
                });
            } else {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('code', 'like', "%{$search}%")
                      ->orWhere('phone', 'like', "%{$search}%")
                      ->orWhere('email', 'like', "%{$search}%");
                });
            }
        }

        $customers = $query
            ->orderBy('name')
            ->limit($limit)
            ->get(['id', 'name', 'code', 'phone', 'credit_balance']);

        return response()->json(['data' => $customers]);
    }

    public function nextCode(): JsonResponse
    {
        return response()->json(['data' => ['code' => $this->peekCustomerCode()]]);
    }

    /**
     * Lightweight outstanding balance for a customer (opening_balance + unpaid sales).
     */
    public function balance(Customer $customer): JsonResponse
    {
        $opening = (float) ($customer->opening_balance ?? 0);

        // R6 — credit exposure is a company-level fact: the customer owes
        // the company, not one branch. The earlier branch-sliced figure
        // understated debt rung up at sibling locations (exactly where a
        // credit-limit check would be gamed). Keep the slice as a
        // secondary metric for the UI.
        $salesBalance = 0;
        $branchSalesBalance = 0;
        if (\Schema::hasTable('sales')) {
            $base = fn () => \DB::table('sales')->whereNull('sales.deleted_at')
                ->where('customer_id', $customer->id)
                ->where('company_id', $customer->company_id)
                ->whereIn('status', \App\Models\POSbot\Sale::LIVE_STATUSES);

            $salesBalance = (float) $base()->sum('balance_due');

            $branchQuery = $base();
            BranchScope::constrain($branchQuery, 'branch_id');
            $branchSalesBalance = (float) $branchQuery->sum('balance_due');
        }

        return response()->json([
            'data' => [
                'opening_balance' => $opening,
                'sales_balance' => $salesBalance,
                'branch_sales_balance' => $branchSalesBalance,
                'total_outstanding' => $opening + $salesBalance,
                'branch_outstanding' => $opening + $branchSalesBalance,
                'credit_limit' => $customer->credit_limit !== null ? (float) $customer->credit_limit : null,
                'credit_balance' => (float) ($customer->credit_balance ?? 0),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'in:individual,business'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'alt_phone' => ['nullable', 'string', 'max:50'],
            'tax_number' => ['nullable', 'string', 'max:100'],
            'registration_number' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'opening_balance' => ['nullable', 'numeric', 'max:999999999999'],
            'credit_limit' => ['nullable', 'numeric', 'max:999999999999'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'notification_opt_out' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer', 'min:0'],
        ]);

        // Submitted branch wins ('0' = company-level, unrestricted-gated),
        // else the session pin — a NULL stamp on a restricted user would be
        // a company-level write, so gate it instead of silently broadening.
        $branchId = BranchScope::writableBranchId(
            $request,
            session('current_branch_id') ? (int) session('current_branch_id') : null
        );
        if ($branchId === null) {
            BranchScope::assertCanViewCompanyLevel();
        }

        $code = $this->generateCustomerCode();

        $customer = DB::transaction(function () use ($validated, $code, $branchId) {
            $customer = Customer::create(array_merge($validated, [
                'code' => $code,
                'branch_id' => $branchId,
            ]));

            $this->logAudit('created', $customer, null, $customer->getAttributes());

            return $customer;
        });

        return response()->json([
            'message' => __('Customer created successfully'),
            'data' => $customer,
        ], 201);
    }

    public function show(Customer $customer): JsonResponse
    {
        return response()->json(['data' => $customer]);
    }

    public function update(Request $request, Customer $customer): JsonResponse
    {
        // Company-level customers (NULL branch) are shared config — only
        // unrestricted users may rewrite them.
        BranchScope::assertWritable($customer->branch_id);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'in:individual,business'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'alt_phone' => ['nullable', 'string', 'max:50'],
            'tax_number' => ['nullable', 'string', 'max:100'],
            'registration_number' => ['nullable', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'opening_balance' => ['nullable', 'numeric', 'max:999999999999'],
            'credit_limit' => ['nullable', 'numeric', 'max:999999999999'],
            'payment_terms' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['nullable', 'boolean'],
            'notification_opt_out' => ['nullable', 'boolean'],
        ]);

        $oldValues = $customer->getAttributes();

        DB::transaction(function () use ($customer, $validated, $oldValues) {
            $customer->update($validated);

            $this->logAudit('updated', $customer, $oldValues, $customer->fresh()->getAttributes());
        });

        return response()->json([
            'message' => __('Customer updated successfully'),
            'data' => $customer->fresh(),
        ]);
    }

    public function destroy(Customer $customer): JsonResponse
    {
        BranchScope::assertWritable($customer->branch_id);

        // The seeded Walk-in row is where anonymous (customer_id NULL)
        // sales fold in the customer reports — deleting it silently
        // orphans that attribution.
        $walkInId = Customer::withoutGlobalScopes()
            ->where('company_id', $customer->company_id)
            ->where('name', 'like', '%walk%')
            ->value('id');
        if ($walkInId && (int) $customer->id === (int) $walkInId) {
            return response()->json([
                'message' => __('The Walk-in customer is required for anonymous sales and reports — it cannot be deleted. Deactivate it instead.'),
            ], 422);
        }

        // Transaction-linked customers are referenced by documents whose
        // FKs are nullOnDelete — deleting would silently strip the link.
        // Table-level checks so trashed documents count too (restoring a
        // trashed sale would resurrect the reference).
        $usage = collect([
            'sales' => DB::table('sales')->where('customer_id', $customer->id)->exists(),
            'quotations' => DB::table('quotations')->where('customer_id', $customer->id)->exists(),
            'proformas' => DB::table('proformas')->where('customer_id', $customer->id)->exists(),
            'sales returns' => DB::table('sales_returns')->where('customer_id', $customer->id)->exists(),
        ])->filter()->keys();

        if ($usage->isNotEmpty()) {
            return response()->json([
                'message' => "Cannot delete a customer that has {$usage->implode(', ')}. Deactivate it instead (is_active=false removes it from pickers).",
            ], 422);
        }

        $oldValues = $customer->getAttributes();
        $name = $customer->name;

        DB::transaction(function () use ($customer, $oldValues, $name) {
            $customer->delete();

            $this->logAudit('deleted', null, $oldValues, null, $name);
        });

        return response()->json(['message' => __('Customer deleted successfully')]);
    }

    private function generateCustomerCode(): string
    {
        $companyId = session('current_company_id');
        $next = NumberSequence::nextForColumn(
            "posbot.customer.code:{$companyId}",
            (new Customer)->getTable(),
            'code',
            'CU-',
            ['company_id' => $companyId]
        );

        return 'CU-' . str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    private function peekCustomerCode(): string
    {
        $companyId = session('current_company_id');
        $next = NumberSequence::peekForColumn(
            "posbot.customer.code:{$companyId}",
            (new Customer)->getTable(),
            'code',
            'CU-',
            ['company_id' => $companyId]
        );

        return 'CU-' . str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    private function logAudit(string $action, ?Customer $customer, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $customer?->company_id ?? session('current_company_id'),
            'branch_id' => $customer?->branch_id ?? session('current_branch_id'),
            'user_id' => $user?->id,
            'module' => 'customer',
            'action' => $action,
            'subject_type' => 'Customer',
            'subject_id' => $customer?->id,
            'subject_name' => $subjectName ?? ($customer?->name ?? null),
            'description' => $this->buildDescription($action, $subjectName ?? $customer?->name),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $name): string
    {
        $name = $name ?? 'Unknown customer';

        return match ($action) {
            'created' => "Created customer \"{$name}\"",
            'updated' => "Updated customer \"{$name}\"",
            'deleted' => "Deleted customer \"{$name}\"",
            default => "{$action} customer \"{$name}\"",
        };
    }
}
