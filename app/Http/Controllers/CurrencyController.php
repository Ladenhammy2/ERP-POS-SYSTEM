<?php

namespace App\Http\Controllers;

use App\Models\Currency;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CurrencyController extends Controller
{
    /**
     * Every column that stores a currency code as a loose string (no FK).
     * table => [column => label] — used by the delete in-use guard and by
     * index's references_count decoration.
     */
    private const REFERENCE_COLUMNS = [
        'companies' => ['default_currency_code' => 'company default currencies'],
        'employees' => [
            'currency_1' => 'employee salary currencies',
            'currency_2' => 'employee secondary salary currencies',
        ],
        'deliveries' => ['cost_currency' => 'delivery cost currencies'],
        'payslips' => [
            'currency_code' => 'payslips',
            'currency_code_2' => 'payslip secondary currencies',
        ],
        'payslip_items' => ['currency_code' => 'payslip items'],
        'allowances' => ['currency_code' => 'allowances'],
        'employee_allowance' => ['currency_code' => 'assigned allowances'],
        'deductions' => ['currency_code' => 'deductions'],
        'employee_deduction' => ['currency_code' => 'assigned deductions'],
        'advance_salary_requests' => ['currency_code' => 'advance salary requests'],
    ];

    public function index()
    {
        $counts = $this->referenceCountsByCode();

        return response()->json([
            'data' => Currency::orderBy('name')->get()->map(function ($c) use ($counts) {
                $c->references_count = $counts[$c->code] ?? 0;
                return $c;
            }),
        ]);
    }

    public function search(Request $request)
    {
        $search = trim((string) $request->get('search', ''));
        $limit = min((int) $request->get('limit', 30), 250);

        // Active only — pickers must not offer deactivated currencies for
        // NEW references. Existing references still resolve via lookup.
        $query = Currency::select(['id', 'code', 'name', 'symbol'])
            ->where('is_active', true);

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        $currencies = $query->orderBy('code')->limit($limit)->get();

        return response()->json(['data' => $currencies]);
    }

    public function store(Request $request)
    {
        $this->assertSuperadmin();

        $validated = $request->validate([
            'code' => 'required|string|size:3|unique:currencies,code',
            'name' => 'required|string|max:255',
            'symbol' => 'nullable|string|max:10',
            'country' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ]);

        $currency = DB::transaction(function () use ($validated) {
            $currency = Currency::create($validated);
            $this->logAudit('created', $currency, null, $currency->getAttributes());
            return $currency;
        });

        return response()->json(['data' => $currency, 'message' => __('Currency created successfully')], 201);
    }

    public function show(Currency $currency)
    {
        $this->logAudit('viewed', $currency);

        $currency->references_count = $this->referenceTotal($currency->code);

        return response()->json(['data' => $currency]);
    }

    public function lookup($currency)
    {
        $record = is_numeric($currency)
            ? Currency::find($currency)
            : Currency::where('code', strtoupper($currency))->first();

        if (!$record) {
            return response()->json(['message' => 'Currency not found'], 404);
        }

        return response()->json(['data' => $record]);
    }

    public function update(Request $request, Currency $currency)
    {
        $this->assertSuperadmin();

        $validated = $request->validate([
            // Immutable — consumers store the code as a loose string (no
            // FK), so renaming orphans every reference silently.
            'code' => ['sometimes', 'string', 'size:3', Rule::in([$currency->code])],
            'name' => 'required|string|max:255',
            'symbol' => 'nullable|string|max:10',
            'country' => 'nullable|string|max:255',
            'is_active' => 'boolean',
        ]);

        DB::transaction(function () use ($currency, $validated) {
            $oldValues = $currency->getAttributes();
            $currency->update(collect($validated)->except('code')->toArray());
            $this->logAudit('updated', $currency, $oldValues, $currency->fresh()->getAttributes());
        });

        return response()->json(['data' => $currency, 'message' => __('Currency updated successfully')]);
    }

    public function destroy(Currency $currency)
    {
        $this->assertSuperadmin();

        $breakdown = $this->referenceBreakdown($currency->code);
        if ($breakdown) {
            return response()->json([
                'message' => __('Currency :code is still in use and cannot be deleted: :list. Deactivate it instead.', ['code' => $currency->code, 'list' => implode(', ', $breakdown)]),
            ], 422);
        }

        DB::transaction(function () use ($currency) {
            $oldValues = $currency->getAttributes();
            $currency->delete();
            $this->logAudit('deleted', null, $oldValues, null, $currency->name);
        });

        return response()->json(['message' => __('Currency deleted successfully')]);
    }

    /**
     * Currencies are platform-wide reference data — tenant admins read the
     * list and pickers freely, but create/update/delete is the platform
     * owner's alone. Enforced here, not just hidden in the UI.
     */
    private function assertSuperadmin(): void
    {
        abort_unless(Auth::user()?->isSuperadmin(), 403, 'Only the platform owner can manage currencies.');
    }

    /** Per-source reference counts for one code — shared with assistant tooling. */
    public function referenceBreakdownFor(string $code): array
    {
        return $this->referenceBreakdown($code);
    }

    /** code => total references — shared with assistant tooling (single REFERENCE_COLUMNS source). */
    public function referenceCounts(): array
    {
        return $this->referenceCountsByCode();
    }

    /** code => total references, for the index decoration (one pass). */
    private function referenceCountsByCode(): array
    {
        $totals = [];
        foreach (self::REFERENCE_COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                DB::table($table)
                    ->select($column, DB::raw('count(*) as cnt'))
                    ->whereNotNull($column)
                    ->groupBy($column)
                    ->pluck('cnt', $column)
                    ->each(function ($cnt, $code) use (&$totals) {
                        $totals[$code] = ($totals[$code] ?? 0) + $cnt;
                    });
            }
        }

        return $totals;
    }

    /** Per-source counts for one code, for the delete guard message. */
    private function referenceBreakdown(string $code): array
    {
        $parts = [];
        foreach (self::REFERENCE_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $label) {
                $count = DB::table($table)->where($column, $code)->count();
                if ($count > 0) {
                    $parts[] = "{$count} {$label}";
                }
            }
        }

        return $parts;
    }

    /** Total references for one code (show payload). */
    private function referenceTotal(string $code): int
    {
        $total = 0;
        foreach (self::REFERENCE_COLUMNS as $table => $columns) {
            foreach (array_keys($columns) as $column) {
                $total += DB::table($table)->where($column, $code)->count();
            }
        }

        return $total;
    }

    private function logAudit(string $action, ?Currency $currency, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        AuditLog::create([
            'company_id' => session('current_company_id'),
            'user_id' => Auth::id(),
            'module' => 'currency',
            'action' => $action,
            'subject_type' => 'Currency',
            'subject_id' => $currency?->id,
            'subject_name' => $subjectName ?? ($currency?->name ?? null),
            'description' => $this->buildDescription($action, $currency?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $currencyName): string
    {
        $name = $currencyName ?? 'Unknown currency';

        return match ($action) {
            'created' => "Created currency \"{$name}\"",
            'updated' => "Updated currency \"{$name}\"",
            'deleted' => "Deleted currency \"{$name}\"",
            'viewed' => "Viewed currency \"{$name}\"",
            default => "{$action} currency \"{$name}\"",
        };
    }
}
