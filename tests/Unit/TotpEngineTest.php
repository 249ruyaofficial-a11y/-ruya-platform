<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;
use Ruya\Auth\TotpEngine;

class TotpEngineTest extends TestCase
{
    // ── Secret Generation ──────────────────────────────

    public function test_generate_secret_returns_base32_string(): void
    {
        $secret = TotpEngine::generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]+=*$/', $secret);
        $this->assertGreaterThanOrEqual(16, strlen($secret));
    }

    public function test_generate_secret_is_unique(): void
    {
        $a = TotpEngine::generateSecret();
        $b = TotpEngine::generateSecret();
        $this->assertNotSame($a, $b);
    }

    // ── Base32 Round-trip ──────────────────────────────

    public function test_base32_encode_decode_roundtrip(): void
    {
        $original = 'Hello World! 123';
        $encoded  = TotpEngine::base32Encode($original);
        $decoded  = TotpEngine::base32Decode($encoded);
        $this->assertSame($original, $decoded);
    }

    public function test_base32_matches_rfc4648_known_vector(): void
    {
        $this->assertSame('MZXW6===', TotpEngine::base32Encode('foo'));
        $this->assertSame('foo', TotpEngine::base32Decode('MZXW6==='));
    }

    public function test_base32_round_trip_preserves_binary_lengths(): void
    {
        foreach (range(1, 40) as $length) {
            $bytes = random_bytes($length);
            $this->assertSame($bytes, TotpEngine::base32Decode(TotpEngine::base32Encode($bytes)));
        }
    }

    public function test_base32_rejects_non_canonical_trailing_bits(): void
    {
        $this->expectException(\\InvalidArgumentException::class);
        TotpEngine::base32Decode('MZXW7===');
    }

    public function test_base32_decode_ignores_padding(): void
    {
        $data    = random_bytes(10);
        $encoded = TotpEngine::base32Encode($data);
        $decoded = TotpEngine::base32Decode($encoded);
        $this->assertSame($data, $decoded);
    }

    // ── OTP Generation & Verification ─────────────────

    public function test_generated_otp_verifies(): void
    {
        $secret = TotpEngine::generateSecret();
        $otp    = TotpEngine::generateOtp($secret);

        $this->assertTrue(
            TotpEngine::verify($secret, $otp),
            'OTP المُولَّد يجب أن يتحقق بنجاح'
        );
    }

    public function test_wrong_otp_fails(): void
    {
        $secret = TotpEngine::generateSecret();
        $this->assertFalse(TotpEngine::verify($secret, '000000'));
        $this->assertFalse(TotpEngine::verify($secret, '999999'));
    }

    public function test_otp_is_6_digits(): void
    {
        $secret = TotpEngine::generateSecret();
        $otp    = TotpEngine::generateOtp($secret);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $otp);
    }

    public function test_verify_rejects_non_numeric(): void
    {
        $secret = TotpEngine::generateSecret();
        $this->assertFalse(TotpEngine::verify($secret, 'ABCDEF'));
        $this->assertFalse(TotpEngine::verify($secret, '12345'));   // 5 digits
        $this->assertFalse(TotpEngine::verify($secret, '1234567')); // 7 digits
    }

    public function test_verify_accepts_with_spaces(): void
    {
        $secret = TotpEngine::generateSecret();
        $otp    = TotpEngine::generateOtp($secret);
        // تطبيقات المصادقة تعرض الكود كـ "123 456"
        $spaced = substr($otp, 0, 3) . ' ' . substr($otp, 3);
        $this->assertTrue(TotpEngine::verify($secret, $spaced));
    }

    // ── Window Tolerance ───────────────────────────────

    public function test_otp_from_previous_window_accepted(): void
    {
        $secret  = TotpEngine::generateSecret();
        $prevOtp = TotpEngine::generateOtp($secret, time() - 30);
        $this->assertTrue(
            TotpEngine::verify($secret, $prevOtp),
            'OTP الفترة السابقة يجب قبولها (clock drift tolerance)'
        );
    }

    public function test_otp_from_old_window_rejected(): void
    {
        $secret  = TotpEngine::generateSecret();
        $oldOtp  = TotpEngine::generateOtp($secret, time() - 90);
        $this->assertFalse(
            TotpEngine::verify($secret, $oldOtp),
            'OTP قديم جداً يجب رفضه'
        );
    }

    // ── Backup Codes ───────────────────────────────────

    public function test_generates_correct_backup_code_count(): void
    {
        $codes = TotpEngine::generateBackupCodes(8);
        $this->assertCount(8, $codes);
    }

    public function test_backup_codes_are_unique(): void
    {
        $codes = TotpEngine::generateBackupCodes(8);
        $this->assertCount(8, array_unique($codes));
    }

    public function test_backup_code_format(): void
    {
        $codes = TotpEngine::generateBackupCodes(3);
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression(
                '/^[A-F0-9]{4}-[A-F0-9]{4}-[A-F0-9]{4}$/', $code,
                "كود احتياطي بتنسيق خاطئ: {$code}"
            );
        }
    }

    public function test_backup_code_hash_is_consistent(): void
    {
        $code  = 'ABCD-1234-EF56';
        $hash1 = TotpEngine::hashBackupCode($code);
        $hash2 = TotpEngine::hashBackupCode($code);
        $this->assertSame($hash1, $hash2);
    }

    public function test_backup_code_hash_case_insensitive(): void
    {
        $upper = TotpEngine::hashBackupCode('ABCD-1234-EF56');
        $lower = TotpEngine::hashBackupCode('abcd-1234-ef56');
        $this->assertSame($upper, $lower);
    }

    // ── OTP Auth URI ───────────────────────────────────

    public function test_otp_uri_format(): void
    {
        $secret = TotpEngine::generateSecret();
        $uri    = TotpEngine::getOtpAuthUri($secret, 'user@example.com', 'TestApp');
        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString($secret, $uri);
    }

    public function test_qr_url_contains_encoded_uri(): void
    {
        $secret = TotpEngine::generateSecret();
        $uri    = TotpEngine::getOtpAuthUri($secret, 'user@example.com');
        $qrUrl  = TotpEngine::getQrCodeUrl($uri);
        $this->assertStringContainsString('chart.googleapis.com', $qrUrl);
        $this->assertStringContainsString('cht=qr', $qrUrl);
    }
}
