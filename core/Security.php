<?php
namespace Ruya\Core;

// =====================================================
// core/Security.php — أدوات الأمان المركزية
// =====================================================

class Security {

    // ===================================================
    // HTTP Security Headers
    // ===================================================

    // ===================================================
    // Nonce — يُولَّد مرة واحدة لكل request
    // ===================================================

    private static string $nonce = '';

    /**
     * يُولِّد nonce عشوائي (base64، 18 بايت = 24 حرف)
     * يجب استدعاؤه قبل أي output
     */
    public static function generateNonce(): string {
        if (self::$nonce === '') {
            self::$nonce = base64_encode(random_bytes(18));
        }
        return self::$nonce;
    }

    /**
     * يُعيد nonce الحالي — للاستخدام في القوالب
     * مثال: <script nonce="<?= Security::getNonce() ?>">
     */
    public static function getNonce(): string {
        return self::$nonce;
    }

    public static function setSecurityHeaders(): void {
        // توليد nonce أولاً — قبل إرسال أي header
        $nonce = self::generateNonce();

        // منع Clickjacking
        header('X-Frame-Options: DENY');
        // منع MIME sniffing
        header('X-Content-Type-Options: nosniff');
        // منع XSS في المتصفحات القديمة
        header('X-XSS-Protection: 1; mode=block');
        // إخفاء معلومات السيرفر
        header_remove('X-Powered-By');
        header_remove('Server');
        // Content Security Policy — كاملة ومشددة
        $cspReport = defined('APP_CSP_REPORT_URI') ? " report-uri " . APP_CSP_REPORT_URI : '';
        header(implode('', [
            "Content-Security-Policy: ",
            "default-src 'self'; ",
            "script-src 'self' 'nonce-{$nonce}' https://cdnjs.cloudflare.com; ",
            "style-src 'self' 'nonce-{$nonce}' https://fonts.googleapis.com; ",
            "font-src 'self' https://fonts.gstatic.com; ",
            "img-src 'self' data: blob:; ",
            "object-src 'none'; ",          // منع Flash/plugins
            "base-uri 'self'; ",            // منع base tag hijacking
            "form-action 'self'; ",         // منع POST hijacking
            "frame-ancestors 'none'; ",     // منع clickjacking (أقوى من X-Frame-Options)
            "upgrade-insecure-requests;",   // ترقية HTTP → HTTPS تلقائياً
            $cspReport,
        ]));
        // HSTS — فقط في HTTPS
        if (defined('APP_HTTPS') && APP_HTTPS) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
        }
        // Referrer Policy
        header('Referrer-Policy: strict-origin-when-cross-origin');
        // Permissions Policy
        header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    }

    // ===================================================
    // Session Fingerprinting — منع Session Hijacking
    // ===================================================

    public static function generateFingerprint(): string {
        $secret = defined('API_SECRET') ? API_SECRET : 'ruya_fp_salt';
        return hash('sha256',
            $secret .
            ($_SERVER['HTTP_USER_AGENT'] ?? '') .
            ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '') .
            // أول 3 أوكتيت من IP (مرونة لـ mobile NAT)
            implode('.', array_slice(explode('.', RateLimiter::getClientIp()), 0, 3))
        );
    }

    public static function storeFingerprint(): void {
        $_SESSION['_fp'] = self::generateFingerprint();
    }

    public static function validateFingerprint(): bool {
        if (empty($_SESSION['_fp'])) return false;
        return hash_equals($_SESSION['_fp'], self::generateFingerprint());
    }

    // ===================================================
    // File Upload Validation — بالـ Magic Bytes الحقيقية
    // ===================================================

    private static array $magicBytes = [
        // Images
        'jpg'  => ["\xFF\xD8\xFF"],
        'jpeg' => ["\xFF\xD8\xFF"],
        'png'  => ["\x89\x50\x4E\x47\x0D\x0A\x1A\x0A"],
        'gif'  => ["\x47\x49\x46\x38\x37\x61", "\x47\x49\x46\x38\x39\x61"],
        'webp' => ["RIFF"],
        // Documents
        'pdf'  => ["\x25\x50\x44\x46"],
        'doc'  => ["\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"],
        'docx' => ["\x50\x4B\x03\x04"],
        // Video
        'mp4'  => ["\x00\x00\x00", "ftyp"],
        'webm' => ["\x1A\x45\xDF\xA3"],
    ];

    /**

    /**
     * توليد اسم ملف آمن
     */
    /**
     * توليد اسم ملف آمن عشوائي
     * يحجب الامتدادات الخطرة ويُعيد امتداداً آمناً بديلاً
     */
    public static function safeFilename(string $ext): string {
        // امتدادات محجوبة بالكامل
        $blocked = [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar',
            'exe', 'sh', 'bash', 'bat', 'cmd', 'ps1', 'py', 'rb', 'pl',
            'cgi', 'asp', 'aspx', 'jsp', 'jspx', 'cfm', 'htaccess', 'htpasswd',
        ];

        $ext  = strtolower(trim($ext, '. '));
        $ext  = preg_replace('/[^a-z0-9]/', '', $ext); // حروف وأرقام فقط

        // إذا كان الامتداد خطيراً → استبدله بـ .bin
        if (in_array($ext, $blocked) || empty($ext)) {
            $ext = 'bin';
        }

        return bin2hex(random_bytes(16)) . '.' . $ext;
    }

    /**
     * التحقق من نوع الملف MIME — يُستخدم في upload validation
     */
    public static function validateMimeType(string $filePath, array $allowedMimes): bool {
        if (!function_exists('finfo_open')) return true; // fallback: skip
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $filePath);
        finfo_close($finfo);
        return in_array($mime, $allowedMimes);
    }

    /**
     * فحص كامل للملف المرفوع — يُعيد array من الأخطاء أو []
     */
    public static function validateUpload(array $file, array $options = []): array {
        $errors   = [];
        $maxSize  = $options['max_size'] ?? 10 * 1024 * 1024; // 10MB default
        $allowed  = $options['extensions'] ?? ['jpg','jpeg','png','gif','webp','pdf','doc','docx','xlsx','mp4'];
        $allowedM = $options['mimes'] ?? [];

        if (!isset($file['tmp_name']) || $file['error'] !== UPLOAD_ERR_OK) {
            $errors[] = 'خطأ في رفع الملف (كود: ' . ($file['error'] ?? 'unknown') . ')';
            return $errors;
        }

        if ($file['size'] > $maxSize) {
            $errors[] = 'حجم الملف يتجاوز الحد المسموح (' . round($maxSize/1024/1024, 1) . ' MB)';
        }

        $ext = strtolower(pathinfo($file['name'] ?? '', PATHINFO_EXTENSION));
        if (!in_array($ext, $allowed)) {
            $errors[] = 'نوع الملف غير مسموح: ' . $ext;
        }

        // MIME check
        if ($allowedM && !self::validateMimeType($file['tmp_name'], $allowedM)) {
            $errors[] = 'نوع MIME الفعلي للملف غير متطابق مع الامتداد';
        }

        // منع PHP code injection في الصور
        if (in_array($ext, ['jpg','jpeg','png','gif'])) {
            $content = file_get_contents($file['tmp_name'], false, null, 0, 512);
            if ($content && preg_match('/<\?php|<\?=/i', $content)) {
                $errors[] = 'الملف يحتوي على كود خطير';
            }
        }

        return $errors;
    }

    // ===================================================
    // Input Sanitization
    // ===================================================

    /**
     * sanitizeString — للتخزين في DB (بدون HTML encoding)
     * يُزيل: null bytes، tags خطرة، يُقلّص الطول
     * لا يُطبّق htmlspecialchars هنا — يُطبَّق عند العرض فقط
     */
    public static function sanitizeString(string $input, int $maxLen = 255): string {
        $input = str_replace("\x00", '', $input);        // null bytes
        $input = strip_tags($input);                      // HTML/script tags
        $input = preg_replace('/[\x00-\x1F\x7F]/', '', $input); // control chars, including CR/LF header separators
        $input = trim($input);
        return mb_substr($input, 0, $maxLen, 'UTF-8');
    }

    /**
     * escapeHtml — للعرض في HTML (يُستخدم في الـ Views)
     * يُعادل e() في Laravel
     */
    public static function e(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * sanitizeHtml — للنصوص التي تسمح بـ HTML محدود (مثل وصف الكورس)
     * يسمح فقط بـ: b, i, u, p, br, ul, ol, li, a (بدون href خطير), strong, em
     */
    public static function sanitizeHtml(string $input, int $maxLen = 10000): string {
        $allowed  = '<b><i><u><p><br><ul><ol><li><strong><em>';
        $stripped = strip_tags($input, $allowed);
        // منع href خطير في الـ <a> tags
        $stripped = preg_replace('/href\s*=\s*["\']?javascript:/i', 'href="#"', $stripped);
        $stripped = preg_replace('/on\w+\s*=/i', 'data-blocked=', $stripped);
        return mb_substr(trim($stripped), 0, $maxLen, 'UTF-8');
    }

    public static function sanitizeInt(mixed $input): int {
        return (int) filter_var($input, FILTER_SANITIZE_NUMBER_INT);
    }

    // ===================================================
    // Password Strength Validation
    // ===================================================

    /**
     * Get or create the per-session CSRF token.
     */
    public static function csrfToken(): string {
        if (empty($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['_csrf_token'];
    }

    /**
     * Verify a submitted CSRF token using constant-time comparison.
     */
    public static function verifyCsrf(?string $token): bool {
        $known = $_SESSION['_csrf_token'] ?? '';
        return is_string($known) && $known !== ''
            && is_string($token) && $token !== ''
            && hash_equals($known, $token);
    }

    public static function validatePassword(string $password): array {
        $errors = [];
        if (strlen($password) < 8) {
            $errors[] = 'كلمة المرور يجب أن تكون 8 أحرف على الأقل';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'يجب أن تحتوي على حرف كبير واحد على الأقل';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'يجب أن تحتوي على حرف صغير واحد على الأقل';
        }
        if (!preg_match('/[0-9]/', $password)) {
            $errors[] = 'يجب أن تحتوي على رقم واحد على الأقل';
        }
        // كلمات مرور شائعة
        $common = ['password','123456','12345678','password1','qwerty123'];
        if (in_array(strtolower($password), $common)) {
            $errors[] = 'كلمة المرور شائعة جداً، اختر كلمة مرور أقوى';
        }
        return $errors;
    }
}
