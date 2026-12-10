<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\Upload\FileUpload;

class FileUploadTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Load FileUpload
        require_once RUYA_ROOT . '/src/Upload/FileUpload.php';
    }

    // ── No file ────────────────────────────────────
    public function test_make_with_no_file_reports_error(): void
    {
        $_FILES = [];
        $upload = FileUpload::make('nonexistent');
        $this->assertFalse($upload->isValid());
        $this->assertFalse($upload->hasFile());
    }

    // ── Extension blocking ─────────────────────────
    public function test_from_array_blocks_php_extension(): void
    {
        $file = [
            'name'     => 'shell.php',
            'tmp_name' => tempnam(sys_get_temp_dir(), 'test'),
            'error'    => UPLOAD_ERR_OK,
            'size'     => 100,
            'type'     => 'text/plain',
        ];
        file_put_contents($file['tmp_name'], 'hello');
        $upload = FileUpload::fromArray($file, ['jpg','png','php']);
        $this->assertFalse($upload->isValid());
        $this->assertStringContainsString('.php', $upload->firstError());
        @unlink($file['tmp_name']);
    }

    public function test_blocks_phtml_extension(): void
    {
        $file = ['name' => 'evil.phtml', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 10, 'type' => ''];
        $upload = FileUpload::fromArray($file, ['phtml','jpg']);
        $this->assertFalse($upload->isValid());
    }

    public function test_blocks_exe_extension(): void
    {
        $file = ['name' => 'virus.exe', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 10, 'type' => ''];
        $upload = FileUpload::fromArray($file, ['exe','jpg']);
        $this->assertFalse($upload->isValid());
    }

    // ── Size limit ─────────────────────────────────
    public function test_rejects_oversized_file(): void
    {
        $file = ['name' => 'big.jpg', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 10 * 1024 * 1024, 'type' => ''];
        $upload = FileUpload::fromArray($file, ['jpg'], 5 * 1024 * 1024);
        $this->assertFalse($upload->isValid());
        $this->assertStringContainsString('حجم', $upload->firstError());
    }

    // ── Upload errors ──────────────────────────────
    public function test_reports_no_file_error(): void
    {
        $file = ['name' => '', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE, 'size' => 0];
        $upload = FileUpload::fromArray($file);
        $this->assertFalse($upload->isValid());
        $this->assertNotEmpty($upload->firstError());
    }

    public function test_reports_partial_upload_error(): void
    {
        $file = ['name' => 'f.jpg', 'tmp_name' => '', 'error' => UPLOAD_ERR_PARTIAL, 'size' => 100];
        $upload = FileUpload::fromArray($file);
        $this->assertFalse($upload->isValid());
        $this->assertStringContainsString('جزئياً', $upload->firstError());
    }

    // ── Getters ────────────────────────────────────
    public function test_extension_extracted_correctly(): void
    {
        $file = ['name' => 'photo.JPG', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 100, 'type' => ''];
        $upload = FileUpload::fromArray($file, ['jpg']);
        $this->assertSame('jpg', $upload->extension());
    }

    public function test_size_returns_int(): void
    {
        $file = ['name' => 'f.png', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 2048, 'type' => ''];
        $upload = FileUpload::fromArray($file, ['png']);
        $this->assertSame(2048, $upload->size());
    }

    // ── Disallowed extension ───────────────────────
    public function test_rejects_unlisted_extension(): void
    {
        $file = ['name' => 'doc.txt', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 100, 'type' => ''];
        $upload = FileUpload::fromArray($file, ['jpg','png']);
        $this->assertFalse($upload->isValid());
        $this->assertStringContainsString('.txt', $upload->firstError());
    }

    // ── Errors array ───────────────────────────────
    public function test_errors_returns_array(): void
    {
        $file = ['name' => 'bad.php', 'tmp_name' => '/tmp/x', 'error' => UPLOAD_ERR_OK, 'size' => 100, 'type' => ''];
        $upload = FileUpload::fromArray($file);
        $this->assertIsArray($upload->errors());
        $this->assertNotEmpty($upload->errors());
    }
}
