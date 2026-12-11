<?php
// =====================================================
// app/Services/MfaService.php — 2FA Business Logic
// =====================================================
namespace Ruya\App\Services;

use Ruya\Auth\TotpEngine;
use Ruya\Core\{Database, Logger};

class MfaService
{
    private Database $db;

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    // ── Setup Flow ────────────────────────────────────

    /**
     * الخطوة 1: توليد secret جديد وإعادة QR URI
     * (لم يُفعَّل بعد — يحتاج تأكيد OTP أولاً)
     */
    public function initSetup(int $userId, string $email): array
    {
        // احذف أي setup قديم غير مؤكَّد
        $this->db->query(
            "DELETE FROM user_mfa_secrets WHERE user_id = ? AND confirmed_at IS NULL",
            'i', $userId
        );

        $secret  = TotpEngine::generateSecret();
        $appName = defined('APP_NAME') ? APP_NAME : 'Ruya';

        $this->db->query(
            "INSERT INTO user_mfa_secrets (user_id, secret)
             VALUES (?, ?)
             ON CONFLICT (user_id) DO UPDATE SET secret = EXCLUDED.secret, confirmed_at = NULL",
            'is', $userId, $secret
        );

        $uri = TotpEngine::getOtpAuthUri($secret, $email, $appName);

        return [
            'secret'      => $secret,
            'otp_uri'     => $uri,
            'qr_url'      => TotpEngine::getQrCodeUrl($uri),
            'manual_entry'=> $secret,
        ];
    }

    /**
     * الخطوة 2: تأكيد الـ secret بكود صالح → تفعيل 2FA
     */
    public function confirmSetup(int $userId, string $code): array
    {
        $row = $this->db->fetchOne(
            "SELECT secret FROM user_mfa_secrets WHERE user_id = ? AND confirmed_at IS NULL",
            'i', $userId
        );

        if (!$row) {
            return ['success' => false, 'error' => 'لا يوجد setup قيد الانتظار'];
        }

        if (!TotpEngine::verify($row['secret'], $code)) {
            return ['success' => false, 'error' => 'الكود غير صحيح'];
        }

        // تأكيد الـ secret وتفعيل 2FA
        $this->db->transaction(function () use ($userId) {
            $this->db->query(
                "UPDATE user_mfa_secrets SET confirmed_at = NOW() WHERE user_id = ?",
                'i', $userId
            );
            $this->db->query(
                "UPDATE users SET mfa_enabled = TRUE, mfa_verified_at = NOW() WHERE user_id = ?",
                'i', $userId
            );
        });

        // توليد backup codes
        $codes       = TotpEngine::generateBackupCodes(8);
        $this->storeBackupCodes($userId, $codes);

        AuditService::log('mfa.enabled', 'users', $userId);
        Logger::info('2FA enabled', ['user_id' => $userId]);

        return ['success' => true, 'backup_codes' => $codes];
    }

    /**
     * تعطيل 2FA (يتطلب كلمة مرور)
     */
    public function disable(int $userId, string $password): array
    {
        $user = $this->db->fetchOne(
            "SELECT password FROM users WHERE user_id = ? AND mfa_enabled = TRUE",
            'i', $userId
        );

        if (!$user) {
            return ['success' => false, 'error' => '2FA غير مفعَّل'];
        }
        if (!password_verify($password, $user['password'])) {
            return ['success' => false, 'error' => 'كلمة المرور غير صحيحة'];
        }

        $this->db->transaction(function () use ($userId) {
            $this->db->query("DELETE FROM user_mfa_secrets WHERE user_id = ?", 'i', $userId);
            $this->db->query("DELETE FROM user_mfa_backup_codes WHERE user_id = ?", 'i', $userId);
            $this->db->query(
                "UPDATE users SET mfa_enabled = FALSE, mfa_verified_at = NULL WHERE user_id = ?",
                'i', $userId
            );
        });

        AuditService::log('mfa.disabled', 'users', $userId, null, null, 'warning');
        return ['success' => true];
    }

    // ── Verification Flow ─────────────────────────────

    /**
     * التحقق من OTP أثناء تسجيل الدخول
     */
    public function verifyOtp(int $userId, string $code): bool
    {
        $row = $this->db->fetchOne(
            "SELECT secret FROM user_mfa_secrets WHERE user_id = ? AND confirmed_at IS NOT NULL",
            'i', $userId
        );

        if (!$row) return false;

        $valid = TotpEngine::verify($row['secret'], $code);

        if ($valid) {
            AuditService::log('mfa.otp_success', 'users', $userId);
        } else {
            AuditService::log('mfa.otp_failed', 'users', $userId, null, null, 'warning');
        }

        return $valid;
    }

    /**
     * التحقق من Backup Code (يُستخدم مرة واحدة)
     */
    public function verifyBackupCode(int $userId, string $rawCode): bool
    {
        $hash = TotpEngine::hashBackupCode($rawCode);

        $row = $this->db->fetchOne(
            "SELECT code_id FROM user_mfa_backup_codes
             WHERE user_id = ? AND code_hash = ? AND used_at IS NULL",
            'is', $userId, $hash
        );

        if (!$row) return false;

        // تعليم الكود كمستخدم
        $this->db->query(
            "UPDATE user_mfa_backup_codes SET used_at = NOW() WHERE code_id = ?",
            'i', $row['code_id']
        );

        AuditService::log('mfa.backup_code_used', 'users', $userId, null, null, 'warning');
        Logger::warning('2FA backup code used', ['user_id' => $userId]);

        return true;
    }

    // ── Pending Sessions ──────────────────────────────

    /**
     * بعد نجاح كلمة المرور → إنشاء pending session لـ 2FA
     */
    public function createPendingSession(int $userId): string
    {
        // تنظيف الجلسات المنتهية أولاً
        $this->db->query(
            "DELETE FROM mfa_pending_sessions WHERE expires_at < NOW()"
        );

        $token = bin2hex(random_bytes(32));

        $this->db->query(
            "INSERT INTO mfa_pending_sessions (session_token, user_id, ip_address)
             VALUES (?, ?, ?::inet)
             ON CONFLICT DO NOTHING",
            'sis', $token, $userId, $_SERVER['REMOTE_ADDR'] ?? null
        );

        return $token;
    }

    /**
     * التحقق من pending session وإعادة user_id
     */
    public function resolvePendingSession(string $token): ?int
    {
        $row = $this->db->fetchOne(
            "DELETE FROM mfa_pending_sessions
             WHERE session_token = ? AND expires_at > NOW()
             RETURNING user_id",
            's', $token
        );

        return $row ? (int)$row['user_id'] : null;
    }

    /**
     * هل المستخدم يملك 2FA مفعَّل؟
     */
    public function isEnabled(int $userId): bool
    {
        $row = \\Ruya\\Core\\AuthDatabase::fetchOne(
            "SELECT mfa_enabled FROM users WHERE user_id = ?", 'i', $userId
        );
        return (bool)($row['mfa_enabled'] ?? false);
    }

    /**
     * إعادة توليد Backup Codes (تحذف القديمة)
     */
    public function regenerateBackupCodes(int $userId): array
    {
        $this->db->query(
            "DELETE FROM user_mfa_backup_codes WHERE user_id = ?", 'i', $userId
        );
        $codes = TotpEngine::generateBackupCodes(8);
        $this->storeBackupCodes($userId, $codes);
        AuditService::log('mfa.backup_codes_regenerated', 'users', $userId, null, null, 'warning');
        return $codes;
    }

    // ── Private ───────────────────────────────────────

    private function storeBackupCodes(int $userId, array $codes): void
    {
        $this->db->query(
            "DELETE FROM user_mfa_backup_codes WHERE user_id = ?", 'i', $userId
        );
        foreach ($codes as $code) {
            $this->db->query(
                "INSERT INTO user_mfa_backup_codes (user_id, code_hash) VALUES (?, ?)",
                'is', $userId, TotpEngine::hashBackupCode($code)
            );
        }
    }
}
