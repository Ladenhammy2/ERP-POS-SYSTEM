<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\LazyCollection;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Server-side table export — the UltimatePOS model. The same filtered query
 * the grid uses is streamed out as CSV/JSON/PDF/print-HTML, so exports stay
 * complete without the browser ever holding the full dataset.
 *
 * Column spec: [['key' => 'invoice_no', 'label' => 'Invoice No',
 *               'value' => fn ($row) => ..., 'format' => 'date|datetime|money'], ...]
 * `value` defaults to data_get($row, $key). `money` is formatted with the
 * company's currency code + precision for PDF/print, raw for CSV/JSON.
 */
class TableExport
{
    protected static function cellValue(array $col, $row)
    {
        $accessor = $col['value'] ?? $col['accessor'] ?? null;
        $key = $col['key'] ?? $col['name'] ?? null;
        $value = is_callable($accessor)
            ? $accessor($row)
            : ($key !== null ? data_get($row, $key) : null);

        if (is_array($value)) {
            $value = implode(', ', array_filter(array_map('strval', $value)));
        } elseif (is_object($value)) {
            $value = $value->name ?? $value->title ?? (string) $value;
        }

        return $value ?? '';
    }

    protected static function displayValue(array $col, $row, string $precision, string $currencyCode): string
    {
        $value = static::cellValue($col, $row);
        $format = $col['format'] ?? null;

        if ($format === 'money' && is_numeric($value)) {
            $formatted = number_format((float) $value, (int) $precision, '.', ',');
            return $currencyCode ? $currencyCode . ' ' . $formatted : $formatted;
        }

        if (($format === 'date' || $format === 'datetime') && $value !== '') {
            try {
                $dt = \Illuminate\Support\Carbon::parse($value);
                return $format === 'date' ? $dt->format('Y-m-d') : $dt->format('Y-m-d H:i');
            } catch (\Throwable) {
                return (string) $value;
            }
        }

        return (string) $value;
    }

    /**
     * Spreadsheet formula injection: a cell value starting with = + - @ (or
     * leading whitespace/control chars before one) is executed by Excel and
     * LibreOffice when the CSV is opened. Prefix with an apostrophe so it
     * stays literal text. Pure numerics (e.g. -5 quantities) pass through.
     */
    protected static function csvSafe($value): string
    {
        $value = (string) $value;
        if ($value !== '' && ! is_numeric($value) && preg_match('/^[\x00-\x20]*[=+\-@]/', $value)) {
            return "'" . $value;
        }

        return $value;
    }

    public static function csv($source, array $columns, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($source, $columns) {
            $out = fopen('php://output', 'w');
            fputcsv($out, array_map(fn ($c) => $c['label'], $columns));
            foreach (static::rows($source) as $row) {
                fputcsv($out, array_map(fn ($c) => static::csvSafe(static::cellValue($c, $row)), $columns));
            }
            fclose($out);
        }, static::safeFilename($filename) . '.csv', [
            'Content-Type' => 'text/csv; charset=utf-8',
        ]);
    }

    public static function json($source, array $columns, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($source, $columns) {
            echo '[';
            $first = true;
            foreach (static::rows($source) as $row) {
                $record = [];
                foreach ($columns as $col) {
                    $record[$col['label']] = static::cellValue($col, $row);
                }
                echo ($first ? '' : ',') . json_encode($record);
                $first = false;
            }
            echo ']';
        }, static::safeFilename($filename) . '.json', [
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * PDF export via TCPDF's native cell drawing. dompdf keeps the whole
     * rendered document in memory and re-flows page-spanning tables once
     * per emitted page — multi-thousand-row exports exhaust memory and
     * take minutes. TCPDF streams row cells directly: flat memory and
     * near-linear time at any dataset size.
     */
    public static function pdf($source, array $columns, string $filename, string $title): mixed
    {
        [$precision, $currencyCode] = static::currencySettings();
        set_time_limit(0);

        $margin = 10;
        $pdf = new \TCPDF('L', 'mm', 'A4', true, 'UTF-8', false);
        $pdf->SetCreator(config('app.name', 'App'));
        $pdf->SetTitle($title);
        $pdf->setPrintHeader(false);
        $pdf->SetMargins($margin, 8, $margin);
        $pdf->SetAutoPageBreak(true, 14);
        $pdf->setFooterMargin(8);
        $pdf->SetFooterFont(['helvetica', '', 8]);

        $colW = ($pdf->getPageWidth() - 2 * $margin) / max(count($columns), 1);

        $drawHeader = function () use ($pdf, $columns, $colW) {
            $pdf->SetFont('helvetica', 'B', 7.5);
            $pdf->SetTextColor(255, 255, 255);
            $pdf->SetFillColor(79, 70, 229);
            foreach ($columns as $col) {
                $pdf->Cell($colW, 6, $col['label'], 0, 0, 'L', true);
            }
            $pdf->Ln(6);
            $pdf->SetFont('helvetica', '', 8);
            $pdf->SetTextColor(30, 41, 59);
        };

        $pdf->AddPage('L');
        $pdf->SetFont('helvetica', 'B', 13);
        $pdf->SetTextColor(30, 41, 59);
        $pdf->Cell(0, 7, $title, 0, 1);
        $pdf->SetFont('helvetica', '', 8);
        $pdf->SetTextColor(100, 116, 139);
        $count = static::rowCount($source);
        $meta = 'Exported ' . date('Y-m-d H:i');
        if ($count !== null) {
            $meta .= ' · ' . $count . ' record' . ($count === 1 ? '' : 's');
        }
        $pdf->Cell(0, 4, $meta, 0, 1);
        $pdf->Ln(3);
        $drawHeader();

        $lineH = 3.1;
        $rowPad = 1.6;
        // Cells shorter than this cannot exceed the column width (widest
        // glyphs at 8pt are ~2.8mm), so the expensive per-char width walk
        // is skipped for them — most export cells never wrap.
        $charLimit = (int) floor($colW / 2.8);
        $even = false;
        $hasRows = false;

        foreach (static::rows($source) as $row) {
            $hasRows = true;
            $values = array_map(fn ($c) => static::displayValue($c, $row, $precision, $currencyCode), $columns);

            $maxLines = 1;
            foreach ($values as $v) {
                if (mb_strlen((string) $v, 'UTF-8') > $charLimit) {
                    $maxLines = max($maxLines, $pdf->getNumLines((string) $v, $colW));
                }
            }
            $rowH = $maxLines * $lineH + $rowPad;

            // Manual page break + header repeat (TCPDF's own auto break would
            // cut a row in half and leave the next page without headers).
            if ($pdf->getY() + $rowH > $pdf->getPageHeight() - 14) {
                $pdf->AddPage('L');
                $drawHeader();
            }

            $y = $pdf->GetY();
            $pdf->SetX($margin);
            if ($even) {
                $pdf->SetFillColor(248, 250, 252);
                $pdf->Rect($margin, $y, $pdf->getPageWidth() - 2 * $margin, $rowH, 'F');
            }

            if ($maxLines === 1) {
                // Single-line fast path: Text() emits a bare text op — far
                // cheaper than Cell/MultiCell which run border/fill/fit logic.
                $x = $margin;
                foreach ($values as $v) {
                    $pdf->Text($x, $y + 1.1, (string) $v);
                    $x += $colW;
                }
                $pdf->SetXY($margin, $y + $rowH);
            } else {
                $x = $pdf->GetX();
                foreach ($values as $v) {
                    $pdf->MultiCell($colW, $rowH, (string) $v, 0, 'L', false, 0, $x, $y, true, 0, false, true, $rowH, 'T');
                    $x += $colW;
                }
                $pdf->SetXY($margin, $y + $rowH);
            }

            $pdf->SetDrawColor(226, 232, 240);
            $pdf->Line($margin, $y + $rowH, $pdf->getPageWidth() - $margin, $y + $rowH);
            $even = ! $even;
        }

        if (! $hasRows) {
            $pdf->SetTextColor(148, 163, 184);
            $pdf->Cell(0, 12, 'No records found.', 0, 1, 'C');
        }

        return response($pdf->Output('', 'S'), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="' . static::safeFilename($filename) . '.pdf"',
        ]);
    }

    protected static function rowCount($source): ?int
    {
        if ($source instanceof Builder) {
            return $source->toBase()->getCountForPagination();
        }
        if ($source instanceof LazyCollection) {
            return $source->count();
        }
        if (is_array($source) || $source instanceof \Countable) {
            return count($source);
        }

        return null;
    }

    public static function print($source, array $columns, string $title): \Illuminate\Http\Response
    {
        [$precision, $currencyCode] = static::currencySettings();
        $rows = [];
        foreach (static::rows($source) as $row) {
            $rows[] = array_map(fn ($c) => static::displayValue($c, $row, $precision, $currencyCode), $columns);
        }

        return response()->view('exports.table', [
            'title' => $title,
            'columns' => array_map(fn ($c) => $c['label'], $columns),
            'rows' => $rows,
            'autoPrint' => true,
        ]);
    }

    protected static function rows($source): iterable
    {
        // lazy() chunks via get(): eager-loaded relations stay loaded, so
        // columns like 'customer.name' don't lazy-load one query per row
        // (cursor() hydrates without eager loads — ~44k extra queries on an
        // 11k-row export).
        if ($source instanceof Builder
            || $source instanceof \Illuminate\Database\Query\Builder
            || $source instanceof \Illuminate\Database\Eloquent\Relations\Relation) {
            return $source->lazy();
        }

        if ($source instanceof LazyCollection) {
            return $source;
        }

        if (is_array($source) || $source instanceof \Traversable) {
            return $source;
        }

        return [$source];
    }

    protected static function currencySettings(): array
    {
        $companyId = BranchScope::companyId();
        $company = $companyId ? \App\Models\Company::find($companyId) : null;

        return [
            (string) ($company?->default_currency_precision ?? 2),
            (string) ($company?->default_currency_code ?? ''),
        ];
    }

    protected static function safeFilename(string $name): string
    {
        return preg_replace('/[^A-Za-z0-9_\-]+/', '_', $name) ?: 'export';
    }
}
