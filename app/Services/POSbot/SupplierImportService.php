<?php

namespace App\Services\POSbot;

use App\Imports\POSbot\SupplierRowsImport;
use App\Models\HRMbot\AuditLog;
use App\Models\POSbot\Supplier;
use App\Support\NumberSequence;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Maatwebsite\Excel\Facades\Excel;

class SupplierImportService
{
    public const COLUMN_MAP = [
        'name', 'code', 'type', 'contact_person', 'email', 'phone', 'alt_phone',
        'website', 'tax_number', 'registration_number', 'address', 'city', 'state',
        'postal_code', 'country', 'opening_balance', 'bank_name', 'bank_account',
        'lead_time_days', 'payment_terms', 'notes', 'is_active',
    ];

    public const TEMPLATE_HEADERS = [
        'name', 'code', 'type', 'contact_person', 'email', 'phone', 'alt_phone',
        'website', 'tax_number', 'registration_number', 'address', 'city', 'state',
        'postal_code', 'country', 'opening_balance', 'bank_name', 'bank_account',
        'lead_time_days', 'payment_terms', 'notes', 'is_active',
    ];

    private const VALID_TYPES = ['individual', 'business'];

    public function readRows(UploadedFile $file, bool $hasHeader = true): array
    {
        \App\Support\ImportFileGuard::assertSafe($file);
        \App\Support\ImportFileGuard::hardenXmlParser();

        $collection = Excel::toCollection(new SupplierRowsImport(), $file);
        $sheetRows = $collection->first();

        if ($sheetRows === null || $sheetRows->isEmpty()) {
            return [];
        }

        if ($hasHeader) {
            $headerRow = $sheetRows->first();
            $headers = array_values($headerRow->toArray());
            $headers = array_map(fn ($h) => trim(strtolower((string) $h)), $headers);
            $dataRows = $sheetRows->slice(1)->values();
        } else {
            $headers = self::TEMPLATE_HEADERS;
            $dataRows = $sheetRows->values();
        }

        $rows = $dataRows
            ->map(function ($row) use ($headers) {
                $values = array_values($row->toArray());
                $mapped = [];
                foreach ($headers as $idx => $header) {
                    $value = $values[$idx] ?? '';
                    $mapped[$header] = $value === null ? '' : trim((string) $value);
                }
                return $mapped;
            })
            ->filter(function ($row) {
                return collect($row)->filter(fn ($v) => $v !== '')->isNotEmpty();
            })
            ->values()
            ->toArray();

        \App\Support\ImportFileGuard::assertRowLimit(count($rows));

        return $rows;
    }

    public function import(array $rows, bool $skipErrors = false, bool $dryRun = false): array
    {
        $companyId = Session::get('current_company_id');
        $userId = Auth::id();

        $summary = [
            'total_rows' => count($rows),
            'created' => 0,
            'skipped' => 0,
            'failed' => 0,
            'errors' => [],
            'created_suppliers' => [],
        ];

        if (empty($rows)) {
            return $summary;
        }

        $providedCodes = collect($rows)
            ->pluck('code')
            ->filter()
            ->map(fn ($code) => trim((string) $code))
            ->unique()
            ->values()
            ->all();

        $existingCodes = [];
        if (!empty($providedCodes)) {
            $existingCodes = Supplier::withoutGlobalScope('company')
                ->where('company_id', $companyId)
                ->whereIn('code', $providedCodes)
                ->pluck('code')
                ->flip()
                ->all();
        }

        $seenCodesInBatch = [];
        $createdSuppliers = [];

        // Provided SP-#### codes reserve their numbers in the shared sequence
        // so auto-generated codes never collide with this batch. Blank-code
        // rows allocate atomically from the same counter as manual creation.
        // Runs BEFORE the batch transaction — rolled-back sequence numbers
        // would be reused and collide on the next import.
        if (! $dryRun) {
            $maxProvidedCode = 0;
            foreach ($providedCodes as $providedCode) {
                if (preg_match('/^SP-(\d+)$/i', $providedCode, $m)) {
                    $maxProvidedCode = max($maxProvidedCode, (int) $m[1]);
                }
            }
            if ($maxProvidedCode > 0) {
                NumberSequence::bumpForColumn(
                    "posbot.supplier.code:{$companyId}",
                    (new Supplier)->getTable(),
                    'code',
                    'SP-',
                    ['company_id' => $companyId],
                    $maxProvidedCode
                );
            }
        }

        // All-or-nothing by default (products set the convention): a
        // failure at row 499 rolls back the 498 already created instead
        // of leaving a half-imported file. skip_errors = explicit
        // partial-commit semantics.
        $strictAtomic = !$skipErrors && !$dryRun;
        if ($strictAtomic) {
            DB::beginTransaction();
        }

        try {
        foreach ($rows as $index => $row) {
            $rowNumber = $index + 1;
            $mapped = $this->mapRow($row);
            $errors = $this->validateMappedRow($mapped);

            $code = trim((string) ($mapped['code'] ?? ''));
            if ($code !== '') {
                if (isset($existingCodes[$code])) {
                    $errors[] = "Supplier code \"{$code}\" already exists for the current company.";
                } elseif (isset($seenCodesInBatch[$code])) {
                    $errors[] = "Supplier code \"{$code}\" is duplicated within the import file.";
                }
            }

            if (!empty($errors)) {
                $summary['failed']++;
                foreach ($errors as $message) {
                    $summary['errors'][] = [
                        'row' => $rowNumber,
                        'code' => $code,
                        'message' => $message,
                    ];
                }
                if (!$skipErrors) {
                    break;
                }
                continue;
            }

            if ($dryRun) {
                $summary['created']++;
                if ($code !== '') {
                    $seenCodesInBatch[$code] = true;
                }
                continue;
            }

            try {
                $created = DB::transaction(function () use ($mapped, $companyId) {
                    $payload = $mapped;
                    if (empty($payload['code'])) {
                        $next = NumberSequence::nextForColumn(
                            "posbot.supplier.code:{$companyId}",
                            (new Supplier)->getTable(),
                            'code',
                            'SP-',
                            ['company_id' => $companyId]
                        );
                        $payload['code'] = 'SP-' . str_pad($next, 4, '0', STR_PAD_LEFT);
                    }
                    return Supplier::create($payload);
                });

                $seenCodesInBatch[$created->code] = true;
                $summary['created']++;
                $createdSuppliers[] = [
                    'id' => $created->id,
                    'code' => $created->code,
                    'name' => $created->name,
                    'phone' => $created->phone,
                    'email' => $created->email,
                ];
            } catch (\Throwable $e) {
                // Log the real exception server-side — the client gets a
                // generic message, not raw SQL/exception text.
                Log::warning('Supplier import row failed', [
                    'row' => $rowNumber,
                    'code' => $code,
                    'exception' => $e->getMessage(),
                ]);
                $summary['failed']++;
                $isUniqueViolation = $e instanceof QueryException
                    && (($e->errorInfo[0] ?? null) === '23000' || ($e->errorInfo[1] ?? null) === 1062);
                $summary['errors'][] = [
                    'row' => $rowNumber,
                    'code' => $code,
                    'message' => $isUniqueViolation
                        ? 'A supplier with this code already exists.'
                        : 'Failed to create supplier.',
                ];
                if (!$skipErrors) {
                    break;
                }
            }
        }
        } catch (\Throwable $e) {
            if ($strictAtomic) {
                DB::rollBack();
            }
            throw $e;
        }

        if ($strictAtomic) {
            if ($summary['failed'] > 0) {
                DB::rollBack();
                $summary['rolled_back'] = true;
                $summary['created'] = 0;
                $createdSuppliers = [];
            } else {
                DB::commit();
            }
        }

        $summary['created_suppliers'] = $createdSuppliers;

        if (!$dryRun && $summary['created'] > 0) {
            $this->logAudit($summary, $userId, $companyId);
        }

        return $summary;
    }

    public function preview(array $rows): array
    {
        return $this->import($rows, skipErrors: true, dryRun: true);
    }

    private function mapRow(array $row): array
    {
        $mapped = [];

        foreach (['name', 'code', 'type', 'contact_person', 'email', 'phone', 'alt_phone', 'website', 'tax_number', 'registration_number', 'address', 'city', 'state', 'postal_code', 'country', 'bank_name', 'bank_account', 'payment_terms', 'notes'] as $field) {
            if (array_key_exists($field, $row)) {
                $mapped[$field] = trim((string) $row[$field]);
            }
        }

        foreach (['opening_balance', 'lead_time_days'] as $field) {
            if (array_key_exists($field, $row) && $row[$field] !== '') {
                $mapped[$field] = $row[$field];
            }
        }

        if (array_key_exists('is_active', $row) && $row['is_active'] !== '') {
            $mapped['is_active'] = $this->normalizeBoolean($row['is_active']);
        }

        return $mapped;
    }

    private function validateMappedRow(array $mapped): array
    {
        $errors = [];

        $name = trim((string) ($mapped['name'] ?? ''));
        if ($name === '') {
            $errors[] = 'Supplier name is required.';
        } elseif (mb_strlen($name) > 255) {
            $errors[] = 'Supplier name may not be greater than 255 characters.';
        }

        $code = trim((string) ($mapped['code'] ?? ''));
        if ($code !== '' && mb_strlen($code) > 255) {
            $errors[] = 'Code may not be greater than 255 characters.';
        }

        $type = trim((string) ($mapped['type'] ?? ''));
        if ($type !== '' && !in_array($type, self::VALID_TYPES, true)) {
            $errors[] = 'Type must be one of: ' . implode(', ', self::VALID_TYPES) . '.';
        }

        $email = trim((string) ($mapped['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'Email must be a valid email address.';
        }
        if ($email !== '' && mb_strlen($email) > 255) {
            $errors[] = 'Email may not be greater than 255 characters.';
        }

        foreach ([
            'contact_person' => 255,
            'phone' => 50,
            'alt_phone' => 50,
            'website' => 255,
            'tax_number' => 100,
            'registration_number' => 100,
            'address' => 500,
            'city' => 100,
            'state' => 100,
            'postal_code' => 20,
            'country' => 100,
            'bank_name' => 255,
            'bank_account' => 100,
            'payment_terms' => 100,
            'notes' => 2000,
        ] as $field => $maxLength) {
            $value = trim((string) ($mapped[$field] ?? ''));
            if ($value !== '' && mb_strlen($value) > $maxLength) {
                $errors[] = ucfirst(str_replace('_', ' ', $field)) . " may not be greater than {$maxLength} characters.";
            }
        }

        if (array_key_exists('opening_balance', $mapped) && $mapped['opening_balance'] !== '' && !is_numeric($mapped['opening_balance'])) {
            $errors[] = 'Opening balance must be a numeric value.';
        } elseif (is_numeric($mapped['opening_balance'] ?? null) && (float) $mapped['opening_balance'] > 999999999999) {
            $errors[] = 'Opening balance may not be greater than 999999999999.';
        }

        if (array_key_exists('lead_time_days', $mapped) && $mapped['lead_time_days'] !== '') {
            if (!is_numeric($mapped['lead_time_days']) || (int) $mapped['lead_time_days'] != $mapped['lead_time_days']) {
                $errors[] = 'Lead time days must be an integer.';
            } elseif ((int) $mapped['lead_time_days'] < 0) {
                $errors[] = 'Lead time days must be greater than or equal to 0.';
            }
        }

        return $errors;
    }

    private function normalizeBoolean($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }

        $lower = strtolower(trim((string) $value));
        if (in_array($lower, ['yes', 'true', '1', 'y', 't'], true)) {
            return true;
        }
        if (in_array($lower, ['no', 'false', '0', 'n', 'f'], true)) {
            return false;
        }

        return null;
    }

    private function logAudit(array $summary, ?int $userId, ?int $companyId): void
    {
        AuditLog::create([
            'company_id' => $companyId,
            'branch_id' => Session::get('current_branch_id'),
            'user_id' => $userId,
            'module' => 'supplier',
            'action' => 'imported',
            'subject_type' => 'Supplier',
            'subject_id' => null,
            'subject_name' => null,
            'description' => 'Imported ' . $summary['created'] . ' supplier(s)',
            'old_values' => null,
            'new_values' => [
                'created' => $summary['created'],
                'failed' => $summary['failed'],
                'total_rows' => $summary['total_rows'],
            ],
            'ip_address' => request()->ip(),
            'user_agent' => request()->userAgent(),
        ]);
    }
}
