<?php
namespace Ruya\Upload;

/**
 * FileUpload — Unified, secure file upload handler
 *
 * استخدام:
 *   $upload = FileUpload::make('avatar', ['jpg','png','webp'], 2 * 1024 * 1024);
 *   if ($upload->isValid()) {
 *       $path = $upload->store('avatars');
 *   }
 */
class FileUpload
{
    private array  $file;
    private array  $errors    = [];
    private array  $allowedExts;
    private array  $allowedMimes;
    private int    $maxSize;
    private string $storagePath;
    private string $tenantPrefix = '';

    /**
     * @var (callable(string,int,float):ClamAvScanner)|null
     * نقطة حقن للاختبارات فقط.
     */
    private static $scannerFactory = null;

    // Allowed MIME types per extension group
    private const MIME_MAP = [
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'gif'  => 'image/gif',
        'webp' => 'image/webp',
        'pdf'  => 'application/pdf',
        'doc'  => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xls'  => 'application/vnd.ms-excel',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'mp4'  => 'video/mp4',
        'mp3'  => 'audio/mpeg',
        'zip'  => 'application/zip',
        'txt'  => 'text/plain',
        'csv'  => 'text/csv',
    ];

    // Never allow these regardless of config
    private const BLOCKED_EXTS = [
        'php','php3','php4','php5','php7','php8','phtml','phar',
        'exe','sh','bash','bat','cmd','ps1','py','rb','pl',
        'cgi','asp','aspx','jsp','jspx','cfm','htaccess','htpasswd',
        'svg',  // XSS via SVG
        'xml',  // XXE
        'html', 'htm', // Stored XSS
        'shtml', // SSI injection
        'swf',   // Flash
    ];

    // PHASE 4: Magic Bytes signatures للملفات المسموح بها
    private const MAGIC_SIGNATURES = [
        'jpg'  => ["\xFF\xD8\xFF"],
        'jpeg' => ["\xFF\xD8\xFF"],
        'png'  => ["\x89PNG\r\n\x1a\n"],
        'gif'  => ["GIF87a", "GIF89a"],
        'webp' => ["RIFF"],    // RIFF....WEBP
        'pdf'  => ["%PDF-"],
        'zip'  => ["PK\x03\x04", "PK\x05\x06"],
        'mp4'  => ["\x00\x00\x00\x18ftyp", "\x00\x00\x00\x1Cftyp"],
    ];

    // PHASE 4: Magic bytes للملفات الخطيرة — رفض بغض النظر عن الامتداد
    private const BLOCKED_MAGIC = [
        "\x7fELF",           // ELF executable (Linux)
        "MZ",                 // PE executable (Windows)
        "\xCA\xFE\xBA\xBE", // Java .class / Mach-O
        "\xFE\xED\xFA\xCE", // Mach-O 32-bit
        "\xFE\xED\xFA\xCF", // Mach-O 64-bit
        "#!",                 // Shebang
        "<?php",              // PHP
        "<?=",                // PHP short tag
        "<script",            // JavaScript
        // ZIP signatures are validated against the declared extension/MIME below;
        // office documents (docx/xlsx/pptx) are ZIP containers too.
    ];

    private function __construct(
        array  $file,
        array  $allowedExts  = ['jpg','jpeg','png','webp','pdf'],
        int    $maxSize      = 5 * 1024 * 1024, // 5MB
        array  $allowedMimes = []
    ) {
        $this->file         = $file;
        $this->allowedExts  = array_map('strtolower', $allowedExts);
        $this->maxSize      = $maxSize;
        $this->storagePath  = defined('UPLOAD_DIR')
            ? rtrim(UPLOAD_DIR, '/')
            : (defined('RUYA_ROOT') ? RUYA_ROOT . '/storage/uploads' : '/tmp');

        // Build allowed mimes from ext map if not explicitly provided
        $this->allowedMimes = $allowedMimes ?: array_filter(
            array_map(fn($e) => self::MIME_MAP[$e] ?? null, $this->allowedExts)
        );

        $this->validate();
    }

    // ── Factory ──────────────────────────────────────

    public static function make(
        string $fieldName,
        array  $allowedExts = ['jpg','jpeg','png','webp','pdf'],
        int    $maxSize     = 5 * 1024 * 1024
    ): self {
        $file = $_FILES[$fieldName] ?? ['error' => UPLOAD_ERR_NO_FILE];
        return new self($file, $allowedExts, $maxSize);
    }

    public static function fromArray(array $file, array $allowedExts = ['jpg','jpeg','png'], int $maxSize = 5 * 1024 * 1024): self
    {
        return new self($file, $allowedExts, $maxSize);
    }

    // ── Validation ───────────────────────────────────

    private function validate(): void
    {
        // 1. Upload error
        if (!isset($this->file['tmp_name'])) {
            $this->errors[] = 'لم يُرسل أي ملف';
            return;
        }

        $err = $this->file['error'] ?? UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK) {
            $this->errors[] = $this->uploadErrorMessage($err);
            return;
        }

        // 3. File size
        if ($this->file['size'] > $this->maxSize) {
            $this->errors[] = sprintf('حجم الملف (%s) يتجاوز الحد المسموح (%s)',
                $this->formatSize($this->file['size']),
                $this->formatSize($this->maxSize)
            );
        }

        // 4. Extension check
        $ext = strtolower(pathinfo($this->file['name'] ?? '', PATHINFO_EXTENSION));
        if (in_array($ext, self::BLOCKED_EXTS)) {
            $this->errors[] = "امتداد الملف '.{$ext}' محجوب لأسباب أمنية";
            return;
        }
        if (!in_array($ext, $this->allowedExts)) {
            $this->errors[] = "نوع الملف '.{$ext}' غير مسموح. الأنواع المقبولة: " . implode(', ', $this->allowedExts);
            return;
        }

        // Verify upload provenance before reading or inspecting the temporary file.
        // Metadata-only checks above are safe and allow precise rejection reasons.
        if (!is_uploaded_file($this->file['tmp_name'])) {
            $this->errors[] = 'ملف غير صالح';
            return;
        }

        // 5. MIME type check (real content, not just extension) — fail-closed
        if (extension_loaded('fileinfo')) {
            $finfo    = finfo_open(FILEINFO_MIME_TYPE);
            $realMime = finfo_file($finfo, $this->file['tmp_name']);
            finfo_close($finfo);

            if ($this->allowedMimes && !in_array($realMime, $this->allowedMimes)) {
                $this->errors[] = "محتوى الملف ({$realMime}) لا يتطابق مع الامتداد '.{$ext}'";
                return;
            }
            // رفض MIME types الخطيرة بغض النظر عن allowedMimes
            $blockedMimes = [
                'application/x-php', 'text/x-php', 'application/x-httpd-php',
                'application/x-sh', 'text/x-sh', 'application/x-executable',
                'application/x-elf', 'application/x-msdownload',
            ];
            if (in_array($realMime, $blockedMimes, true)) {
                $this->errors[] = "نوع محتوى الملف ({$realMime}) مرفوض لأسباب أمنية";
                return;
            }
        } else {
            // fileinfo غير متاح: fallback — فحص magic bytes يدوياً
            $header = file_get_contents($this->file['tmp_name'], false, null, 0, 8) ?: '';
            // رفض ELF binaries وPE executables وshell scripts
            $magicBlocked = [
                "\x7fELF",         // Linux ELF executable
                "MZ",              // Windows PE executable
                "#!/",             // shebang
                "#!",              // shebang variant
            ];
            foreach ($magicBlocked as $sig) {
                if (str_starts_with($header, $sig)) {
                    $this->errors[] = 'الملف يبدو أنه ملف تنفيذي — مرفوض';
                    return;
                }
            }
        }

        // 6. PHASE 4: Double Extension Detection (file.php.jpg)
        $originalName = $this->file['name'] ?? '';
        $allParts = explode('.', $originalName);
        if (count($allParts) > 2) {
            foreach ($allParts as $part) {
                if (in_array(strtolower($part), self::BLOCKED_EXTS)) {
                    $this->errors[] = "اسم الملف يحتوي على امتداد مشبوه: .{$part}";
                    return;
                }
            }
        }

        // 7. PHASE 4: Magic Number Validation
        $this->validateMagicBytes($ext);
        if ($this->errors) return;

        // 8. PHASE 4: PDF Signature Validation
        if ($ext === 'pdf') {
            $this->validatePdfSignature();
            if ($this->errors) return;
        }

        // 9. Image-specific: check for embedded PHP code + Polyglot detection
        if (in_array($ext, ['jpg','jpeg','png','gif','webp'])) {
            $header = file_get_contents($this->file['tmp_name'], false, null, 0, 512);
            if ($header && preg_match('/<\?php|<\?=/i', $header)) {
                $this->errors[] = 'الملف يحتوي على كود خطير';
                return;
            }

            // PHASE 4: Polyglot Detection — صور تحمل PDF أو ZIP header
            if ($header) {
                $polyglotSigs = ["%PDF-", "PK\x03\x04", "MZ", "\x7fELF"];
                foreach ($polyglotSigs as $sig) {
                    if (str_contains($header, $sig)) {
                        $this->errors[] = 'الملف يبدو أنه ملف مركّب (Polyglot) — مرفوض';
                        return;
                    }
                }
            }

            // PHASE 4: getimagesize() للتحقق أنه صورة حقيقية
            if (extension_loaded('gd')) {
                $imgInfo = @getimagesize($this->file['tmp_name']);
                if ($imgInfo === false) {
                    $this->errors[] = 'الملف ليس صورة صالحة';
                    return;
                }
            }
        }

        // 10. PHASE 4: Antivirus Scan Hook (قابل للتخصيص)
        $this->runAntivirusScan();
    }

    /**
     * PHASE 4: Magic Number Validation
     * يتحقق أن بداية الملف تتطابق مع امتداده.
     */
    private function validateMagicBytes(string $ext): void
    {
        // تحقق من blocked magic bytes أولاً (بغض النظر عن الامتداد)
        $header = file_get_contents($this->file['tmp_name'], false, null, 0, 16);
        if ($header === false) {
            $this->errors[] = 'تعذّر قراءة الملف';
            return;
        }

        foreach (self::BLOCKED_MAGIC as $sig) {
            if (str_starts_with($header, $sig)) {
                $this->errors[] = "محتوى الملف خطير ومرفوض ({$sig})";
                return;
            }
        }

        // تحقق من Magic signature للامتداد
        if (!isset(self::MAGIC_SIGNATURES[$ext])) return; // لا نعرف signature → نعتمد على MIME

        foreach (self::MAGIC_SIGNATURES[$ext] as $sig) {
            if (str_starts_with($header, $sig)) return; // valid!
        }

        // WEBP: خاصية إضافية — يحتاج RIFF....WEBP
        if ($ext === 'webp' && str_starts_with($header, 'RIFF')) {
            $webpSig = substr($header, 8, 4);
            if ($webpSig === 'WEBP') return;
        }

        $this->errors[] = "Magic bytes للملف لا تتطابق مع الامتداد '.{$ext}'";
    }

    /**
     * PHASE 4: PDF Signature Validation
     * يتحقق أن الـ PDF ليس مرفق بـ JavaScript أو JavaScript خفي.
     */
    private function validatePdfSignature(): void
    {
        $content = file_get_contents($this->file['tmp_name'], false, null, 0, 4096);
        if ($content === false) return;

        // PDF يجب أن يبدأ بـ %PDF-
        if (!str_starts_with($content, '%PDF-')) {
            $this->errors[] = 'الملف لا يحمل توقيع PDF صالح';
            return;
        }

        // فحص JavaScript مضمّن في PDF (CVE-2019-17597 pattern)
        if (preg_match('/\/JS\s*[\(<]/i', $content) ||
            preg_match('/\/JavaScript\s*[\(<]/i', $content)) {
            $this->errors[] = 'الـ PDF يحتوي على JavaScript — مرفوض';
        }
    }

    /**
     * PHASE 4 → v18: Antivirus Scan — تكامل حقيقي مع clamd
     *
     * يتحدث مع ClamAV daemon عبر TCP (بروتوكول INSTREAM) بدل استدعاء
     * clamscan CLI لكل ملف — clamscan يُعيد تحميل قاعدة الفيروسات كاملة
     * في كل استدعاء، وغير مثبَّت أصلاً في الـ Docker image فكان
     * الفحص القديم يمر بصمت دون تنفيذ أي شيء.
     *
     * fail-closed افتراضياً: إن تعذّر الوصول لـ clamd وCLAMAV_ENABLED=true،
     * يُرفض الملف بدل السماح بمروره بصمت.
     */
    private function runAntivirusScan(): void
    {
        $clamEnabled = filter_var(
            $_ENV['CLAMAV_ENABLED'] ?? getenv('CLAMAV_ENABLED') ?: false,
            FILTER_VALIDATE_BOOLEAN
        );
        if (!$clamEnabled) return;

        $failClosed = filter_var(
            $_ENV['CLAMAV_FAIL_CLOSED'] ?? getenv('CLAMAV_FAIL_CLOSED') ?: true,
            FILTER_VALIDATE_BOOLEAN
        );

        $host    = (string)($_ENV['CLAMAV_HOST'] ?? getenv('CLAMAV_HOST') ?: 'clamav');
        $port    = (int)($_ENV['CLAMAV_PORT'] ?? getenv('CLAMAV_PORT') ?: 3310);
        $timeout = (float)($_ENV['CLAMAV_TIMEOUT'] ?? getenv('CLAMAV_TIMEOUT') ?: 10);

        $scanner = self::$scannerFactory
            ? (self::$scannerFactory)($host, $port, $timeout)
            : new ClamAvScanner($host, $port, $timeout);

        $result = $scanner->scanFile($this->file['tmp_name']);

        switch ($result['status']) {
            case ClamAvScanner::STATUS_INFECTED:
                \Logger::security('UPLOAD_VIRUS_DETECTED', [
                    'file'      => $this->file['name'] ?? '',
                    'signature' => $result['signature'],
                    'user_id'   => $_SESSION['user_id'] ?? null,
                ]);
                $this->errors[] = 'تم اكتشاف محتوى خطير في الملف — رُفع تنبيه أمني';
                break;

            case ClamAvScanner::STATUS_ERROR:
                \Logger::error('CLAMAV_SCAN_FAILED', [
                    'file'    => $this->file['name'] ?? '',
                    'message' => $result['message'],
                ]);
                if ($failClosed) {
                    $this->errors[] = 'تعذّر إجراء فحص الفيروسات — تم رفض الملف احتياطياً';
                }
                break;

            case ClamAvScanner::STATUS_CLEAN:
            default:
                break;
        }
    }

    /**
     * نقطة حقن للاختبارات فقط.
     *
     * @param (callable(string,int,float):ClamAvScanner)|null $factory
     */
    public static function setAvScannerFactoryForTesting(?callable $factory): void
    {
        self::$scannerFactory = $factory;
    }

    // ── Storage ──────────────────────────────────────

    /**
     * حفظ الملف وإعادة المسار النسبي
     *
     * @param string $subDir مثل 'avatars' أو 'receipts/2024'
     * @return string مسار نسبي من storage/uploads/
     */
    public function store(string $subDir = ''): string
    {
        if (!$this->isValid()) {
            throw new \RuntimeException('Cannot store invalid upload: ' . implode(', ', $this->errors));
        }

        // ── Path Traversal: sanitize subDir ──────────
        // منع .. و null bytes وأي حرف خارج النطاق المسموح
        $subDir = str_replace("\0", '', $subDir);
        $subDir = ltrim($subDir, '/');
        if ($subDir && !preg_match('#^[a-zA-Z0-9_/\-]+$#', $subDir)) {
            throw new \RuntimeException('مسار التخزين يحتوي على أحرف غير مسموح بها');
        }
        // رفض أي segment يكون .. أو .
        foreach (explode('/', $subDir) as $seg) {
            if ($seg === '..' || $seg === '.') {
                throw new \RuntimeException('مسار التخزين غير صالح');
            }
        }

        $subDir = $this->tenantPrefix . ($subDir !== '' ? '/' . $subDir : '');
        $ext    = strtolower(pathinfo($this->file['name'], PATHINFO_EXTENSION));
        $name   = bin2hex(random_bytes(16)) . '.' . $ext;
        $dir    = rtrim($this->storagePath, '/') . ($subDir ? '/' . $subDir : '');

        // Ensure the configured root exists, then compare canonical paths.
        if (!is_dir($this->storagePath) && !mkdir($this->storagePath, 0750, true) && !is_dir($this->storagePath)) {
            throw new \RuntimeException('تعذّر إنشاء مجلد التخزين');
        }
        $realBase = realpath($this->storagePath);
        if ($realBase === false || !is_writable($realBase)) {
            throw new \RuntimeException('مجلد التخزين غير متاح للكتابة');
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
            // Block direct HTTP access
            file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
        $realDir = realpath($dir);
        if ($realDir === false || ($realDir !== $realBase && !str_starts_with($realDir, $realBase . DIRECTORY_SEPARATOR))) {
            throw new \RuntimeException('محاولة path traversal مرفوضة');
        }

        $dest = $dir . '/' . $name;

        if (!move_uploaded_file($this->file['tmp_name'], $dest)) {
            throw new \RuntimeException('فشل نقل الملف إلى مكان التخزين');
        }

        // Secure permissions on stored file
        chmod($dest, 0640);

        // Return relative path from uploads root
        $relativePath = ($subDir ? $subDir . '/' : '') . $name;

        // Audit is part of the authorization record used by files/serve.
        // If it cannot be persisted, remove the untracked file and fail closed.
        try {
            $this->logUpload($relativePath, $dest);
        } catch (\Throwable $e) {
            @unlink($dest);
            throw new \RuntimeException('تعذّر تسجيل بيانات الرفع؛ تم إلغاء حفظ الملف', 0, $e);
        }

        return $relativePath;
    }

    /**
     * PHASE 4: Tenant Storage Isolation
     * يُضيف institution_id prefix للـ subDir تلقائياً.
     */
    public static function makeTenantStore(
        string $fieldName,
        array  $allowedExts = ['jpg','jpeg','png','webp','pdf'],
        int    $maxSize     = 5 * 1024 * 1024
    ): self {
        $file = $_FILES[$fieldName] ?? ['error' => UPLOAD_ERR_NO_FILE];
        $inst = new self($file, $allowedExts, $maxSize);

        // Use the same external volume as the web, worker and cron containers.
        // Tenant prefix is stored in the returned relative path for downstream ACLs.
        $tenantId = \Ruya\Tenant\TenantContext::require();
        $inst->storagePath = defined('UPLOAD_DIR')
            ? rtrim(UPLOAD_DIR, '/')
            : (getenv('UPLOAD_DIR') ?: (defined('RUYA_ROOT') ? RUYA_ROOT . '/storage/uploads' : '/tmp'));
        $inst->tenantPrefix = 'institutions/' . $tenantId;

        return $inst;
    }

    /**
     * PHASE 4: Upload Audit Log
     */
    private function logUpload(string $relativePath, string $fullPath): void
    {
        try {
            $db = \Ruya\Core\Database::getInstance();
            $auditTenantId = \Ruya\Tenant\TenantContext::id();
            $result = $db->query(
                "INSERT INTO upload_audit_log
                 (user_id, institution_id, original_name, stored_path, file_size, mime_type, uploaded_at)
                 VALUES (?, ?, ?, ?, ?, ?, NOW())",
                'iissss',
                $_SESSION['user_id'] ?? null,
                $auditTenantId,
                substr($this->file['name'] ?? '', 0, 200),
                $relativePath,
                $this->file['size']       ?? 0,
                mime_content_type($fullPath) ?: 'unknown'
            );
            if ($result === false) throw new \RuntimeException('Upload audit insert returned false');
        } catch (\Throwable $e) {
            \Logger::error('Upload audit failed; file authorization record was not created', [
                'path' => $relativePath,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * حفظ الصورة مع ضغط وتحسين (يتطلب GD)
     */
    public function storeImage(string $subDir = 'images', int $maxWidth = 1200, int $quality = 85): string
    {
        if (!$this->isValid()) {
            throw new \RuntimeException('Cannot store invalid upload');
        }

        // ── Path Traversal: sanitize subDir ──────────
        $subDir = str_replace("\0", '', $subDir);
        $subDir = ltrim($subDir, '/');
        if ($subDir && !preg_match('#^[a-zA-Z0-9_/\-]+$#', $subDir)) {
            throw new \RuntimeException('مسار التخزين يحتوي على أحرف غير مسموح بها');
        }
        foreach (explode('/', $subDir) as $seg) {
            if ($seg === '..' || $seg === '.') {
                throw new \RuntimeException('مسار التخزين غير صالح');
            }
        }

        $ext = strtolower(pathinfo($this->file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ['jpg','jpeg','png','webp','gif'])) {
            return $this->store($subDir);
        }

        if (!extension_loaded('gd')) {
            return $this->store($subDir);
        }

        $subDir = $this->tenantPrefix . ($subDir !== '' ? '/' . $subDir : '');
        $name = bin2hex(random_bytes(16)) . '.webp'; // always convert to webp
        $dir  = rtrim($this->storagePath, '/') . ($subDir !== '' ? '/' . $subDir : '');

        if (!is_dir($this->storagePath) && !mkdir($this->storagePath, 0750, true) && !is_dir($this->storagePath)) {
            throw new \RuntimeException('تعذّر إنشاء مجلد التخزين');
        }
        $realBase = realpath($this->storagePath);
        if ($realBase === false || !is_writable($realBase)) {
            throw new \RuntimeException('مجلد التخزين غير متاح للكتابة');
        }
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
            file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }
        $realDir = realpath($dir);
        if ($realDir === false || ($realDir !== $realBase && !str_starts_with($realDir, $realBase . DIRECTORY_SEPARATOR))) {
            throw new \RuntimeException('محاولة path traversal مرفوضة');
        }

        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
            file_put_contents($dir . '/.htaccess', "Require all denied\n");
        }

        $src = imagecreatefromstring(file_get_contents($this->file['tmp_name']));
        if (!$src) return $this->store($subDir);

        [$w, $h] = [imagesx($src), imagesy($src)];

        // Resize if wider than maxWidth
        if ($w > $maxWidth) {
            $ratio  = $maxWidth / $w;
            $newW   = $maxWidth;
            $newH   = (int)($h * $ratio);
            $resized = imagecreatetruecolor($newW, $newH);
            imagecopyresampled($resized, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
            imagedestroy($src);
            $src = $resized;
        }

        $dest = $dir . '/' . $name;
        $written = imagewebp($src, $dest, $quality);
        imagedestroy($src);
        if (!$written || !is_file($dest)) {
            throw new \RuntimeException('فشل إنشاء نسخة الصورة المحسّنة');
        }
        chmod($dest, 0640);

        $relativePath = $subDir . '/' . $name;
        try {
            $this->logUpload($relativePath, $dest);
        } catch (\Throwable $e) {
            @unlink($dest);
            throw new \RuntimeException('تعذّر تسجيل بيانات الرفع؛ تم إلغاء حفظ الصورة', 0, $e);
        }

        return $relativePath;
    }

    // ── Getters ──────────────────────────────────────

    public function isValid(): bool    { return empty($this->errors); }
    public function hasFile(): bool    { return ($this->file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE; }
    public function errors(): array    { return $this->errors; }
    public function firstError(): string { return $this->errors[0] ?? ''; }
    public function size(): int        { return (int)($this->file['size'] ?? 0); }
    public function originalName(): string { return \Security::sanitizeString($this->file['name'] ?? '', 200); }
    public function extension(): string { return strtolower(pathinfo($this->file['name'] ?? '', PATHINFO_EXTENSION)); }
    public function tmpPath(): string  { return $this->file['tmp_name'] ?? ''; }

    // ── Helpers ──────────────────────────────────────

    private function formatSize(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? round($bytes / 1024 / 1024, 1) . ' MB'
            : round($bytes / 1024, 0) . ' KB';
    }

    private function uploadErrorMessage(int $code): string
    {
        return match($code) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'حجم الملف يتجاوز الحد المسموح',
            UPLOAD_ERR_PARTIAL   => 'تم رفع الملف جزئياً فقط',
            UPLOAD_ERR_NO_FILE   => 'لم يُرسل أي ملف',
            UPLOAD_ERR_NO_TMP_DIR, UPLOAD_ERR_CANT_WRITE => 'خطأ في خادم التخزين',
            default              => 'خطأ غير متوقع في رفع الملف',
        };
    }
}
