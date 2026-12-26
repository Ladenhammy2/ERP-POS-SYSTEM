<?php

namespace Tests\Feature;

use App\Support\SecureUpload;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Phase-1 proof for the secure upload pipeline. Every attack fixture is
 * synthetic — generated in the test, nothing real is ever read or kept.
 * RefreshDatabase is required since Phase 4 — a stored file now writes
 * its storage_files ledger row inside the pipeline.
 */
class UploadSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function realJpeg(int $w = 40, int $h = 40): UploadedFile
    {
        // GD-built image with REAL jpeg bytes — survives finfo + decode.
        $gd = imagecreatetruecolor($w, $h);
        imagefill($gd, 0, 0, imagecolorallocate($gd, 30, 120, 200));
        $path = tempnam(sys_get_temp_dir(), 'up') . '.jpg';
        imagejpeg($gd, $path, 90);
        imagedestroy($gd);

        return new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);
    }

    private function fileWithBytes(string $bytes, string $name, string $mime): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'up');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, $mime, null, true);
    }

    public function test_real_jpeg_is_stored_and_reencoded(): void
    {
        $stored = SecureUpload::image($this->realJpeg(), 'product');

        $this->assertTrue(Storage::disk('local')->exists($stored->storage_key));
        $this->assertStringStartsWith('product-images/', $stored->storage_key);
        $this->assertStringEndsWith('.webp', $stored->storage_key);
        $bytes = Storage::disk('local')->get($stored->storage_key);
        $this->assertSame('RIFF', substr($bytes, 0, 4)); // webp magic
        $this->assertSame('image/webp', $stored->mime);
        $this->assertSame(hash('sha256', $bytes), $stored->sha256);
    }

    public function test_php_renamed_as_jpg_is_rejected(): void
    {
        $file = $this->fileWithBytes("<?php echo 'pwned';", 'evil.jpg', 'image/jpeg');

        try {
            SecureUpload::image($file, 'product');
            $this->fail('php-in-jpg was accepted');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    public function test_svg_is_rejected(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $file = $this->fileWithBytes($svg, 'logo.svg', 'image/svg+xml');

        try {
            SecureUpload::image($file, 'logo');
            $this->fail('svg was accepted');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
        // Even lying about the extension doesn't help — finfo sees svg.
        $file2 = $this->fileWithBytes($svg, 'logo.png', 'image/png');
        try {
            SecureUpload::image($file2, 'logo');
            $this->fail('svg-as-png was accepted');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    public function test_pixel_bomb_is_rejected_before_decode(): void
    {
        // A PNG HEADER ONLY — IHDR claims 50000x50000 but there's no image
        // data, so this is ~zero-cost for getimagesize to read (the cap must
        // trigger before decode or the check itself would OOM).
        $ihdr = pack('N2C5', 50000, 50000, 8, 2, 0, 0, 0); // w,h,bitdepth,RGB,comp,filter,interlace
        $png = "\x89PNG\r\n\x1a\n" . pack('N', strlen($ihdr)) . 'IHDR' . $ihdr
            . pack('N', crc32('IHDR' . $ihdr));
        $file = $this->fileWithBytes($png, 'bomb.png', 'image/png');

        try {
            SecureUpload::image($file, 'product');
            $this->fail('pixel bomb was accepted');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    public function test_exif_and_gps_metadata_is_stripped(): void
    {
        // Real jpeg + an injected APP1 EXIF/GPS segment — plausible bytes
        // that imagecreatefromjpeg tolerates but which MUST NOT survive.
        $jpegBytes = file_get_contents($this->realJpeg()->getRealPath());
        $exifPayload = "Exif\x00\x00GPSTESTDATA-LAT-123.456-LON-78.90";
        $app1 = "\xFF\xE1" . pack('n', strlen($exifPayload) + 2) . $exifPayload;
        $withExif = substr($jpegBytes, 0, 2) . $app1 . substr($jpegBytes, 2);
        $this->assertStringContainsString('GPSTESTDATA', $withExif);

        $file = $this->fileWithBytes($withExif, 'cam.jpg', 'image/jpeg');
        $stored = SecureUpload::image($file, 'product');

        $out = Storage::disk('local')->get($stored->storage_key);
        $this->assertStringNotContainsString('GPSTESTDATA', $out);
        $this->assertStringNotContainsString('Exif', $out);
    }

    public function test_gif_php_polyglot_loses_payload_on_reencode(): void
    {
        // Valid GIF89a + appended PHP — decodes fine, payload must not survive.
        // (The marker is deliberately benign: a classic webshell signature
        // like system($_GET[...]) gets temp-file READS blocked by Windows
        // Defender before finfo can even sniff it — which is itself a nice
        // data point, but not what this test is for.)
        $gd = imagecreatetruecolor(8, 8);
        ob_start();
        imagegif($gd);
        $gif = ob_get_clean();
        imagedestroy($gd);
        $polyglot = $gif . "\n<?php echo 'PAYLOADMARKER'; ?>";

        $file = $this->fileWithBytes($polyglot, 't.gif', 'image/gif');
        $stored = SecureUpload::image($file, 'attachment');

        $out = Storage::disk('local')->get($stored->storage_key);
        $this->assertStringNotContainsString('<?php', $out);
        $this->assertStringNotContainsString('PAYLOADMARKER', $out);
    }

    public function test_oversize_file_is_rejected_before_content_checks(): void
    {
        $file = UploadedFile::fake()->create('big.png', 3 * 1024); // 3MB > product 2MB

        try {
            SecureUpload::image($file, 'product');
            $this->fail('oversize file was accepted');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    public function test_extension_off_allowlist_is_rejected(): void
    {
        // Real jpeg bytes but a .docx name — extension not in product's list.
        $jpeg = file_get_contents($this->realJpeg()->getRealPath());
        $file = $this->fileWithBytes($jpeg, 'cv.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document');

        try {
            SecureUpload::image($file, 'product');
            $this->fail('docx extension was accepted into an image preset');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    public function test_media_preset_enforces_per_group_allowlist(): void
    {
        // An mp4 file cannot sneak in under the 'Image' group.
        $mp4 = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2mp41";
        $file = $this->fileWithBytes($mp4, 'clip.mp4', 'video/mp4');

        try {
            SecureUpload::handle($file, 'media', ['media_type' => 'Image']);
            $this->fail('video was accepted into the Image group');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    public function test_document_preset_respects_ctx_allowlist_override(): void
    {
        $jpeg = file_get_contents($this->realJpeg()->getRealPath());
        $file = $this->fileWithBytes($jpeg, 'scan.png', 'image/png');

        // Pretend the DocumentType only allows pdf — a real png must fail.
        try {
            SecureUpload::handle($file, 'document', ['mimes' => ['pdf'], 'max_kb' => 1024]);
            $this->fail('png accepted under pdf-only doc-type');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }

    public function test_empty_file_is_rejected(): void
    {
        $file = $this->fileWithBytes('', 'empty.jpg', 'image/jpeg');

        try {
            SecureUpload::image($file, 'product');
            $this->fail('empty file was accepted');
        } catch (HttpResponseException $e) {
            $this->assertSame(422, $e->getResponse()->getStatusCode());
        }
    }
}
