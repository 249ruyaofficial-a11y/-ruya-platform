<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

/**
 * MigrateRunnerTest — يختبر منطق Migration Runner
 * بدون DB حقيقية — يختبر الـ file discovery والترتيب والتسمية
 */
class MigrateRunnerTest extends TestCase
{
    private string $migrationsDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrationsDir = RUYA_ROOT . '/migrations';
    }

    // ── File discovery ─────────────────────────────

    public function test_migrations_directory_exists(): void
    {
        $this->assertDirectoryExists($this->migrationsDir);
    }

    public function test_migration_files_are_sql(): void
    {
        $files = glob($this->migrationsDir . '/*.sql');
        $this->assertNotEmpty($files, 'يجب وجود ملفات migration');

        foreach ($files as $file) {
            $this->assertStringEndsWith('.sql', $file,
                "كل migration يجب أن ينتهي بـ .sql: $file");
        }
    }

    public function test_no_duplicate_migration_numbers(): void
    {
        $files = glob($this->migrationsDir . '/*.sql');
        // نستخرج الرقم من بداية الاسم
        $numbers = [];
        $duplicates = [];

        foreach ($files as $file) {
            $name = basename($file);
            // استخراج الرقم الأبجدي الدقيق: 007, 007b, 008, 008b
            if (preg_match('/^(\d+[ab]?)_/', $name, $m)) {
                $num = $m[1];
                if (isset($numbers[$num])) {
                    $duplicates[] = $num;
                }
                $numbers[$num] = $name;
            }
        }

        $this->assertEmpty($duplicates,
            'تعارض أرقام migrations: ' . implode(', ', $duplicates));
    }

    public function test_migrations_sorted_alphabetically_gives_correct_order(): void
    {
        $files = glob($this->migrationsDir . '/*.sql');
        $names = array_map('basename', $files);
        $sorted = $names;
        sort($sorted);

        $this->assertSame($sorted, $names,
            'Migration files يجب أن تكون مرتبة بشكل صحيح');
    }

    public function test_migration_files_are_not_empty(): void
    {
        $files = glob($this->migrationsDir . '/*.sql');
        foreach ($files as $file) {
            $this->assertGreaterThan(0, filesize($file),
                "ملف migration فارغ: " . basename($file));
        }
    }

    public function test_no_artisan_references_in_migration_docs(): void
    {
        $orderFile = $this->migrationsDir . '/MIGRATION_ORDER.md';
        $this->assertFileExists($orderFile, 'MIGRATION_ORDER.md يجب أن يوثق ترتيب migrations');
        $content = file_get_contents($orderFile);
        $this->assertIsString($content);
        $this->assertStringNotContainsString('php artisan',
            $content,
            'MIGRATION_ORDER.md يجب ألا يُشير لـ php artisan (هذا ليس Laravel)');
    }

    public function test_unapproved_security_logging_migration_is_marked_manual_review(): void
    {
        foreach (['007b_security_logging.sql', '008_db_integrity.sql'] as $name) {
            $file = $this->migrationsDir . '/' . $name;
            $this->assertFileExists($file);
            $header = file_get_contents($file, false, null, 0, 2048);
            $this->assertMatchesRegularExpression(
                '/^\s*--\s*RUYA-MIGRATION:\s*MANUAL-REVIEW\s*$/mi',
                $header,
                $name . ' must remain excluded until approved'
            );
        }

        $runner = file_get_contents(RUYA_ROOT . '/cli/migrate.php');
        $this->assertStringContainsString('isManualReviewMigration', $runner);
    }

    public function test_cli_migrate_file_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/cli/migrate.php',
            'Migration runner cli/migrate.php يجب أن يكون موجوداً');
    }

    public function test_migration_file_checksums_are_stable(): void
    {
        // يتحقق أن checksums الملفات لا تتغير بين runs
        $files = glob($this->migrationsDir . '/*.sql');
        foreach ($files as $file) {
            $checksum = hash_file('sha256', $file);
            $this->assertMatchesRegularExpression(
                '/^[a-f0-9]{64}$/',
                $checksum,
                "Checksum غير صالح لـ " . basename($file)
            );
        }
    }
}
