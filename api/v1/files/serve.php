<?php
// =====================================================
// GET /api/v1/files/serve?path=avatars/abc123.webp
// Secure file serving — يخدم الملفات من خارج web root
//
// الحماية:
//   - Auth مطلوب (session أو Bearer token)
//   - Path traversal prevention
//   - Tenant isolation: يتحقق أن الملف يخص المستخدم
//   - Content-Disposition: attachment (لا inline execution)
//   - ETag + Last-Modified للـ caching
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$user     = api_auth();
$uid      = (int)$user['user_id'];
$roleId   = (int)$user['role_id'];

$request->requireMethod('GET');

// ─── 1. قراءة وتنظيف الـ path ───────────────────────
$raw = $request->queryStr('path', '', 500);
if (!$raw) ApiResponse::error(400, 'المعامل path مطلوب');

// فك URL encoding صراحةً لمنع double-encoding bypass
$decoded = rawurldecode($raw);

// رفض null bytes قبل أي معالجة
if (str_contains($decoded, "\0")) {
    ApiResponse::error(400, 'مسار غير صالح');
}

// whitelist بدلاً من blacklist
$path = ltrim($decoded, '/');
if (!$path || !preg_match('#^[a-zA-Z0-9_/\-\.]+$#', $path)) {
    ApiResponse::error(400, 'مسار غير صالح');
}

// رفض . و .. صراحةً في كل segment
foreach (explode('/', $path) as $segment) {
    if ($segment === '..' || $segment === '.') {
        ApiResponse::error(400, 'مسار غير صالح');
    }
}

// ─── 2. تحديد المسار الكامل ─────────────────────────
$base    = rtrim(UPLOAD_DIR, '/');
$absPath = $base . '/' . $path;

// تأكيد أن الملف داخل UPLOAD_DIR (double-check بعد realpath)
$realBase = realpath($base);
$realFile = realpath($absPath);

if ($realFile === false || !$realBase) {
    ApiResponse::notFound('الملف غير موجود');
}

if (!str_starts_with($realFile, $realBase . DIRECTORY_SEPARATOR)) {
    // محاولة path traversal
    Logger::warning('File serve path traversal attempt', [
        'uid' => $uid, 'raw' => $raw, 'resolved' => $realFile
    ]);
    ApiResponse::forbidden('مسار غير مسموح');
}

if (!is_file($realFile) || !is_readable($realFile)) {
    ApiResponse::notFound('الملف غير موجود أو غير قابل للقراءة');
}

// ─── 3. فحص الملحق — لا نخدم ملفات تنفيذية أبداً ──
$ext = strtolower(pathinfo($realFile, PATHINFO_EXTENSION));
$BLOCKED = ['php','php3','php4','php5','php7','php8','phtml','phar',
            'exe','sh','bash','bat','cmd','ps1','py','rb','pl',
            'cgi','asp','aspx','jsp','htaccess','svg'];
if (in_array($ext, $BLOCKED, true)) {
    ApiResponse::forbidden('نوع الملف غير مسموح بتقديمه');
}

// ─── 4. Tenant / Ownership check ─────────────────────
// Resolve tenant prefixes first. Both formats are supported for existing uploads.
$logicalPath = $path;
$pathTenantId = null;
if (preg_match('#^inst_(\d+)/(.*)$#', $path, $pathMatch)) {
    $pathTenantId = (int)$pathMatch[1];
    $logicalPath = $pathMatch[2];
} elseif (preg_match('#^institutions/(\d+)/(.*)$#', $path, $pathMatch)) {
    $pathTenantId = (int)$pathMatch[1];
    $logicalPath = $pathMatch[2];
}

$privatePrefixes = ['assignments/', 'receipts/', 'exams/', 'lessons/'];
$isPrivate = false;
foreach ($privatePrefixes as $prefix) {
    if (str_starts_with($logicalPath, $prefix)) { $isPrivate = true; break; }
}
$isPlatformAdmin = in_array($roleId, [ROLE_ADMIN, ROLE_OWNER], true);
$tenantId = null;

if (!$isPlatformAdmin && ($pathTenantId !== null || $isPrivate)) {
    $tenantId = \Ruya\Tenant\TenantContext::require();
    if ($pathTenantId !== null && $tenantId !== $pathTenantId) {
        Logger::security('FILE_TENANT_PREFIX_MISMATCH', [
            'uid' => $uid, 'path_tenant' => $pathTenantId, 'session_tenant' => $tenantId,
        ]);
        ApiResponse::forbidden('لا تملك صلاحية الوصول لهذا الملف');
    }
}

if ($isPrivate && !$isPlatformAdmin) {
    // Upload audit is the authoritative owner/tenant mapping. Random filenames
    // must never be used as an authorization mechanism.
    $audit = Database::getInstance()->fetchOne(
        'SELECT user_id, institution_id FROM upload_audit_log WHERE stored_path=? ORDER BY uploaded_at DESC LIMIT 1',
        's', $path
    );
    if (!$audit || (int)($audit['institution_id'] ?? 0) !== $tenantId) {
        Logger::security('PRIVATE_FILE_ACCESS_DENIED', [
            'uid' => $uid, 'path' => $path, 'tenant_id' => $tenantId,
        ]);
        ApiResponse::notFound('الملف غير موجود');
    }

    $institutionWideMaterial = str_starts_with($logicalPath, 'lessons/')
        && in_array($roleId, [ROLE_INSTITUTION, ROLE_TEACHER, ROLE_STUDENT, ROLE_PARENT], true);
    $isInstitutionAdmin = $roleId === ROLE_INSTITUTION;
    if (!$isInstitutionAdmin && !$institutionWideMaterial && (int)$audit['user_id'] !== $uid) {
        Logger::security('PRIVATE_FILE_OWNER_MISMATCH', [
            'uid' => $uid, 'owner_uid' => (int)$audit['user_id'], 'path' => $path,
        ]);
        ApiResponse::notFound('الملف غير موجود');
    }
}

// ─── 5. MIME type آمن ───────────────────────────────
$mimeMap = [
    'jpg' => 'image/jpeg',  'jpeg' => 'image/jpeg',
    'png' => 'image/png',   'webp' => 'image/webp',
    'gif' => 'image/gif',   'pdf'  => 'application/pdf',
    'mp4' => 'video/mp4',   'mp3'  => 'audio/mpeg',
    'doc' => 'application/msword',
    'docx'=> 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xlsx'=> 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'pptx'=> 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'zip' => 'application/zip',
    'txt' => 'text/plain',
];
$mime     = $mimeMap[$ext] ?? 'application/octet-stream';
$filesize = filesize($realFile);
$mtime    = filemtime($realFile);
$etag     = '"' . md5($realFile . $mtime . $filesize) . '"';

// ─── 6. Cache headers ────────────────────────────────
$clientEtag = $_SERVER['HTTP_IF_NONE_MATCH'] ?? '';
$clientMod  = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? '';

if ($clientEtag === $etag || ($clientMod && strtotime($clientMod) >= $mtime)) {
    http_response_code(304);
    exit;
}

// ─── 7. Serve ────────────────────────────────────────
// Images/videos → inline (safe, no execution risk for these types)
// Documents/archives → attachment (force download)
$inlineTypes = ['image/jpeg','image/png','image/webp','image/gif','video/mp4','audio/mpeg'];
$disposition  = in_array($mime, $inlineTypes, true) ? 'inline' : 'attachment';
$safeName     = preg_replace('/[^a-zA-Z0-9._\-]/', '_', basename($path));

header('Content-Type: ' . $mime);
header('Content-Length: ' . $filesize);
header('Content-Disposition: ' . $disposition . '; filename="' . $safeName . '"');
header('Cache-Control: private, max-age=3600');
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mtime) . ' GMT');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex');

// Range support للـ video streaming
if (isset($_SERVER['HTTP_RANGE']) && $mime === 'video/mp4') {
    _serveRange($realFile, $filesize);
} else {
    readfile($realFile);
}

// ─── Range helper ────────────────────────────────────
function _serveRange(string $file, int $size): void {
    $rangeParts = explode('=', $_SERVER['HTTP_RANGE'], 2);
    if (count($rangeParts) !== 2 || trim($rangeParts[0]) !== 'bytes') {
        http_response_code(416); exit;
    }
    $rangeDef = explode('-', trim($rangeParts[1]), 2);
    if (count($rangeDef) !== 2) { http_response_code(416); exit; }
    [$start, $end] = $rangeDef;
    $start = max(0, (int)$start);
    $end   = ($end !== '' && ctype_digit($end)) ? min((int)$end, $size - 1) : $size - 1;
    if ($start > $end) { http_response_code(416); exit; }
    http_response_code(206);
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    header('Content-Length: ' . ($end - $start + 1));
    $fh = fopen($file, 'rb');
    fseek($fh, $start);
    $remaining = $end - $start + 1;
    while ($remaining > 0 && !feof($fh)) {
        $chunk = fread($fh, min(8192, $remaining));
        echo $chunk;
        $remaining -= strlen($chunk);
    }
    fclose($fh);
}
