<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\Branch;
use App\Models\HRMbot\Employee;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Support\BranchScope;
use App\Support\TableParams;

class EmployeeController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        $isTableRequest = $request->filled('page') || $request->filled('per_page')
            || $request->filled('sort') || $request->filled('export');

        if (! $isTableRequest) {
            return response()->json([
                'data' => Employee::with('department')->orderBy('first_name')->get(),
            ]);
        }

        $query = Employee::with('department:id,name')->select('employees.*');
        $search = trim((string) $request->input('search', ''));

        if ($search !== '') {
            $nameExpression = DB::getDriverName() === 'sqlite'
                ? "first_name || ' ' || last_name"
                : "CONCAT(first_name, ' ', last_name)";

            $query->where(function ($q) use ($search, $nameExpression) {
                $q->where('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhereRaw("{$nameExpression} LIKE ?", ["%{$search}%"])
                    ->orWhere('employees.email', 'like', "%{$search}%")
                    ->orWhere('employees.phone', 'like', "%{$search}%")
                    ->orWhere('employees.job_title', 'like', "%{$search}%")
                    ->orWhereHas('department', function ($dq) use ($search) {
                        $dq->where('departments.name', 'like', "%{$search}%");
                    });
            });
        }

        if ($request->filled('department_id')) {
            $query->where('employees.department_id', $request->department_id);
        }

        if ($request->filled('status')) {
            $query->where('employees.status', $request->status);
        }

        if ($request->filled('employment_type')) {
            $query->where('employees.employment_type', $request->employment_type);
        }

        $this->applySort($query, $request, [
            'employee_number' => 'employees.employee_number',
            'name' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'email' => 'employees.email',
            'department' => fn($q, $dir) => $q
                ->leftJoin('departments', 'departments.id', '=', 'employees.department_id')
                ->orderBy('departments.name', $dir),
            'job_title' => 'employees.job_title',
            'status' => 'employees.status',
            'salary_1' => 'employees.salary_1',
            'salary_2' => 'employees.salary_2',
            'created_at' => 'employees.created_at',
        ], 'employees.first_name', 'asc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'employees', 'Employees')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);

        return response()->json($query->paginate($perPage));
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee_number', 'label' => __('Employee #'), 'accessor' => fn($row) => $row->employee_number],
            ['name' => 'name', 'label' => __('Name'), 'accessor' => fn($row) => $row->name],
            ['name' => 'email', 'label' => __('Email'), 'accessor' => fn($row) => $row->email],
            ['name' => 'department', 'label' => __('Department'), 'accessor' => fn($row) => $row->department?->name],
            ['name' => 'job_title', 'label' => __('Job Title'), 'accessor' => fn($row) => $row->job_title],
            ['name' => 'status', 'label' => __('Status'), 'accessor' => fn($row) => $row->status],
            ['name' => 'termination_date', 'label' => __('Termination Date'), 'accessor' => fn($row) => $row->termination_date?->toDateString()],
            ['name' => 'salary_1', 'label' => __('Salary 1'), 'accessor' => fn($row) => trim($row->salary_1 . ' ' . $row->currency_1)],
            ['name' => 'salary_2', 'label' => __('Salary 2'), 'accessor' => fn($row) => trim($row->salary_2 . ' ' . $row->currency_2)],
        ];
    }

    /**
     * Lightweight search endpoint for employee autocomplete dropdowns.
     */
    public function search(Request $request): JsonResponse
    {
        $search = trim((string) $request->input('search', ''));
        $limit = min((int) $request->input('limit', 30), 100);
        $unlinkedOnly = $request->boolean('unlinked_only');
        $currentUserId = $request->integer('current_user_id');
        $includeInactive = $request->boolean('include_inactive');

        $query = Employee::query()->with('department:id,name');

        if ($unlinkedOnly) {
            $query->where(function ($q) use ($currentUserId) {
                $q->whereNull('user_id')->orWhere('user_id', $currentUserId);
            });
        }

        // Assignment pickers (payslips, leave, allowances, …) only make sense
        // for active staff — mirror departments' status='active' filter.
        // ?include_inactive=1 opts out (report filters need leavers for
        // historical filtering). The user already linked to
        // current_user_id stays visible even when inactive.
        if (! $includeInactive) {
            $query->where(function ($q) use ($unlinkedOnly, $currentUserId) {
                $q->where('status', 'active');
                if ($unlinkedOnly && $currentUserId) {
                    $q->orWhere('user_id', $currentUserId);
                }
            });
        }

        if ($search !== '') {
            $nameExpression = DB::getDriverName() === 'sqlite'
                ? "first_name || ' ' || last_name"
                : "CONCAT(first_name, ' ', last_name)";

            $query->where(function ($q) use ($search, $nameExpression) {
                $q->where('first_name', 'like', "%{$search}%")
                  ->orWhere('last_name', 'like', "%{$search}%")
                  ->orWhereRaw("{$nameExpression} LIKE ?", ["%{$search}%"])
                  ->orWhere('employee_number', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('phone', 'like', "%{$search}%");
            });
        }

        // F10 mirror of api/users/search — a session with zero effective
        // permissions (e.g. the self-service employee portal) gets no staff
        // directory at all. The pickers that legitimately consume this
        // endpoint are all reached only through permissioned screens.
        $actor = Auth::user();
        if ($actor && ! $actor->isAdmin() && ! $actor->isSuperadmin() && $actor->permissionCodes() === []) {
            return response()->json(['message' => __('You do not have permission to perform this action.')], 403);
        }

        $employees = $query->orderBy('first_name')->limit($limit)->get();

        $result = $employees->map(function ($emp) {
            return [
                'id' => $emp->id,
                'name' => $emp->name,
                'first_name' => $emp->first_name,
                'last_name' => $emp->last_name,
                'employee_code' => $emp->employee_number,
                'employee_number' => $emp->employee_number,
                'department' => $emp->department ? ['id' => $emp->department->id, 'name' => $emp->department->name] : null,
            ];
        });

        return response()->json(['data' => $result]);
    }

    public function store(Request $request): JsonResponse
    {
        // Idempotent create — a replayed POST returns the original row
        // instead of a duplicate (see App\Support\Idempotent).
        if ($existing = \App\Support\Idempotent::existing(Employee::class, $request)) {
            return response()->json([
                'message' => __('Employee created successfully'),
                'data' => $existing->load('department'),
            ], 200);
        }

        // '0' is the company-level pseudo location (Head Office) — the
        // branch picker submits it when the company has no real branches;
        // normalize to NULL before the exists rule runs.
        BranchScope::normalizeBranchField($request);

        $validated = $request->validate($this->rules() + [
            \App\Support\Idempotent::FIELD => \App\Support\Idempotent::rule(),
        ]);

        BranchScope::assertCanAccess($validated['branch_id'] ?? null);
        $this->normalizeTermination($validated);

        if ($request->hasFile('profile_picture')) {
            // R3 — private storage; served via the scoped photo endpoint.
            $validated['profile_picture'] = \App\Support\SecureUpload::image(
                $request->file('profile_picture'), 'photo', ['dir' => 'employee-photos', 'field' => 'profile_picture']
            )->storage_key;
        }

        $employee = \App\Support\Idempotent::run(
            $request, Employee::class, fn () => Employee::create($validated)
        );

        $this->logAudit('created', $employee, null, $employee->getAttributes());

        return response()->json([
            'message' => __('Employee created successfully'),
            'data' => $employee->load('department'),
        ], 201);
    }

    /**
     * Lightweight label resolution for async selects; unlike show(), this
     * is not an audit-worthy detail view.
     */
    public function lookup(Employee $employee): JsonResponse
    {
        return response()->json(['data' => [
            'id' => $employee->id,
            'name' => $employee->name,
            'first_name' => $employee->first_name,
            'last_name' => $employee->last_name,
            'employee_number' => $employee->employee_number,
            'employee_code' => $employee->employee_number,
        ]]);
    }

    public function show(Employee $employee): JsonResponse
    {
        $this->logAudit('viewed', $employee);

        return response()->json(['data' => $employee->load('department')]);
    }

    public function update(Request $request, Employee $employee): JsonResponse
    {
        BranchScope::normalizeBranchField($request);

        $validated = $request->validate($this->rules($employee));

        BranchScope::assertCanAccess($validated['branch_id'] ?? null);
        $this->normalizeTermination($validated);

        if ($request->hasFile('profile_picture')) {
            $validated['profile_picture'] = \App\Support\SecureUpload::image(
                $request->file('profile_picture'), 'photo',
                ['dir' => 'employee-photos', 'field' => 'profile_picture', 'company_id' => $employee->company_id]
            )->storage_key;
        }

        $oldValues = $employee->getAttributes();
        $replacedPhoto = isset($validated['profile_picture']) ? $oldValues['profile_picture'] : null;

        $employee->update($validated);

        // Replaced photo outlives the row — drop it (both legacy public and
        // current local layouts).
        if ($replacedPhoto) {
            $this->deletePhotoFile($replacedPhoto, $employee->company_id);
        }

        $this->logAudit('updated', $employee, $oldValues, $employee->fresh()->getAttributes());

        return response()->json([
            'message' => __('Employee updated successfully'),
            'data' => $employee->load('department'),
        ]);
    }

    public function destroy(Employee $employee): JsonResponse
    {
        $oldValues = $employee->getAttributes();
        $employeeName = $employee->name;
        $photo = $employee->profile_picture;

        $employee->delete();

        $this->logAudit('deleted', null, $oldValues, null, $employeeName);

        if ($photo) {
            $this->deletePhotoFile($photo, $employee->company_id);
        }

        return response()->json([
            'message' => __('Employee deleted successfully'),
        ]);
    }

    /**
     * R3 — scoped photo serve. Route-model binding hides foreign-tenant
     * employees entirely (404), and the bytes live on the private `local`
     * disk. Rows pointing at the legacy public `storage/employees/…`
     * layout are migrated to private storage on first serve, so the
     * guessable public URL stops working as soon as the photo is viewed.
     */
    public function photo(Employee $employee)
    {
        $stored = $employee->profile_picture;
        if (! $stored) {
            abort(404, __('No photo.'));
        }

        $key = $this->localPhotoKey($employee, $stored);
        if (! $key || ! Storage::disk('local')->exists($key)) {
            abort(404, __('File not found.'));
        }

        return Storage::disk('local')->response($key, null, [
            'Content-Type' => Storage::disk('local')->mimeType($key) ?: 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
    }

    /**
     * Resolve the local-disk key for a stored profile_picture value,
     * transparently migrating legacy `storage/employees/…` public paths.
     */
    private function localPhotoKey(Employee $employee, string $stored): ?string
    {
        if (str_starts_with($stored, 'employee-photos/')) {
            return $stored;
        }

        $publicKey = preg_replace('#^(/?storage/)#', '', $stored);

        // Already migrated onto the private disk under employees/.
        if (str_starts_with($publicKey, 'employees/') && Storage::disk('local')->exists($publicKey)) {
            return $publicKey;
        }
        if ($publicKey === $stored || ! str_starts_with($publicKey, 'employees/')) {
            return null; // unrecognized layout — never guess a path
        }

        if (! Storage::disk('public')->exists($publicKey)) {
            return null;
        }

        $newKey = 'employee-photos/' . $employee->id . '-' . basename($publicKey);
        Storage::disk('local')->put($newKey, Storage::disk('public')->get($publicKey));
        \App\Support\StorageUsage::creditStored($employee->company_id, 'local', $newKey,
            (int) Storage::disk('local')->size($newKey));
        Storage::disk('public')->delete($publicKey);

        $employee->timestamps = false;
        $employee->forceFill(['profile_picture' => $newKey])->saveQuietly();
        $employee->timestamps = true;

        return $newKey;
    }

    private function deletePhotoFile(string $stored, ?int $companyId = null): void
    {
        $key = str_starts_with($stored, 'employee-photos/')
            ? $stored
            : preg_replace('#^(/?storage/)#', '', $stored);

        \App\Support\StorageUsage::release('local', $key, $companyId);
        Storage::disk('public')->delete($key);
    }

    private function logAudit(string $action, ?Employee $employee, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $employee?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'employee',
            'action' => $action,
            'subject_type' => 'Employee',
            'subject_id' => $employee?->id,
            'subject_name' => $subjectName ?? ($employee?->name ?? null),
            'description' => $this->buildDescription($action, $employee?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $employeeName): string
    {
        $name = $employeeName ?? 'Unknown employee';

        return match ($action) {
            'created' => "Created employee \"{$name}\"",
            'updated' => "Updated employee \"{$name}\"",
            'deleted' => "Deleted employee \"{$name}\"",
            'viewed' => "Viewed employee \"{$name}\"",
            default => "{$action} employee \"{$name}\"",
        };
    }

    public function rules(?Employee $employee = null): array
    {
        $id = $employee?->id;

        return [
            'employee_number' => ['required', 'string', \App\Support\TenantRule::unique('employees', 'employee_number')->ignore($id)],
            'first_name' => ['required', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', \App\Support\TenantRule::unique('employees', 'email')->ignore($id)],
            'phone' => ['nullable', 'string', 'max:255'],
            'gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'date_of_birth' => ['nullable', 'date'],
            'national_id' => ['nullable', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'emergency_contact_name' => ['nullable', 'string', 'max:255'],
            'emergency_contact_phone' => ['nullable', 'string', 'max:255'],
            'department_id' => ['nullable', \App\Support\TenantRule::existsForBranch('departments')],
            'branch_id' => $this->companyHasBranches()
                ? ['required', 'integer', \App\Support\TenantRule::exists('branches')]
                : ['nullable', 'integer', \App\Support\TenantRule::exists('branches')],
            'job_title' => ['required', 'string', 'max:255'],
            'date_of_hire' => ['nullable', 'date'],
            'employment_type' => ['required', Rule::in(['full_time', 'part_time', 'contract', 'intern'])],
            'status' => ['required', Rule::in(['active', 'inactive', 'terminated'])],
            'termination_date' => ['nullable', 'date', 'required_if:status,terminated'],
            'termination_reason' => ['nullable', 'string', 'max:500', 'required_if:status,terminated'],
            'salary_1' => ['required', 'numeric', 'min:0'],
            'currency_1' => ['required', 'string', 'max:5', ...\App\Support\TenantRule::currencyCode($employee?->currency_1)],
            // Secondary salary and its currency are a pair — setting one
            // without the other leaves an unrenderable amount/code.
            'salary_2' => ['nullable', 'numeric', 'min:0', 'required_with:currency_2'],
            'currency_2' => ['nullable', 'string', 'max:5', 'required_with:salary_2', ...\App\Support\TenantRule::currencyCode($employee?->currency_2)],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_account' => ['nullable', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:255'],
            'user_id' => ['nullable', \App\Support\TenantRule::companyUser(),
                \App\Support\TenantRule::unique('employees', 'user_id')->ignore($id)],
            'profile_picture' => ['nullable', 'file'],
        ];
    }

    /**
     * Termination metadata only exists while the status is 'terminated' —
     * reactivating clears it so a stale date/reason can't linger on the row.
     */
    private function normalizeTermination(array &$validated): void
    {
        if (($validated['status'] ?? 'active') !== 'terminated') {
            $validated['termination_date'] = null;
            $validated['termination_reason'] = null;
        }
    }

    /**
     * Employees must carry a branch once the company has any — a NULL
     * branch_id would be invisible to every branch-restricted user.
     */
    private function companyHasBranches(): bool
    {
        $companyId = BranchScope::companyId();

        return $companyId !== null
            && Branch::where('company_id', $companyId)->exists();
    }
}
