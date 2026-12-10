<?php
namespace Ruya\Core;

// =====================================================
// core/Tenant.php — Tenant Isolation & Branding
// =====================================================
require_once __DIR__ . '/../app/Models/SubscriptionModel.php';

class Tenant {

    private static ?array $branding      = null;
    private static ?array $subscription  = null;
    private static ?int   $institutionId = null;

    /**
     * تهيئة الـ Tenant للجلسة الحالية — مع Cache
     * يُستدعى في أعلى صفحات المؤسسة
     */
    public static function init(int $instId): void {
        if (self::$institutionId === $instId && self::$branding !== null) return; // already init

        \Ruya\Tenant\TenantContext::assertOwns($instId, 'tenant.init');
        self::$institutionId = $instId;

        // Try cache first
        $cache    = class_exists('Ruya\\Cache\\CacheManager')
            ? \Ruya\Cache\CacheManager::getInstance() : null;
        $cacheKey = "tenant:{$instId}";

        if ($cache) {
            $cached = $cache->get($cacheKey);
            if ($cached !== null) {
                self::$branding     = $cached['branding'];
                self::$subscription = $cached['subscription'];
                return;
            }
        }

        $model = new SubscriptionModel();
        self::$branding     = $model->getBranding($instId);
        self::$subscription = $model->forInstitution($instId);

        // Cache for 5 minutes
        if ($cache) {
            $cache->set($cacheKey, [
                'branding'     => self::$branding,
                'subscription' => self::$subscription,
            ], 300);
        }

        // FIX M3: recordUsage → Queue Job لتجنب synchronous INSERT في كل request
        // نسبة 5% (1/20) محفوظة لكن عبر Queue لا DB مباشرة
        if (mt_rand(1, 20) === 1) {
            try {
                if (class_exists('Ruya\\Queue\\JobQueue')) {
                    \Ruya\Queue\JobQueue::dispatch(\Ruya\Queue\Jobs\RecordUsageJob::class, [
                        'institution_id' => $instId,
                        'timestamp'      => time(),
                    ]);
                } else {
                    // fallback إذا Queue غير متاحة
                    $model->recordUsage($instId);
                }
            } catch (\Throwable $e) {
                // صامتة — تسجيل الاستخدام ليس حرجاً
                Logger::debug('recordUsage dispatch failed', ['inst' => $instId]);
            }
        }
    }

    /**
     * إخراج CSS المخصص في الـ <head>
     */
    public static function injectBrandingCSS(): void {
        if (!self::$branding) return;
        $b = self::$branding;
        $nonce = Security::getNonce();
        echo "<style id=\"tenant-branding\" nonce=\"{$nonce}\">";
        echo ':root {';
        if ($b['primary_color']) echo '--primary:' . htmlspecialchars($b['primary_color']) . ';';
        if ($b['accent_color'])  echo '--accent:'  . htmlspecialchars($b['accent_color'])  . ';';
        if ($b['font_family'])   echo "--font-main:'" . htmlspecialchars($b['font_family']) . "',sans-serif;";
        echo '}';
        if ($b['custom_css']) {
            // تصفية خطرة: منع JS injection داخل CSS
            $css = preg_replace('/(javascript|expression|behavior|@import|url\s*\()/i', '', $b['custom_css']);
            echo $css;
        }
        echo '</style>';
        if ($b['font_family'] && $b['font_family'] !== 'Cairo') {
            $font = urlencode($b['font_family']);
            echo "<link rel='stylesheet' href='https://fonts.googleapis.com/css2?family={$font}:wght@400;600;700;900&display=swap'>";
        }
    }

    public static function getLogo(): ?string {
        return self::$branding['logo_url'] ?? null;
    }

    public static function getFooterText(): string {
        return self::$branding['footer_text'] ?? ('© ' . date('Y') . ' منصة رؤية التعليمية');
    }

    public static function getSupportEmail(): string {
        return self::$branding['support_email'] ?? APP_EMAIL;
    }

    /**
     * هل المؤسسة لديها الميزة؟ — مع cache من $subscription المحمّل
     */
    public static function hasFeature(string $feature): bool {
        if (!self::$institutionId) return false;

        // إذا كان الـ subscription محمّلاً — تحقق منه مباشرة بدون DB
        if (self::$subscription) {
            $features = json_decode(self::$subscription['features_json'] ?? '[]', true);
            if (is_array($features)) return in_array($feature, $features);
        }

        // Fallback: DB query
        $model = new SubscriptionModel();
        return $model->hasFeature(self::$institutionId, $feature);
    }

    /**
     * Invalidate tenant cache (call after branding update)
     */
    public static function invalidateCache(int $instId): void {
        if (class_exists('Ruya\\Cache\\CacheManager')) {
            \Ruya\Cache\CacheManager::getInstance()->forget("tenant:{$instId}");
        }
        self::$branding     = null;
        self::$subscription = null;
        self::$institutionId = null;
    }

    /**
     * تحقق من حد معين وأوقف التنفيذ إذا تجاوز
     */
    public static function enforceLimit(string $resource): void {
        if (!self::$institutionId) return;
        $model  = new SubscriptionModel();
        $result = $model->checkLimit(self::$institutionId, $resource);
        if (!$result['ok']) {
            http_response_code(402);
            include __DIR__ . '/../views/limit_exceeded.php';
            exit;
        }
    }

    /**
     * هل الاشتراك نشط؟
     */
    public static function isActive(): bool {
        if (!self::$institutionId) return false;
        $model = new SubscriptionModel();
        return $model->isActive(self::$institutionId);
    }

    /**
     * معلومات الاشتراك الحالي
     */
    public static function getSubscription(): ?array {
        return self::$subscription;
    }

    public static function getInstitutionId(): ?int {
        return self::$institutionId;
    }
}
