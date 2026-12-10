<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\Upload\ClamAvScanner;

class ClamAvScannerTest extends TestCase
{
    public function test_frame_chunk_prefixes_big_endian_length(): void
    {
        $frame = ClamAvScanner::frameChunk('abc');
        $this->assertSame(7, strlen($frame));
        $this->assertSame("\x00\x00\x00\x03", substr($frame, 0, 4));
        $this->assertSame('abc', substr($frame, 4));
    }

    public function test_frame_chunk_empty_marks_end_of_stream(): void
    {
        $this->assertSame("\x00\x00\x00\x00", ClamAvScanner::frameChunk(''));
    }

    public function test_parse_response_clean(): void
    {
        $result = ClamAvScanner::parseResponse("stream: OK\0");
        $this->assertSame(ClamAvScanner::STATUS_CLEAN, $result['status']);
    }

    public function test_parse_response_infected_extracts_signature(): void
    {
        $result = ClamAvScanner::parseResponse("stream: Eicar-Test-Signature FOUND\0");
        $this->assertSame(ClamAvScanner::STATUS_INFECTED, $result['status']);
        $this->assertSame('Eicar-Test-Signature', $result['signature']);
    }

    public function test_parse_response_empty_is_error(): void
    {
        $this->assertSame(ClamAvScanner::STATUS_ERROR, ClamAvScanner::parseResponse('')['status']);
    }

    public function test_parse_response_unrecognized_is_error(): void
    {
        $result = ClamAvScanner::parseResponse("stream: something went wrong\0");
        $this->assertSame(ClamAvScanner::STATUS_ERROR, $result['status']);
    }

    public function test_scan_file_reports_error_when_daemon_unreachable(): void
    {
        $scanner = new ClamAvScanner('127.0.0.1', 1, 1.0);
        $tmp     = tempnam(sys_get_temp_dir(), 'clamtest');
        file_put_contents($tmp, 'test content');
        $result = $scanner->scanFile($tmp);
        $this->assertSame(ClamAvScanner::STATUS_ERROR, $result['status']);
        @unlink($tmp);
    }
}
