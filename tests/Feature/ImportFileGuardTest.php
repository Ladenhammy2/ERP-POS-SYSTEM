<?php

namespace Tests\Feature;

use App\Services\POSbot\CustomerImportService;
use App\Services\POSbot\ProductImportService;
use App\Services\POSbot\SupplierImportService;
use App\Support\ImportFileGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

/**
 * The import bomb-screen: zip containers are inspected before
 * PhpSpreadsheet can decompress them into memory, and parsed rows are
 * capped. Fixtures are synthetic zips — nothing real is parsed.
 */
class ImportFileGuardTest extends TestCase
{
    use RefreshDatabase;

    private function zipFile(array $parts, string $name = 'import.xlsx'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($parts as $part => $content) {
            $zip->addFromString($part, $content);
        }
        $zip->close();

        return new UploadedFile($path, $name, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);
    }

    public function test_high_ratio_zip_is_rejected(): void
    {
        // Megabytes of one compressible byte — the classic bomb shape.
        $file = $this->zipFile(['xl/worksheets/sheet1.xml' => str_repeat('a', 5 * 1024 * 1024)]);

        $this->expectException(\RuntimeException::class);
        ImportFileGuard::assertSafe($file);
    }

    public function test_too_many_zip_entries_is_rejected(): void
    {
        $parts = [];
        for ($i = 0; $i < 501; $i++) {
            $parts["part{$i}.xml"] = 'x';
        }

        $this->expectException(\RuntimeException::class);
        ImportFileGuard::assertSafe($this->zipFile($parts));
    }

    public function test_corrupt_zip_is_rejected(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, "PK\x03\x04" . str_repeat("\xFF", 100));
        $file = new UploadedFile($path, 'import.xlsx', 'application/zip', null, true);

        $this->expectException(\RuntimeException::class);
        ImportFileGuard::assertSafe($file);
    }

    public function test_non_zip_passes_without_inspection(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'imp');
        file_put_contents($path, "name,email\na,b\n");
        $file = new UploadedFile($path, 'import.csv', 'text/csv', null, true);

        ImportFileGuard::assertSafe($file); // csv can't decompress — passes
        $this->assertTrue(true);
    }

    public function test_clean_zip_passes(): void
    {
        $file = $this->zipFile([
            '[Content_Types].xml' => '<Types/>',
            'xl/workbook.xml' => '<workbook/>',
        ]);

        ImportFileGuard::assertSafe($file);
        $this->assertTrue(true);
    }

    public function test_row_limit_is_enforced(): void
    {
        ImportFileGuard::assertRowLimit(ImportFileGuard::MAX_ROWS);

        $this->expectException(\RuntimeException::class);
        ImportFileGuard::assertRowLimit(ImportFileGuard::MAX_ROWS + 1);
    }

    public function test_rejected_imports_are_logged_to_the_security_channel(): void
    {
        $logger = \Mockery::mock(\Psr\Log\LoggerInterface::class);
        $logger->shouldIgnoreMissing();
        $logger->shouldReceive('warning')->once()
            ->with('import file rejected', \Mockery::on(fn ($ctx) =>
                str_contains($ctx['reason'] ?? '', 'compression ratio')));

        $nullLogger = new \Monolog\Logger('null');
        $nullLogger->pushHandler(new \Monolog\Handler\NullHandler());
        \Illuminate\Support\Facades\Log::shouldReceive('channel')->withAnyArgs()->andReturn($nullLogger)->byDefault();
        \Illuminate\Support\Facades\Log::shouldReceive('channel')->with('security')->andReturn($logger);
        \Illuminate\Support\Facades\Log::shouldIgnoreMissing();

        $file = $this->zipFile(['xl/worksheets/sheet1.xml' => str_repeat('a', 5 * 1024 * 1024)]);
        try {
            ImportFileGuard::assertSafe($file);
            $this->fail('bomb was not rejected');
        } catch (\RuntimeException) {
        }
    }

    public function test_xml_parser_is_network_hardened(): void
    {
        // NONET must be set before PhpSpreadsheet touches the file — an
        // external-DTD reference must never produce an outbound fetch.
        ImportFileGuard::hardenXmlParser();

        $options = \PhpOffice\PhpSpreadsheet\Settings::getLibXmlLoaderOptions();
        $this->assertSame(LIBXML_NONET, $options & LIBXML_NONET);
    }

    public function test_all_three_import_services_screen_the_container(): void
    {
        // The guard is wired at the top of every readRows — a bomb must
        // blow up BEFORE Excel::toCollection ever runs in each service.
        foreach ([CustomerImportService::class, ProductImportService::class, SupplierImportService::class] as $service) {
            $file = $this->zipFile(['xl/worksheets/sheet1.xml' => str_repeat('a', 5 * 1024 * 1024)]);
            try {
                app($service)->readRows($file);
                $this->fail("$service parsed a bomb");
            } catch (\RuntimeException) {
                $this->assertTrue(true);
            }
        }
    }
}
