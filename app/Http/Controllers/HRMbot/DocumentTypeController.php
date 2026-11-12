<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;

use App\Models\HRMbot\DocumentType;
use App\Support\BranchScope;
use App\Models\HRMbot\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use App\Support\TableParams;

class DocumentTypeController extends Controller
{
    use SortsTable, ExportsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);
        $query = DocumentType::query()->withCount('employeeDocuments as documents_count');

        if ($request->filled('search')) {
            $search = trim((string) $request->search);
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        if ($request->has('category')) {
            $query->where('category', $request->category);
        }

        $this->applySort($query, $request, [
            'name' => 'name',
            'category' => 'category',
            'is_required' => 'is_required',
            'requires_expiry' => 'requires_expiry',
            'is_active' => 'is_active',
            'created_at' => 'created_at',
        ], 'category');

        if ($response = $this->exportTable($request, clone $query, 'document_types', [
            ['key' => 'name', 'label' => 'Name', 'accessor' => fn ($row) => $row->name],
            ['key' => 'category', 'label' => 'Category', 'accessor' => fn ($row) => $row->category],
            ['key' => 'is_required', 'label' => 'Required', 'accessor' => fn ($row) => $row->is_required ? 'Yes' : 'No'],
            ['key' => 'requires_expiry', 'label' => 'Expiry', 'accessor' => fn ($row) => $row->requires_expiry ? 'Yes' : 'No'],
            ['key' => 'is_active', 'label' => 'Status', 'accessor' => fn ($row) => $row->is_active ? 'Active' : 'Inactive'],
        ])) {
            return $response;
        }

        return response()->json($query->paginate(TableParams::perPage($request, 25)));
    }

    public function store(Request $request): JsonResponse
    {
        // Document types drive the company-wide portal checklist —
        // restricted holders read but never mutate them.
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in([
                'identity', 'employment', 'education', 'tax', 'payroll',
                'compliance', 'medical', 'performance', 'disciplinary', 'training', 'other',
            ])],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_required' => ['nullable', 'boolean'],
            'applicable_employment_types' => ['nullable', 'array', 'max:20'],
            'applicable_employment_types.*' => ['string', Rule::in(['full_time', 'part_time', 'contract', 'intern'])],
            'allowed_extensions' => ['nullable', 'array', 'max:20'],
            'allowed_extensions.*' => ['string', 'max:10'],
            'max_file_size_kb' => ['nullable', 'integer', 'min:1'],
            'requires_expiry' => ['nullable', 'boolean'],
            'expiry_warning_days' => ['nullable', 'integer', 'min:1'],
            'requires_approval' => ['nullable', 'boolean'],
            'allow_replacement' => ['nullable', 'boolean'],
            'allow_multiple' => ['nullable', 'boolean'],
            'retention_years' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $type = DB::transaction(function () use ($validated) {
            $type = DocumentType::create(array_merge($validated, ['branch_id' => null]));

            $this->logAudit('created', $type, null, $type->getAttributes());

            return $type;
        });

        return response()->json([
            'message' => 'Document type created successfully',
            'data' => $type,
        ], 201);
    }

    public function show(DocumentType $documentType): JsonResponse
    {
        $this->logAudit('viewed', $documentType);

        return response()->json(['data' => $documentType]);
    }

    public function update(Request $request, DocumentType $documentType): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'category' => ['required', Rule::in([
                'identity', 'employment', 'education', 'tax', 'payroll',
                'compliance', 'medical', 'performance', 'disciplinary', 'training', 'other',
            ])],
            'description' => ['nullable', 'string', 'max:2000'],
            'is_required' => ['nullable', 'boolean'],
            'applicable_employment_types' => ['nullable', 'array', 'max:20'],
            'applicable_employment_types.*' => ['string', Rule::in(['full_time', 'part_time', 'contract', 'intern'])],
            'allowed_extensions' => ['nullable', 'array', 'max:20'],
            'allowed_extensions.*' => ['string', 'max:10'],
            'max_file_size_kb' => ['nullable', 'integer', 'min:1'],
            'requires_expiry' => ['nullable', 'boolean'],
            'expiry_warning_days' => ['nullable', 'integer', 'min:1'],
            'requires_approval' => ['nullable', 'boolean'],
            'allow_replacement' => ['nullable', 'boolean'],
            'allow_multiple' => ['nullable', 'boolean'],
            'retention_years' => ['nullable', 'integer', 'min:1'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        DB::transaction(function () use ($documentType, $validated) {
            $oldValues = $documentType->getAttributes();

            $documentType->update($validated);

            $this->logAudit('updated', $documentType, $oldValues, $documentType->fresh()->getAttributes());
        });

        return response()->json([
            'message' => 'Document type updated successfully',
            'data' => $documentType->fresh(),
        ]);
    }

    public function destroy(DocumentType $documentType): JsonResponse
    {
        BranchScope::assertCanViewCompanyLevel();

        $documentCount = $documentType->employeeDocuments()->count();

        if ($documentCount > 0) {
            return response()->json([
                'message' => "Cannot delete — {$documentCount} document(s) are filed under this type, and deleting it would destroy them along with their versions and files. Deactivate the type instead (it leaves the portal lists but keeps history intact).",
            ], 422);
        }

        DB::transaction(function () use ($documentType) {
            $oldValues = $documentType->getAttributes();
            $typeName = $documentType->name;

            $documentType->delete();

            $this->logAudit('deleted', null, $oldValues, null, $typeName);
        });

        return response()->json(['message' => 'Document type deleted successfully']);
    }

    private function logAudit(string $action, ?DocumentType $documentType, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $documentType?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'document_type',
            'action' => $action,
            'subject_type' => 'DocumentType',
            'subject_id' => $documentType?->id,
            'subject_name' => $subjectName ?? ($documentType?->name ?? null),
            'description' => $this->buildDescription($action, $documentType?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $typeName): string
    {
        $name = $typeName ?? 'Unknown document type';

        return match ($action) {
            'created' => "Created document type \"{$name}\"",
            'updated' => "Updated document type \"{$name}\"",
            'deleted' => "Deleted document type \"{$name}\"",
            'viewed' => "Viewed document type \"{$name}\"",
            default => "{$action} document type \"{$name}\"",
        };
    }
}
