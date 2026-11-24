<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;

use App\Models\HRMbot\EmployeeDocument;
use App\Models\HRMbot\DocumentVersion;
use App\Models\HRMbot\DocumentType;
use App\Models\HRMbot\DocumentAuditLog;
use App\Models\HRMbot\Employee;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeDocumentController extends Controller
{
    private function getEmployee(): ?Employee
    {
        $employee = Employee::withoutGlobalScope('branch')->where('user_id', Auth::id())->first();

        // Inactive (terminated) employees lose ALL portal access even while
        // their user account stays active.
        if ($employee && $employee->status !== 'active') {
            abort(403, __('Your employee account is inactive.'));
        }

        return $employee;
    }

    public function index(Request $request): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $base = EmployeeDocument::withoutGlobalScope('branch')->where('employee_id', $employee->id);

        $documents = (clone $base)
            ->with(['documentType', 'currentVersion', 'reviewer:id,name', 'versions'])
            ->orderBy('id', 'desc')
            ->paginate(min(max((int) $request->input('per_page', 50), 1), 200));

        // Compute expiry info
        $documents->getCollection()->each(function ($doc) {
            $version = $doc->currentVersion;
            if ($version && $version->expiry_date) {
                $doc->days_until_expiry = now()->startOfDay()->diffInDays($version->expiry_date, false);
            }
        });

        // Compliance summary is over the WHOLE set, not the page — light
        // second query carrying only the columns the math needs.
        $allDocs = (clone $base)
            ->with(['currentVersion:id,employee_document_id,expiry_date', 'documentType:id,expiry_warning_days'])
            ->get(['id', 'employee_id', 'document_type_id', 'status', 'current_version_id']);

        $requiredTypes = DocumentType::where('is_required', true)
            ->where('is_active', true)
            ->where(function ($q) use ($employee) {
                // LIKE on the JSON text is the portable equivalent of
                // JSON_CONTAINS for a flat string array (sqlite has no
                // JSON_CONTAINS; production runs MySQL).
                $q->whereNull('applicable_employment_types')
                  ->orWhere('applicable_employment_types', 'like', '%"' . $employee->employment_type . '"%');
            })
            ->get();

        $allDocs->each(function ($doc) {
            $version = $doc->currentVersion;
            $doc->days_until_expiry = ($version && $version->expiry_date)
                ? now()->startOfDay()->diffInDays($version->expiry_date, false)
                : null;
        });

        $approvedTypeIds = $allDocs->where('status', 'approved')->pluck('document_type_id')->toArray();

        $summary = [
            'approved' => $allDocs->where('status', 'approved')->count(),
            'pending_review' => $allDocs->where('status', 'pending_review')->count(),
            'rejected' => $allDocs->where('status', 'rejected')->count(),
            'changes_requested' => $allDocs->where('status', 'changes_requested')->count(),
            'expiring_soon' => $allDocs->filter(fn ($d) => $d->days_until_expiry !== null && $d->days_until_expiry >= 0 && $d->days_until_expiry <= (int) ($d->documentType?->expiry_warning_days ?? 30))->count(),
            'expired' => $allDocs->filter(fn ($d) => $d->days_until_expiry !== null && $d->days_until_expiry < 0)->count(),
            'missing' => $requiredTypes->whereNotIn('id', $approvedTypeIds)->count(),
            'total_required' => $requiredTypes->count(),
        ];

        return response()->json([
            // Items stay under data so res.data.data remains the document
            // array; paging meta rides alongside.
            'data' => $documents->items(),
            'pagination' => [
                'current_page' => $documents->currentPage(),
                'last_page' => $documents->lastPage(),
                'total' => $documents->total(),
            ],
            'summary' => $summary,
            'required_types' => $requiredTypes,
        ]);
    }

    public function requiredDocuments(): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $types = DocumentType::where('is_active', true)
            ->where(function ($q) use ($employee) {
                $q->whereNull('applicable_employment_types')
                  ->orWhere('applicable_employment_types', 'like', '%"' . $employee->employment_type . '"%');
            })
            ->orderBy('is_required', 'desc')
            ->orderBy('name')
            ->get();

        $documents = EmployeeDocument::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->with(['currentVersion'])
            ->get()
            ->keyBy('document_type_id');

        $result = $types->map(function ($type) use ($documents) {
            $doc = $documents->get($type->id);
            return [
                'type' => $type,
                'document' => $doc,
                'status' => $doc?->status,
                'has_document' => (bool) $doc,
                'days_until_expiry' => $doc?->currentVersion?->expiry_date
                    ? now()->startOfDay()->diffInDays($doc->currentVersion->expiry_date, false)
                    : null,
            ];
        });

        return response()->json(['data' => $result]);
    }

    public function show($id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $doc = EmployeeDocument::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->where('id', $id)
            ->with(['documentType', 'currentVersion', 'reviewer:id,name', 'versions.uploadedBy:id,name', 'versions.approvedBy:id,name', 'auditLogs.user:id,name'])
            ->first();

        if (!$doc) {
            return response()->json(['message' => __('Document not found.')], 404);
        }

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
            'ip_address' => $request->ip(),
        ]);

        return response()->json(['data' => $doc]);
    }

    public function store(Request $request, ?EmployeeDocument $replaceTarget = null): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $validated = $request->validate([
            'document_type_id' => ['required', \App\Support\TenantRule::existsForBranch('document_types')],
            'file' => ['required', 'file'],
            'document_number' => ['nullable', 'string', 'max:255'],
            'issue_date' => ['nullable', 'date'],
            'expiry_date' => ['nullable', 'date'],
            // JSON string from the form — must decode to an object/array,
            // never a bare scalar.
            'metadata' => ['nullable', 'json', 'max:65535'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // Why the file is being replaced — required when the record is
            // already approved (amendment trail).
            'reason' => ['nullable', 'string', 'max:2000'],
        ]);

        if (isset($validated['metadata']) && !is_array(json_decode($validated['metadata'], true))) {
            return response()->json(['message' => __('metadata must be a JSON object or array.')], 422);
        }

        $type = DocumentType::findOrFail($validated['document_type_id']);
        $file = $request->file('file');

        // Validate file type
        $extension = strtolower($file->getClientOriginalExtension());
        $allowedExtensions = $type->allowed_extensions ?? ['pdf', 'jpg', 'jpeg', 'png', 'docx'];
        if (!in_array($extension, $allowedExtensions)) {
            return response()->json([
                'message' => __('File type not allowed. Accepted: ') . implode(', ', $allowedExtensions),
            ], 422);
        }

        // Verify actual mime — client-supplied extensions are spoofable
        $mime = strtolower((string) $file->getMimeType());
        $dangerousMimes = [
            'text/html', 'application/xhtml+xml', 'image/svg+xml',
            'text/javascript', 'application/javascript', 'application/x-javascript',
            'application/x-httpd-php', 'text/x-php', 'application/x-sh', 'application/x-msdownload',
        ];
        $extensionMimes = [
            'pdf' => ['application/pdf'],
            'jpg' => ['image/jpeg'], 'jpeg' => ['image/jpeg'], 'png' => ['image/png'],
            'gif' => ['image/gif'], 'webp' => ['image/webp'],
            'doc' => ['application/msword'],
            'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'xls' => ['application/vnd.ms-excel'],
            'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'ppt' => ['application/vnd.ms-powerpoint'],
            'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation'],
            'txt' => ['text/plain'], 'csv' => ['text/plain', 'text/csv', 'application/csv', 'application/vnd.ms-excel'],
        ];

        if (in_array($mime, $dangerousMimes, true)) {
            return response()->json(['message' => __('This file type is not allowed for security reasons.')], 422);
        }
        if (isset($extensionMimes[$extension]) && !in_array($mime, $extensionMimes[$extension], true)) {
            return response()->json(['message' => __('File content does not match its extension.')], 422);
        }

        // Validate file size
        $fileSizeKb = (int) ceil($file->getSize() / 1024);
        if ($fileSizeKb > $type->max_file_size_kb) {
            return response()->json([
                'message' => __('File too large. Maximum: ') . $type->max_file_size_kb . ' KB',
            ], 422);
        }

        // Check if expiry is required but not provided
        if ($type->requires_expiry && empty($validated['expiry_date'])) {
            return response()->json([
                'message' => __('Expiration date is required for this document type.'),
            ], 422);
        }

        $fileHash = hash_file('sha256', $file->getRealPath());

        // Duplicate detection
        $existing = DocumentVersion::withoutGlobalScope('branch')->where('file_hash', $fileHash)
            ->whereHas('employeeDocument', function ($q) use ($employee, $type) {
                $q->withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('document_type_id', $type->id);
            })
            ->first();
        if ($existing) {
            return response()->json([
                'message' => __('This exact file has already been uploaded for this document type.'),
            ], 422);
        }

        // An explicit replace target (POST /{id}/replace) always versions
        // THAT document — even when the type allows multiple documents.
        // Otherwise allow_multiple=false types append a version to the
        // employee's single existing document of the type.
        $existingDoc = $replaceTarget ?? EmployeeDocument::withoutGlobalScope('branch')->where('employee_id', $employee->id)
            ->where('document_type_id', $type->id)
            ->first();

        if ($existingDoc && ($replaceTarget !== null || !$type->allow_multiple)) {
            // Replacing an approved (verified) record needs an amendment
            // reason — it lands on the 'replaced' audit row.
            if ($existingDoc->status === 'approved' && empty($validated['reason'])) {
                return response()->json([
                    'message' => __('A reason is required to replace a verified document.'),
                ], 422);
            }

            // This is a replacement — create new version
            $versionNumber = ($existingDoc->versions()->max('version_number') ?? 0) + 1;
            $storageKey = 'documents/' . $employee->company_id . '/' . $employee->id . '/' . Str::uuid() . '.' . $extension;
            $file->storeAs(dirname($storageKey), basename($storageKey), 'local');

            try {
                DB::transaction(function () use ($employee, $existingDoc, $file, $fileHash, $storageKey, $versionNumber, $validated, $request) {
                    $version = DocumentVersion::create([
                        'company_id' => $employee->company_id,
                        'branch_id' => $employee->branch_id,
                        'employee_document_id' => $existingDoc->id,
                        'version_number' => $versionNumber,
                        'original_filename' => $file->getClientOriginalName(),
                        'storage_key' => $storageKey,
                        'mime_type' => $file->getMimeType(),
                        'file_size' => $file->getSize(),
                        'file_hash' => $fileHash,
                        'document_number' => $validated['document_number'] ?? null,
                        'issue_date' => $validated['issue_date'] ?? null,
                        'expiry_date' => $validated['expiry_date'] ?? null,
                        'metadata' => isset($validated['metadata']) ? json_decode($validated['metadata'], true) : null,
                        'uploaded_by' => Auth::id(),
                        'status' => 'pending_review',
                        'notes' => $validated['notes'] ?? null,
                    ]);

                    $oldStatus = $existingDoc->status;
                    $existingDoc->update([
                        'status' => 'pending_review',
                        'rejection_reason' => null,
                        'changes_requested_reason' => null,
                        'reviewed_by' => null,
                        'reviewed_at' => null,
                    ]);

                    DocumentAuditLog::create([
                        'company_id' => $employee->company_id,
                        'branch_id' => $employee->branch_id,
                        'employee_document_id' => $existingDoc->id,
                        'document_version_id' => $version->id,
                        'user_id' => Auth::id(),
                        'action' => 'replaced',
                        'old_status' => $oldStatus,
                        'new_status' => 'pending_review',
                        'reason' => $validated['reason'] ?? null,
                        'ip_address' => $request->ip(),
                    ]);
                });
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($storageKey);
                throw $e;
            }

            $existingDoc->load(['documentType', 'currentVersion', 'versions', 'auditLogs.user']);

            return response()->json([
                'message' => __('New version uploaded successfully. Awaiting HR review.'),
                'data' => $existingDoc,
            ], 201);
        }

        // New document
        $versionNumber = 1;
        $storageKey = 'documents/' . $employee->company_id . '/' . $employee->id . '/' . Str::uuid() . '.' . $extension;
        $file->storeAs(dirname($storageKey), basename($storageKey), 'local');

        try {
            $doc = DB::transaction(function () use ($employee, $type, $file, $fileHash, $storageKey, $versionNumber, $validated, $request) {
                $doc = EmployeeDocument::create([
                    'company_id' => $employee->company_id,
                    'employee_id' => $employee->id,
                    'document_type_id' => $type->id,
                    'status' => $type->requires_approval ? 'pending_review' : 'approved',
                ]);

                $version = DocumentVersion::create([
                    'company_id' => $employee->company_id,
                    'branch_id' => $employee->branch_id,
                    'employee_document_id' => $doc->id,
                    'version_number' => $versionNumber,
                    'original_filename' => $file->getClientOriginalName(),
                    'storage_key' => $storageKey,
                    'mime_type' => $file->getMimeType(),
                    'file_size' => $file->getSize(),
                    'file_hash' => $fileHash,
                    'document_number' => $validated['document_number'] ?? null,
                    'issue_date' => $validated['issue_date'] ?? null,
                    'expiry_date' => $validated['expiry_date'] ?? null,
                    'metadata' => $validated['metadata'] ? json_decode($validated['metadata'], true) : null,
                    'uploaded_by' => Auth::id(),
                    'status' => $type->requires_approval ? 'pending_review' : 'approved',
                    'approved_by' => $type->requires_approval ? null : Auth::id(),
                    'approved_at' => $type->requires_approval ? null : now(),
                    'notes' => $validated['notes'] ?? null,
                ]);

                if (!$type->requires_approval) {
                    $doc->update(['current_version_id' => $version->id]);
                }

                DocumentAuditLog::create([
                    'company_id' => $employee->company_id,
                    'branch_id' => $employee->branch_id,
                    'employee_document_id' => $doc->id,
                    'document_version_id' => $version->id,
                    'user_id' => Auth::id(),
                    'action' => 'uploaded',
                    'new_status' => $doc->status,
                    'ip_address' => $request->ip(),
                ]);

                return $doc;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($storageKey);
            throw $e;
        }

        $doc->load(['documentType', 'currentVersion', 'versions', 'auditLogs.user']);

        return response()->json([
            'message' => __('Document uploaded successfully') . ($type->requires_approval ? '. Awaiting HR review.' : ' and approved.'),
            'data' => $doc,
        ], 201);
    }

    public function replace(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $doc = EmployeeDocument::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$doc) {
            return response()->json(['message' => __('Document not found.')], 404);
        }

        if (!$doc->documentType->allow_replacement) {
            return response()->json(['message' => __('Replacement is not allowed for this document type.')], 403);
        }

        // Re-use store's validation/upload pipeline, but pin the target so
        // a replace on an allow_multiple type versions THIS document
        // instead of spawning a sibling row.
        $request->merge(['document_type_id' => $doc->document_type_id]);

        return $this->store($request, $doc);
    }

    public function withdraw(Request $request, $id): JsonResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            return response()->json(['message' => __('Employee record not found.')], 404);
        }

        $doc = EmployeeDocument::withoutGlobalScope('branch')->where('employee_id', $employee->id)->where('id', $id)->first();
        if (!$doc) {
            return response()->json(['message' => __('Document not found.')], 404);
        }

        if (!in_array($doc->status, ['pending_review', 'changes_requested', 'rejected'])) {
            return response()->json([
                'message' => __('Only pending, changes-requested, or rejected documents can be withdrawn.'),
            ], 403);
        }

        DB::transaction(function () use ($doc, $request) {
            $oldStatus = $doc->status;
            $doc->update(['status' => 'withdrawn']);

            DocumentAuditLog::create([
                'company_id' => $doc->company_id,
                'employee_document_id' => $doc->id,
                'user_id' => Auth::id(),
                'action' => 'withdrawn',
                'old_status' => $oldStatus,
                'new_status' => 'withdrawn',
                'ip_address' => $request->ip(),
            ]);
        });

        return response()->json(['message' => __('Document withdrawn')]);
    }

    public function download(Request $request, $versionId): StreamedResponse
    {
        $employee = $this->getEmployee();
        if (!$employee) {
            abort(404, __('Employee record not found.'));
        }

        $version = DocumentVersion::withoutGlobalScope('branch')
            ->with(['employeeDocument' => fn ($q) => $q->withoutGlobalScope('branch')])
            ->findOrFail($versionId);

        if ($version->employeeDocument->employee_id !== $employee->id) {
            abort(403, __('Unauthorized.'));
        }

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

        return Storage::disk('local')->download($version->storage_key, $version->original_filename);
    }
}
