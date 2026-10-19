<?php

namespace App\Http\Controllers\Concerns;

use App\Models\HRMbot\AuditLog;
use App\Support\TableExport;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Server-side table export. Call after all filters are applied, before
 * paginate() — the same query streams out in the requested format.
 *
 *   if ($resp = $this->maybeExport($request, $query, $this->exportColumns(), 'sales', 'Sales')) {
 *       return $resp;
 *   }
 *
 * Requires the `export.view` permission (enforced server-side; the client
 * DataTable already hides the buttons without it).
 */
trait ExportsTable
{
    protected function maybeExport(Request $request, $query, array $columns, string $filename, string $title = '')
    {
        $format = $request->input('export');
        if (! in_array($format, ['csv', 'json', 'pdf', 'print'], true)) {
            return null;
        }

        abort_unless($request->user()?->hasPermission('export.view'), 403);

        // Financial exports are a data-exfiltration surface — every one is
        // audited with format, endpoint, filters and actor.
        AuditLog::withoutGlobalScopes()->create([
            'company_id' => session('current_company_id'),
            'branch_id' => session('current_branch_id'),
            'user_id' => Auth::id(),
            'module' => 'data_export',
            'action' => 'exported',
            'subject_type' => 'table',
            'subject_name' => $filename,
            'description' => "Exported {$filename} as {$format} via {$request->path()}",
            'new_values' => [
                'format' => $format,
                'path' => $request->path(),
                'params' => $request->except(['export', 'page']),
            ],
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ]);

        return match ($format) {
            'csv' => TableExport::csv($query, $columns, $filename),
            'json' => TableExport::json($query, $columns, $filename),
            'pdf' => TableExport::pdf($query, $columns, $filename, $title ?: $filename),
            'print' => TableExport::print($query, $columns, $title ?: $filename),
        };
    }

    protected function exportTable(Request $request, $query, string $filename, array $columns, string $title = '')
    {
        return $this->maybeExport($request, $query, $columns, $filename, $title);
    }
}
