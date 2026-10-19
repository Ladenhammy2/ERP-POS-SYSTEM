<?php

namespace App\Http\Controllers\HRMbot;

use App\Http\Controllers\Controller;

use App\Models\HRMbot\DocumentAuditLog;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class DocumentAuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = DocumentAuditLog::with(['user', 'employeeDocument.documentType', 'documentVersion']);

        if ($request->has('employee_document_id')) {
            $query->where('employee_document_id', $request->employee_document_id);
        }

        if ($request->has('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        if ($request->has('action')) {
            $query->where('action', $request->action);
        }

        if ($request->has('from')) {
            $query->where('created_at', '>=', $request->from);
        }

        if ($request->has('to')) {
            $query->where('created_at', '<=', $request->to);
        }

        $logs = $query->orderBy('created_at', 'desc')->limit(500)->get();

        return response()->json(['data' => $logs]);
    }
}
