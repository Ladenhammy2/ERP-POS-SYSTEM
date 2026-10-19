<?php

namespace App\Imports\POSbot;

use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\ToCollection;

class CustomerRowsImport implements ToCollection
{
    public function collection(Collection $rows): Collection
    {
        return $rows;
    }
}
