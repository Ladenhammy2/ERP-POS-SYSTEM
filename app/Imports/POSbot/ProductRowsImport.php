<?php

namespace App\Imports\POSbot;

use Maatwebsite\Excel\Concerns\ToCollection;
use Illuminate\Support\Collection;

/**
 * Simple import class used with Excel::toCollection() to read raw rows.
 * Header-row mapping is handled by ProductImportService::readRows().
 */
class ProductRowsImport implements ToCollection
{
    public function collection(Collection $rows): Collection
    {
        return $rows;
    }
}
