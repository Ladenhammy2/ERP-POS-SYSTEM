<?php

namespace Tests\Feature;

use App\Support\TableExport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CSV exports are opened in Excel/LibreOffice — a cell whose value starts
 * with = + - @ (or control chars before one) executes as a formula
 * (P3). TableExport prefixes such cells with an apostrophe; pure numerics
 * (negative quantities, SKUs) pass through untouched.
 */
class TableExportSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function csvContent(array $rows): string
    {
        $response = TableExport::csv($rows, [
            ['key' => 'name', 'label' => 'Name'],
            ['key' => 'qty', 'label' => 'Qty'],
        ], 'test');

        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    }

    public function test_formula_cells_are_apostrophe_prefixed(): void
    {
        $csv = $this->csvContent([
            ['name' => '=HYPERLINK("https://evil.example")', 'qty' => 1],
            ['name' => '+cmd|"/c calc"!A1', 'qty' => 1],
            ['name' => '@SUM(A1)', 'qty' => 1],
            ['name' => "  -10+5", 'qty' => 1],
        ]);

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertStringContainsString("'+cmd", $csv);
        $this->assertStringContainsString("'@SUM", $csv);
        $this->assertStringContainsString("'  -10+5", $csv);
    }

    public function test_numeric_and_plain_cells_pass_through(): void
    {
        $csv = $this->csvContent([
            ['name' => 'Normal Product', 'qty' => -5],
            ['name' => 'SKU-9-A', 'qty' => 3],
        ]);

        // Negative quantities stay numeric — a literal '-5' column, not an
        // apostrophe-prefixed text cell.
        $this->assertStringContainsString(',-5', $csv);
        $this->assertStringNotContainsString("'-5", $csv);
        // Text that merely contains a dash mid-string is untouched.
        $this->assertStringContainsString('SKU-9-A', $csv);
        $this->assertStringNotContainsString("'SKU-9-A", $csv);
    }
}
