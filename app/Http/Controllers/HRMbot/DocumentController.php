<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Concerns\ExportsTable;
use App\Http\Controllers\Concerns\SortsTable;
use App\Http\Controllers\Controller;

use App\Models\HRMbot\Employee;
use App\Models\HRMbot\EmployeeDocument;
use App\Models\HRMbot\DocumentVersion;
use App\Models\HRMbot\DocumentAuditLog;
use App\Models\HRMbot\DocumentType;
use App\Models\HRMbot\AuditLog;
use App\Support\BranchScope;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use App\Support\TableParams;

class DocumentController extends Controller
{
    use ExportsTable, SortsTable;

    public function index(Request $request): JsonResponse|\Symfony\Component\HttpFoundation\Response
    {
        BranchScope::applyContext($request);

        $query = EmployeeDocument::with([
            'employee.department',
            'documentType',
            'currentVersion',
            'reviewer',
        ])
            ->select('employee_documents.*')
            ->leftJoin('employees', 'employees.id', '=', 'employee_documents.employee_id')
            ->leftJoin('document_types', 'document_types.id', '=', 'employee_documents.document_type_id')
            ->leftJoin('document_versions as current_versions', 'current_versions.id', '=', 'employee_documents.current_version_id');

        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $nameExpression = DB::getDriverName() === 'sqlite'
                ? "employees.first_name || ' ' || employees.last_name"
                : "CONCAT(employees.first_name, ' ', employees.last_name)";

            $query->where(function ($q) use ($search, $nameExpression) {
                $q->where('employees.employee_number', 'like', "%{$search}%")
                    ->orWhere('employees.first_name', 'like', "%{$search}%")
                    ->orWhere('employees.last_name', 'like', "%{$search}%")
                    ->orWhereRaw("{$nameExpression} LIKE ?", ["%{$search}%"])
                    ->orWhere('document_types.name', 'like', "%{$search}%")
                    ->orWhere('employee_documents.status', 'like', "%{$search}%");
            });
        }

        if ($request->filled('employee_id')) {
            $query->where('employee_documents.employee_id', $request->integer('employee_id'));
        }

        if ($request->filled('document_type_id')) {
            $query->where('employee_documents.document_type_id', $request->integer('document_type_id'));
        }

        if ($request->filled('status')) {
            $query->where('employee_documents.status', $request->input('status'));
        }

        if ($request->filled('expiry')) {
            $expiry = $request->input('expiry');
            if ($expiry === 'expiring') {
                // Per-type warning window (expiry_warning_days), 30d when unset.
                $query->where('employee_documents.status', 'approved')
                    ->whereNotNull('current_versions.expiry_date')
                    ->whereDate('current_versions.expiry_date', '>=', now()->toDateString())
                    ->whereRaw(self::dayDiffExpr('current_versions.expiry_date') . ' <= COALESCE(document_types.expiry_warning_days, 30)');
            } elseif ($expiry === 'expired') {
                $query->where(function ($q) {
                    $q->where('employee_documents.status', 'expired')
                        ->orWhere(function ($q2) {
                            $q2->where('employee_documents.status', 'approved')
                                ->whereNotNull('current_versions.expiry_date')
                                ->whereDate('current_versions.expiry_date', '<', now()->toDateString());
                        });
                });
            }
        }

        if ($request->filled('department_id')) {
            $query->where('employees.department_id', $request->integer('department_id'));
        }

        $this->applySort($query, $request, [
            'employee' => fn($q, $dir) => $q
                ->orderBy('employees.first_name', $dir)
                ->orderBy('employees.last_name', $dir),
            'document_type' => 'document_types.name',
            'status' => 'employee_documents.status',
            'expiry' => 'current_versions.expiry_date',
            'version' => 'current_versions.version_number',
            'submitted' => 'employee_documents.created_at',
        ], 'employee_documents.id', 'desc');

        if ($response = $this->maybeExport($request, $query, $this->exportColumns(), 'employee-documents', 'Employee Documents')) {
            return $response;
        }

        $perPage = TableParams::perPage($request, 25);
        $paginator = $query->paginate($perPage);

        // Compute expiry status for the current page only.
        $paginator->getCollection()->each(function ($doc) {
            $version = $doc->currentVersion;
            if ($version && $version->expiry_date) {
                $daysLeft = now()->startOfDay()->diffInDays($version->expiry_date, false);
                $warningDays = (int) ($doc->documentType?->expiry_warning_days ?? 30);
                $doc->days_until_expiry = $daysLeft;
                if ($daysLeft < 0 && $doc->status === 'approved') {
                    $doc->expiry_status = 'expired';
                } elseif ($daysLeft <= $warningDays && $doc->status === 'approved') {
                    $doc->expiry_status = 'expiring_soon';
                } elseif ($daysLeft <= $warningDays * 2 && $doc->status === 'approved') {
                    $doc->expiry_status = 'expiring';
                } else {
                    $doc->expiry_status = 'valid';
                }
            } else {
                $doc->days_until_expiry = null;
                $doc->expiry_status = null;
            }
        });

        return response()->json($paginator);
    }

    private function exportColumns(): array
    {
        return [
            ['name' => 'employee', 'label' => __('Employee'), 'value' => fn($row) => $row->employee ? trim($row->employee->first_name . ' ' . $row->employee->last_name) : null],
            ['name' => 'employee_number', 'label' => __('Employee #'), 'value' => fn($row) => $row->employee?->employee_number],
            ['name' => 'department', 'label' => __('Department'), 'value' => fn($row) => $row->employee?->department?->name],
            ['name' => 'document_type', 'label' => __('Document Type'), 'value' => fn($row) => $row->documentType?->name],
            ['name' => 'status', 'label' => __('Status'), 'value' => fn($row) => $row->status],
            ['name' => 'expiry', 'label' => __('Expiry'), 'value' => fn($row) => $row->currentVersion?->expiry_date],
            ['name' => 'version', 'label' => __('Version'), 'value' => fn($row) => $row->currentVersion?->version_number],
            ['name' => 'submitted', 'label' => __('Submitted'), 'value' => fn($row) => $row->created_at],
        ];
    }

    /** Portable "days from today to <column>" — DATEDIFF has no sqlite equivalent. */
    private static function dayDiffExpr(string $column): string
    {
        return \Illuminate\Support\Facades\DB::getDriverName() === 'sqlite'
            ? "CAST(julianday({$column}) - julianday('now', 'localtime') AS INTEGER)"
            : "DATEDIFF({$column}, CURDATE())";
    }

    public function dashboard(): JsonResponse
    {
        $baseQuery = EmployeeDocument::query();

        $counts = [
            'total' => (clone $baseQuery)->count(),
            'pending_review' => (clone $baseQuery)->where('status', 'pending_review')->count(),
            'approved' => (clone $baseQuery)->where('status', 'approved')->count(),
            'rejected' => (clone $baseQuery)->where('status', 'rejected')->count(),
            'changes_requested' => (clone $baseQuery)->where('status', 'changes_requested')->count(),
            'expired' => (clone $baseQuery)->where('status', 'expired')->count(),
        ];

        // Expiring soon — approved docs inside their type's warning window
        // (expiry_warning_days, 30d when unset).
        $expiringSoon = EmployeeDocument::where('employee_documents.status', 'approved')
            ->join('document_types', 'document_types.id', '=', 'employee_documents.document_type_id')
            ->join('document_versions as cv', 'cv.id', '=', 'employee_documents.current_version_id')
            ->whereNotNull('cv.expiry_date')
            ->whereRaw(self::dayDiffExpr('cv.expiry_date') . ' BETWEEN 0 AND COALESCE(document_types.expiry_warning_days, 30)')
            ->count();

        $expiring60 = EmployeeDocument::where('employee_documents.status', 'approved')
            ->join('document_types', 'document_types.id', '=', 'employee_documents.document_type_id')
            ->join('document_versions as cv', 'cv.id', '=', 'employee_documents.current_version_id')
            ->whereNotNull('cv.expiry_date')
            ->whereRaw(self::dayDiffExpr('cv.expiry_date') . ' BETWEEN COALESCE(document_types.expiry_warning_days, 30) + 1 AND COALESCE(document_types.expiry_warning_days, 30) + 30')
            ->count();

        // Missing required documents — per applicable (employee, type) pair.
        // applicability: NULL = all employment types, [] = none (matches the portal compliance summary).
        $requiredTypes = DocumentType::where('is_required', true)->where('is_active', true)->get();
        $totalEmployees = Employee::count();
        $employeesByType = Employee::selectRaw('employment_type, count(*) as cnt')
            ->groupBy('employment_type')
            ->pluck('cnt', 'employment_type');

        $approvedPairs = EmployeeDocument::where('employee_documents.status', 'approved')
            ->whereIn('employee_documents.document_type_id', $requiredTypes->pluck('id')->all())
            ->join('employees', 'employees.id', '=', 'employee_documents.employee_id')
            ->select('employee_documents.document_type_id', 'employee_documents.employee_id', 'employees.employment_type')
            ->distinct()
            ->get();

        $missing = 0;
        foreach ($requiredTypes as $type) {
            $applicable = $type->applicable_employment_types === null
                ? $totalEmployees
                : collect($type->applicable_employment_types)->sum(fn ($t) => (int) $employeesByType->get($t, 0));

            if ($applicable === 0) {
                continue;
            }

            $approved = $approvedPairs
                ->where('document_type_id', $type->id)
                ->filter(fn ($row) => $type->applicable_employment_types === null
                    || in_array($row->employment_type, $type->applicable_employment_types, true))
                ->pluck('employee_id')
                ->unique()
                ->count();

            $missing += max(0, $applicable - $approved);
        }

        return response()->json([
            'data' => array_merge($counts, [
                'expiring_soon' => $expiringSoon,
                'expiring_60' => $expiring60,
                'missing_required' => $missing,
            ]),
        ]);
    }

    public function show($id): JsonResponse
    {
        $doc = EmployeeDocument::with([
            'employee.department',
            'documentType',
            'currentVersion',
            'reviewer',
            'versions.uploadedBy',
            'versions.approvedBy',
            'auditLogs.user',
        ])->findOrFail($id);

        // Compute expiry status
        $version = $doc->currentVersion;
        if ($version && $version->expiry_date) {
            $doc->days_until_expiry = now()->startOfDay()->diffInDays($version->expiry_date, false);
        }

        DocumentAuditLog::create([
            'company_id' => $doc->company_id,
            'employee_document_id' => $doc->id,
            'document_version_id' => $version?->id,
            'user_id' => Auth::id(),
            'action' => 'viewed',
            'ip_address' => request()->ip(),
        ]);

        return response()->json(['data' => $doc]);
    }

    public function approve(Request $request, $id): JsonResponse
    {
        $doc = EmployeeDocument::findOrFail($id);

        if (!in_array($doc->status, ['pending_review', 'changes_requested'])) {
            return response()->json([
                'message' => __('Only pending or changes-requested documents can be approved.'),
            ], 403);
        }

        $pendingVersion = $doc->versions()->where('status', 'pending_review')->latest()->first();
        if (!$pendingVersion) {
            return response()->json(['message' => __('No pending version to approve.')], 404);
        }

        // Maker-checker: the reviewer must not be the uploader.
        if ($pendingVersion->uploaded_by && (int) $pendingVersion->uploaded_by === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot approve a document you uploaded yourself.'),
            ], 422);
        }

        DB::transaction(function () use ($doc, $request, $pendingVersion) {
            $oldStatus = $doc->status;

            // Supersede previous approved version
            $previousApproved = $doc->versions()->where('status', 'approved')->where('id', '!=', $pendingVersion->id)->first();
            if ($previousApproved) {
                $previousApproved->update(['status' => 'superseded']);
                DocumentAuditLog::create([
                    'company_id' => $doc->company_id,
                    'employee_document_id' => $doc->id,
                    'document_version_id' => $previousApproved->id,
                    'user_id' => Auth::id(),
                    'action' => 'superseded',
                    'old_status' => 'approved',
                    'new_status' => 'superseded',
                    'ip_address' => $request->ip(),
                ]);
            }

            $pendingVersion->update([
                'status' => 'approved',
                'approved_by' => Auth::id(),
                'approved_at' => now(),
                'rejection_reason' => null,
            ]);

            $doc->update([
                'status' => 'approved',
                'current_version_id' => $pendingVersion->id,
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'rejection_reason' => null,
                'changes_requested_reason' => null,
            ]);

            DocumentAuditLog::create([
                'company_id' => $doc->company_id,
                'employee_document_id' => $doc->id,
                'document_version_id' => $pendingVersion->id,
                'user_id' => Auth::id(),
                'action' => 'approved',
                'old_status' => $oldStatus,
                'new_status' => 'approved',
                'ip_address' => $request->ip(),
            ]);

            $this->logAudit('approved', $doc, ['status' => $oldStatus], ['status' => 'approved']);
        });

        $doc->load('documentType');
        $doc->employee?->user?->notify(new \App\Notifications\DocumentReviewedNotification($doc, 'approved'));

        $doc->load(['employee.department', 'documentType', 'currentVersion', 'reviewer', 'versions', 'auditLogs.user']);

        return response()->json([
            'message' => __('Document approved successfully'),
            'data' => $doc,
        ]);
    }

    public function reject(Request $request, $id): JsonResponse
    {
        $doc = EmployeeDocument::findOrFail($id);

        if (!in_array($doc->status, ['pending_review', 'changes_requested'])) {
            return response()->json([
                'message' => __('Only pending or changes-requested documents can be rejected.'),
            ], 403);
        }

        $uploader = $doc->versions()->where('status', 'pending_review')->latest()->value('uploaded_by');
        if ($uploader && (int) $uploader === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot reject a document you uploaded yourself.'),
            ], 422);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($doc, $request, $validated) {
            $oldStatus = $doc->status;
            $pendingVersion = $doc->versions()->where('status', 'pending_review')->latest()->first();
            if ($pendingVersion) {
                $pendingVersion->update([
                    'status' => 'rejected',
                    'rejection_reason' => $validated['reason'],
                ]);
            }

            $doc->update([
                'status' => 'rejected',
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'rejection_reason' => $validated['reason'],
            ]);

            DocumentAuditLog::create([
                'company_id' => $doc->company_id,
                'employee_document_id' => $doc->id,
                'document_version_id' => $pendingVersion?->id,
                'user_id' => Auth::id(),
                'action' => 'rejected',
                'old_status' => $oldStatus,
                'new_status' => 'rejected',
                'reason' => $validated['reason'],
                'ip_address' => $request->ip(),
            ]);

            $this->logAudit('rejected', $doc, ['status' => $oldStatus], ['status' => 'rejected'], null, "Rejected document: {$validated['reason']}");
        });

        $doc->load('documentType');
        $doc->employee?->user?->notify(new \App\Notifications\DocumentReviewedNotification($doc, 'rejected', $validated['reason']));

        $doc->load(['employee.department', 'documentType', 'currentVersion', 'reviewer', 'versions', 'auditLogs.user']);

        return response()->json([
            'message' => __('Document rejected'),
            'data' => $doc,
        ]);
    }

    public function requestChanges(Request $request, $id): JsonResponse
    {
        $doc = EmployeeDocument::findOrFail($id);

        if (!in_array($doc->status, ['pending_review', 'rejected'])) {
            return response()->json([
                'message' => __('Only pending or rejected documents can have changes requested.'),
            ], 403);
        }

        // Maker-checker: the reviewer must not be the uploader.
        $uploader = $doc->versions()->where('status', 'pending_review')->latest()->value('uploaded_by');
        if ($uploader && (int) $uploader === (int) Auth::id()) {
            return response()->json([
                'message' => __('You cannot request changes on a document you uploaded yourself.'),
            ], 422);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($doc, $request, $validated) {
            $oldStatus = $doc->status;

            $doc->update([
                'status' => 'changes_requested',
                'reviewed_by' => Auth::id(),
                'reviewed_at' => now(),
                'changes_requested_reason' => $validated['reason'],
            ]);

            DocumentAuditLog::create([
                'company_id' => $doc->company_id,
                'employee_document_id' => $doc->id,
                'user_id' => Auth::id(),
                'action' => 'requested_changes',
                'old_status' => $oldStatus,
                'new_status' => 'changes_requested',
                'reason' => $validated['reason'],
                'ip_address' => $request->ip(),
            ]);

            $this->logAudit('updated', $doc, ['status' => $oldStatus], ['status' => 'changes_requested'], null, "Requested changes on document: {$validated['reason']}");
        });

        $doc->load('documentType');
        $doc->employee?->user?->notify(new \App\Notifications\DocumentReviewedNotification($doc, 'changes_requested', $validated['reason']));

        $doc->load(['employee.department', 'documentType', 'currentVersion', 'reviewer', 'versions', 'auditLogs.user']);

        return response()->json([
            'message' => __('Changes requested successfully'),
            'data' => $doc,
        ]);
    }

    public function archive(Request $request, $id): JsonResponse
    {
        $doc = EmployeeDocument::findOrFail($id);

        DB::transaction(function () use ($doc, $request) {
            $oldStatus = $doc->status;
            $doc->update(['status' => 'archived']);

            DocumentAuditLog::create([
                'company_id' => $doc->company_id,
                'employee_document_id' => $doc->id,
                'user_id' => Auth::id(),
                'action' => 'archived',
                'old_status' => $oldStatus,
                'new_status' => 'archived',
                'ip_address' => $request->ip(),
            ]);

            $this->logAudit('updated', $doc, ['status' => $oldStatus], ['status' => 'archived'], null, 'Archived document');
        });

        return response()->json(['message' => __('Document archived')]);
    }

    public function destroy(Request $request, $id): JsonResponse
    {
        $doc = EmployeeDocument::findOrFail($id);

        if (!in_array($doc->status, ['pending_review', 'rejected', 'changes_requested', 'withdrawn', 'archived'])) {
            return response()->json([
                'message' => __('Only pending, rejected, changes-requested, withdrawn, or archived documents can be deleted.'),
            ], 403);
        }

        // Files go only after the row delete commits — deleting them
        // first leaves a rolled-back row pointing at missing files.
        $keys = $doc->versions->filter(fn ($v) => $v->fileExists())->pluck('storage_key')->all();

        DB::transaction(function () use ($doc, $request, $keys) {
            DocumentAuditLog::create([
                'company_id' => $doc->company_id,
                'user_id' => Auth::id(),
                'action' => 'deleted',
                'old_status' => $doc->status,
                'ip_address' => $request->ip(),
            ]);

            $docName = $doc->documentType?->name ?? 'Unknown document';

            $this->logAudit('deleted', null, ['status' => $doc->status], null, $docName);

            $doc->delete();

            DB::afterCommit(function () use ($keys, $doc) {
                foreach ($keys as $key) {
                    \App\Support\StorageUsage::release('local', $key, $doc->company_id);
                }
            });
        });

        return response()->json(['message' => __('Document deleted successfully')]);
    }

    public function download(Request $request, $versionId): StreamedResponse
    {
        $version = DocumentVersion::with('employeeDocument')->findOrFail($versionId);

        if (!$version->fileExists()) {
            abort(404, __('File not found.'));
        }

        DocumentAuditLog::create([
            'company_id' => $version->company_id,
            'employee_document_id' => $version->employee_document_id,
            'document_version_id' => $version->id,
            'user_id' => Auth::id(),
            'action' => 'downloaded',
            'ip_address' => $request->ip(),
        ]);

        return Storage::disk('local')->download($version->storage_key, $version->original_filename, [
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function stream(Request $request, $versionId): StreamedResponse
    {
        $version = DocumentVersion::with('employeeDocument')->findOrFail($versionId);

        if (!$version->fileExists()) {
            abort(404, __('File not found.'));
        }

        return Storage::disk('local')->response($version->storage_key, $version->original_filename, [
            'Content-Type' => $version->mime_type,
            'X-Content-Type-Options' => 'nosniff',
            // CSP sandbox — inline preview stays usable, but any script
            // context inside the served bytes is dead (same posture as
            // MySubscriptionController::streamProof).
            'Content-Security-Policy' => 'sandbox',
            'Content-Disposition' => 'inline; filename="' . $version->original_filename . '"',
            'Cache-Control' => 'private, no-cache, no-store, must-revalidate',
        ]);
    }

    private function logAudit(string $action, ?EmployeeDocument $doc, ?array $oldValues = null, ?array $newValues = null, ?string $subjectName = null, ?string $customDescription = null): void
    {
        $user = Auth::user();

        AuditLog::create([
            'company_id' => $doc?->company_id ?? session('current_company_id'),
            'user_id' => $user?->id,
            'module' => 'document',
            'action' => $action,
            'subject_type' => 'EmployeeDocument',
            'subject_id' => $doc?->id,
            'subject_name' => $subjectName ?? ($doc?->documentType?->name ?? null),
            'description' => $customDescription ?? $this->buildDescription($action, $doc?->documentType?->name ?? $subjectName),
            'old_values' => $oldValues,
            'new_values' => $newValues,
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }

    private function buildDescription(string $action, ?string $docName): string
    {
        $name = $docName ?? 'Unknown document';

        return match ($action) {
            'approved' => "Approved document \"{$name}\"",
            'rejected' => "Rejected document \"{$name}\"",
            'updated' => "Updated document \"{$name}\"",
            'deleted' => "Deleted document \"{$name}\"",
            'viewed' => "Viewed document \"{$name}\"",
            default => "{$action} document \"{$name}\"",
        };
    }
}
