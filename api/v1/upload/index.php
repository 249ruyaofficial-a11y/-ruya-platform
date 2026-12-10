<?php
// =====================================================
// POST /api/v1/upload — Unified File Upload Endpoint
// Types: avatar, receipt, assignment, course_thumbnail, lesson_material
// Returns: { path, url, size, ext }
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';
require_once __DIR__ . '/../../../src/Upload/FileUpload.php';

use Ruya\Upload\FileUpload;
use Ruya\Tenant\TenantContext;

$user = api_auth();
$request->requireMethod('POST');

$type  = $request->queryStr('type', 'general', 30);
$uid   = (int)$user['user_id'];
$role  = (int)$user['role_id'];

// Per-type config: extensions, max size, storage dir, permissions
$configs = [
    'avatar' => [
        'exts'    => ['jpg','jpeg','png','webp'],
        'maxSize' => 2 * 1024 * 1024,
        'dir'     => 'avatars',
        'roles'   => null, // all roles
        'image'   => true,
        'maxW'    => 400,
    ],
    'receipt' => [
        'exts'    => ['jpg','jpeg','png','pdf'],
        'maxSize' => 5 * 1024 * 1024,
        'dir'     => 'receipts/' . date('Y/m'),
        'roles'   => [ROLE_PARENT, ROLE_STUDENT, ROLE_INSTITUTION, ROLE_ADMIN, ROLE_OWNER],
        'image'   => false,
    ],
    'course_thumbnail' => [
        'exts'    => ['jpg','jpeg','png','webp'],
        'maxSize' => 3 * 1024 * 1024,
        'dir'     => 'courses/thumbnails',
        'roles'   => [ROLE_TEACHER, ROLE_INSTITUTION, ROLE_ADMIN, ROLE_OWNER],
        'image'   => true,
        'maxW'    => 800,
    ],
    'lesson_material' => [
        'exts'    => ['pdf','doc','docx','pptx','xlsx','mp4','mp3','txt'],
        'maxSize' => 50 * 1024 * 1024,
        'dir'     => 'lessons/' . date('Y/m'),
        'roles'   => [ROLE_TEACHER, ROLE_INSTITUTION, ROLE_ADMIN, ROLE_OWNER],
        'image'   => false,
    ],
    'assignment' => [
        'exts'    => ['pdf','doc','docx','jpg','jpeg','png','zip'],
        'maxSize' => 20 * 1024 * 1024,
        'dir'     => 'assignments/' . date('Y/m'),
        'roles'   => null,
        'image'   => false,
    ],
];

$cfg = $configs[$type] ?? null;
if (!$cfg) ApiResponse::error(400, "نوع الرفع غير صالح: {$type}. الأنواع المتاحة: " . implode(', ', array_keys($configs)));

// Role check
if ($cfg['roles'] !== null && !in_array($role, $cfg['roles'])) {
    ApiResponse::forbidden('ليس لديك صلاحية لرفع هذا النوع من الملفات');
}

// ── Institution isolation: add inst prefix to private dirs ──
// الملفات الخاصة (receipts, assignments, lesson materials) → في مجلد المؤسسة
$privateTypes = ['receipt', 'lesson_material', 'assignment'];
if (in_array($type, $privateTypes, true) && !Gate::hasRole(ROLE_OWNER, ROLE_ADMIN)) {
    $instId = TenantContext::require();
    // Never write private tenant content into a shared/global directory.
    $cfg['dir'] = 'inst_' . $instId . '/' . $cfg['dir'];
}

// Rate limit: 10 uploads/5 minutes per user
\Ruya\Http\ApiMiddleware::throttle('upload', $uid);

$upload = FileUpload::make('file', $cfg['exts'], $cfg['maxSize']);

if (!$upload->hasFile()) ApiResponse::error(400, 'لم يُرسل أي ملف. أرسل الملف في حقل "file"');
if (!$upload->isValid()) ApiResponse::validation(['file' => $upload->errors()], $upload->firstError());

try {
    // Images → compress + convert to webp
    $path = ($cfg['image'] ?? false)
        ? $upload->storeImage($cfg['dir'], $cfg['maxW'] ?? 1200)
        : $upload->store($cfg['dir']);

} catch (\RuntimeException $e) {
    Logger::error('File upload store failed', ['type' => $type, 'uid' => $uid, 'error' => $e->getMessage()]);
    ApiResponse::serverError('فشل حفظ الملف. حاول مرة أخرى.');
}

// Build secure serve URL (الملف يُخدَّم عبر PHP لا مباشرة من web)
$baseUrl   = defined('APP_URL') ? rtrim(APP_URL, '/') : '';
$publicUrl = $baseUrl . '/api/v1/files/serve?path=' . urlencode($path);

Auth::logActivity('file_uploaded', 'uploads', null, ['type' => $type, 'path' => $path, 'size' => $upload->size()]);

ApiResponse::created([
    'path'     => $path,
    'url'      => $publicUrl,
    'size'     => $upload->size(),
    'ext'      => $upload->extension(),
    'original' => $upload->originalName(),
    'type'     => $type,
]);
