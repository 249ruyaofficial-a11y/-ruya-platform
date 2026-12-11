<?php
// =====================================================
// tests/Unit/ProcessRunnerTest.php
// PHASE 1: اختبارات ProcessRunner
// =====================================================
namespace Ruya\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Ruya\Process\ProcessRunner;

class ProcessRunnerTest extends TestCase
{
    // ── Success ─────────────────────────────────────

    public function testRunSuccessAllowedCommand(): void
    {
        // gzip --version مسموح به وينجح
        $result = ProcessRunner::run('gzip', ['--version'], [], 10, 'test');
        $this->assertTrue($result->success(), 'gzip --version should succeed');
        $this->assertSame(0, $result->exitCode());
        $this->assertNotEmpty($result->stdout());
        $this->assertGreaterThan(0, $result->durationMs());
    }

    public function testRunSuccessReturnsResult(): void
    {
        $result = ProcessRunner::run('gzip', ['--version'], [], 10, 'test');
        $arr = $result->toArray();
        $this->assertArrayHasKey('exit_code', $arr);
        $this->assertArrayHasKey('success', $arr);
        $this->assertArrayHasKey('duration_ms', $arr);
    }

    // ── Failure ─────────────────────────────────────

    public function testRunFailedCommandReturnsNonZeroExit(): void
    {
        // gzip على ملف غير موجود → exit code != 0
        $result = ProcessRunner::run('gzip', ['-t', '/nonexistent_file_12345.gz'], [], 10, 'test');
        $this->assertFalse($result->success());
        $this->assertNotSame(0, $result->exitCode());
    }

    public function testRunOrFailThrowsOnFailure(): void
    {
        $this->expectException(\RuntimeException::class);
        ProcessRunner::runOrFail('gzip', ['-t', '/nonexistent_12345.gz'], [], 10, 'test');
    }

    // ── Timeout ─────────────────────────────────────

    public function testRunTimesOut(): void
    {
        // /dev/zero is an endless zero-byte stream. gzip compresses it with
        // bounded output, giving a deterministic real process that must be
        // stopped by ProcessRunner's timeout without adding a shell command
        // or a new executable to the production whitelist.
        $this->expectException(\\RuntimeException::class);
        $this->expectExceptionMessageMatches('/انتهت مهلة/');
        ProcessRunner::run('gzip', ['-c', '/dev/zero'], [], 1, 'test_timeout');
    }

    // ── Invalid Command ──────────────────────────────

    public function testBlockedCommandThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/غير مسموح/');
        ProcessRunner::run('bash', ['-c', 'echo hacked']);
    }

    public function testPathTraversalCommandBlocked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        // محاولة تجاوز الـ whitelist عبر مسار
        ProcessRunner::run('/usr/bin/../bin/bash', ['-c', 'echo hacked']);
    }

    public function testShellScriptBlocked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProcessRunner::run('sh', ['-c', 'id']);
    }

    public function testPythonBlocked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ProcessRunner::run('python3', ['-c', 'print("hack")']);
    }

    // ── Result API ───────────────────────────────────

    public function testSuccessfulResultProperties(): void
    {
        $result = ProcessRunner::run('gzip', ['--version'], [], 10, 'test');
        $this->assertIsString($result->stdout());
        $this->assertIsString($result->stderr());
        $this->assertIsInt($result->exitCode());
        $this->assertIsFloat($result->durationMs());
    }
}
