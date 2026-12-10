<?php
// =====================================================
// src/Auth/TotpEngine.php — TOTP Implementation
// RFC 6238 — بدون أي library خارجية
// يعمل مع Google Authenticator, Authy, Microsoft Auth
// =====================================================
namespace Ruya\Auth;

class TotpEngine
{
    private const BASE32_CHARS = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    private const DEFAULT_DIGITS = 6;
    private const DEFAULT_PERIOD = 30;
    private const WINDOW         = 1; // قبول ±1 فترة (tolerance)

    // ── Secret Generation ─────────────────────────────

    /**
     * توليد secret عشوائي آمن بصيغة Base32
     * 160 bit = 32 حرف Base32
     */
    public static function generateSecret(int $bytes = 20): string
    {
        $random = random_bytes($bytes);
        return self::base32Encode($random);
    }

    // ── OTP Generation ────────────────────────────────

    /**
     * توليد OTP للوقت الحالي
     */
    public static function generateOtp(
        string $secret,
        ?int   $timestamp = null,
        int    $digits    = self::DEFAULT_DIGITS,
        int    $period    = self::DEFAULT_PERIOD
    ): string {
        $timestamp ??= time();
        $counter     = (int)floor($timestamp / $period);
        return self::hotp($secret, $counter, $digits);
    }

    // ── Verification ──────────────────────────────────

    /**
     * التحقق من كود المستخدم مع tolerance window
     */
    public static function verify(
        string $secret,
        string $code,
        int    $digits = self::DEFAULT_DIGITS,
        int    $period = self::DEFAULT_PERIOD
    ): bool {
        // تنظيف الكود
        $code = preg_replace('/\s+/', '', $code);
        if (!ctype_digit($code) || strlen($code) !== $digits) return false;

        $now = time();

        // نختبر الفترة الحالية + فترة قبلها + فترة بعدها
        for ($offset = -self::WINDOW; $offset <= self::WINDOW; $offset++) {
            $counter  = (int)floor(($now + $offset * $period) / $period);
            $expected = self::hotp($secret, $counter, $digits);
            if (hash_equals($expected, $code)) return true;
        }

        return false;
    }

    // ── QR Code URL ───────────────────────────────────

    /**
     * توليد otpauth:// URI للـ QR code
     * يمكن تحويله لـ QR باستخدام أي library أو Google Charts API
     */
    public static function getOtpAuthUri(
        string $secret,
        string $accountName,
        string $issuer    = 'رؤية',
        int    $digits    = self::DEFAULT_DIGITS,
        int    $period    = self::DEFAULT_PERIOD
    ): string {
        $params = http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => $digits,
            'period' => $period,
        ]);

        return sprintf(
            'otpauth://totp/%s:%s?%s',
            rawurlencode($issuer),
            rawurlencode($accountName),
            $params
        );
    }

    /**
     * QR Code image URL (Google Charts — لا تُرسل بيانات حساسة)
     * البديل الأفضل: توليد QR محلياً
     */
    public static function getQrCodeUrl(string $otpUri, int $size = 200): string
    {
        return 'https://chart.googleapis.com/chart?chs=' . $size . 'x' . $size
            . '&chld=M|0&cht=qr&chl=' . rawurlencode($otpUri);
    }

    // ── Backup Codes ──────────────────────────────────

    /**
     * توليد 8 backup codes — كل كود يُستخدم مرة واحدة
     */
    public static function generateBackupCodes(int $count = 8): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            // XXXX-XXXX-XXXX format
            $raw    = strtoupper(bin2hex(random_bytes(6)));
            $codes[] = implode('-', str_split($raw, 4));
        }
        return $codes;
    }

    /**
     * hash كود للتخزين الآمن
     */
    public static function hashBackupCode(string $code): string
    {
        return hash('sha256', strtoupper(str_replace('-', '', $code)));
    }

    // ── HOTP (RFC 4226) ───────────────────────────────

    private static function hotp(string $secret, int $counter, int $digits): string
    {
        $key     = self::base32Decode($secret);
        $message = pack('J', $counter);  // big-endian 64-bit
        $hash    = hash_hmac('sha1', $message, $key, true);

        // Dynamic truncation
        $offset = ord($hash[19]) & 0x0f;
        $code   = (
            ((ord($hash[$offset])     & 0x7f) << 24)
          | ((ord($hash[$offset + 1]) & 0xff) << 16)
          | ((ord($hash[$offset + 2]) & 0xff) << 8)
          |  (ord($hash[$offset + 3]) & 0xff)
        ) % (10 ** $digits);

        return str_pad((string)$code, $digits, '0', STR_PAD_LEFT);
    }

    // ── Base32 ────────────────────────────────────────

    public static function base32Encode(string $data): string
    {
        $output = '';
        $buffer = 0;
        $bitsLeft = 0;

        foreach (unpack('C*', $data) ?: [] as $byte) {
            $buffer = ($buffer << 8) | $byte;
            $bitsLeft += 8;

            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $output .= self::BASE32_CHARS[($buffer >> $bitsLeft) & 0x1f];
            }

            // Retain only unconsumed bits to keep the buffer bounded.
            $buffer &= (1 << $bitsLeft) - 1;
        }

        if ($bitsLeft > 0) {
            $output .= self::BASE32_CHARS[($buffer << (5 - $bitsLeft)) & 0x1f];
        }

        return $output . str_repeat('=', (8 - strlen($output) % 8) % 8);
    }

    public static function base32Decode(string $data): string
    {
        $data = strtoupper($data);
        if ($data === '') return '';

        // RFC 4648 permits padding only at the end and only in valid lengths.
        if (!preg_match('/^[A-Z2-7]*={0,6}$/D', $data)) {
            throw new \\InvalidArgumentException('Invalid Base32 alphabet or padding');
        }

        $unpadded = rtrim($data, '=');
        $padding = strlen($data) - strlen($unpadded);
        $remainder = strlen($unpadded) % 8;
        $validRemainders = [0, 2, 4, 5, 7];
        if (!in_array($remainder, $validRemainders, true)) {
            throw new \\InvalidArgumentException('Invalid Base32 encoded length');
        }

        $expectedPadding = [0 => 0, 2 => 6, 4 => 4, 5 => 3, 7 => 1][$remainder];
        if ($padding !== 0 && ($padding !== $expectedPadding || strlen($data) % 8 !== 0)) {
            throw new \\InvalidArgumentException('Invalid Base32 padding');
        }

        $charMap = array_flip(str_split(self::BASE32_CHARS));
        $output = '';
        $buffer = 0;
        $bitsLeft = 0;

        foreach (str_split($unpadded) as $char) {
            $buffer = ($buffer << 5) | $charMap[$char];
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xff);
                $buffer &= (1 << $bitsLeft) - 1;
            }
        }

        // Unused trailing bits must be zero for canonical Base32.
        if ($bitsLeft > 0 && $buffer !== 0) {
            throw new \\InvalidArgumentException('Non-zero trailing Base32 padding bits');
        }

        return $output;
    }}
