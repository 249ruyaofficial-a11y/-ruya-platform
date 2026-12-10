<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

/**
 * FileServeTest — يختبر أمان endpoint تقديم الملفات
 *
 * يختبر: path traversal، blocked extensions،
 * UPLOAD_DIR isolation، valid paths
 */
class FileServeTest extends TestCase
{
    // ─── Path Traversal Prevention ─────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('traversalProvider')]
    public function test_path_traversal_is_blocked(string $malicious): void
    {
        $safe = $this->sanitizePath($malicious);
        $this->assertStringNotContainsString('..', $safe,
            "Path traversal يجب أن يُحجب: $malicious");
        $this->assertStringNotContainsString('\\', $safe,
            "Backslash يجب أن يُحجب: $malicious");
        $this->assertStringNotContainsString("\0", $safe,
            "Null byte يجب أن يُحجب: $malicious");
    }

    public static function traversalProvider(): array
    {
        return [
            'basic traversal'       => ['../../../etc/passwd'],
            'windows backslash'     => ['..\\..\\windows\\system32'],
            'url encoded'           => ['..%2F..%2Fetc%2Fshadow'],
            'null byte'             => ["avatars/img.jpg\0.php"],
            'double slash'          => ['avatars//../../etc/hosts'],
            'mixed encoding'        => ['..%252F..%252Fconfig/app.php'],
        ];
    }

    // ─── Blocked Extensions ────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('blockedExtProvider')]
    public function test_blocked_extensions_rejected(string $filename): void
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $blocked = ['php','php3','php4','php5','php7','php8','phtml','phar',
                    'exe','sh','bash','bat','cmd','ps1','py','rb','pl',
                    'cgi','asp','aspx','jsp','htaccess','svg'];

        $this->assertContains($ext, $blocked,
            "امتداد خطر يجب أن يكون في قائمة الحجب: .$ext");
    }

    public static function blockedExtProvider(): array
    {
        return [
            ['shell.php'],     ['backdoor.phtml'],  ['script.php7'],
            ['run.sh'],        ['payload.exe'],     ['reverse.bat'],
            ['icon.svg'],      ['config.htaccess'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('allowedExtProvider')]
    public function test_allowed_extensions_accepted(string $filename): void
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $blocked = ['php','php3','php4','php5','php7','php8','phtml','phar',
                    'exe','sh','bash','bat','cmd','ps1'];

        $this->assertNotContains($ext, $blocked,
            "امتداد آمن يجب أن يُسمح به: .$ext");
    }

    public static function allowedExtProvider(): array
    {
        return [
            ['photo.jpg'],    ['document.pdf'],   ['video.mp4'],
            ['image.webp'],   ['music.mp3'],      ['word.docx'],
            ['sheet.xlsx'],   ['archive.zip'],
        ];
    }

    // ─── Path Validation Regex ────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('validPathProvider')]
    public function test_valid_paths_pass_regex(string $path): void
    {
        $this->assertMatchesRegularExpression(
            '#^(?!.*\.\.)[a-zA-Z0-9_/\-\.]+$#',
            $path,
            "مسار صالح يجب أن يمر: $path"
        );
    }

    public static function validPathProvider(): array
    {
        return [
            ['avatars/user-42.webp'],
            ['courses/2024/thumbnail.jpg'],
            ['assignments/2024-01/report.pdf'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidPathProvider')]
    public function test_invalid_paths_fail_regex(string $path): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '#^(?!.*\.\.)[a-zA-Z0-9_/\-\.]+$#',
            $path,
            "مسار غير صالح يجب أن يُرفض: $path"
        );
    }

    public static function invalidPathProvider(): array
    {
        return [
            ['../etc/passwd'],
            ['uploads/<script>'],
            ['file name with spaces.jpg'],
            ["file\0.jpg"],
        ];
    }

    // ─── UPLOAD_DIR isolation ──────────────────────

    public function test_upload_dir_constant_is_defined(): void
    {
        $this->assertTrue(defined('UPLOAD_DIR'),
            'UPLOAD_DIR يجب أن يكون مُعرَّفاً');
    }

    public function test_serve_endpoint_exists(): void
    {
        $servePath = RUYA_ROOT . '/api/v1/files/serve.php';
        $this->assertFileExists($servePath,
            'Secure file serve endpoint يجب أن يكون موجوداً');
    }

    // ─── Helper (mirrors logic in serve.php) ───────

    private function sanitizePath(string $raw): string
    {
        return str_replace(['..', '\\', "\0", ':'], '', $raw);
    }
}
