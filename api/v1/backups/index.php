<?php
// =====================================================
// GET  /api/v1/backups        — قائمة النسخ الاحتياطية
// POST /api/v1/backups        — إنشاء نسخة احتياطية
// GET  /api/v1/backups?verify=1&id=N — تحقق من نسخة
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$user = api_auth();
Gate::authorizeApi('system.settings');  // Owner فقط

$service = \Ruya\Container\Container::getInstance()->make(\Ruya\App\Services\BackupService::class);

// ── GET — status + list ──────────────────────────────
if ($request->isGet()) {
    $verifyId = $request->queryInt('verify');

    if ($verifyId) {
        $result = $service->verifyBackup($verifyId);
        $result['success']
            ? ApiResponse::ok($result, 'تم التحقق من النسخة الاحتياطية')
            : ApiResponse::error(422, $result['error']);
    }

    ApiResponse::ok($service->getStatus(), 'حالة النسخ الاحتياطية');
}

// ── POST — create backup ─────────────────────────────
if ($request->isPost()) {
    $type = $request->str('type', 'full', 20);

    if (!in_array($type, ['database', 'uploads', 'full'])) {
        ApiResponse::validation(['type' => ['يجب أن يكون: database | uploads | full']]);
    }

    $uid = (int)$user['user_id'];

    $result = match ($type) {
        'database' => $service->backupDatabase("admin#{$uid}"),
        'uploads'  => $service->backupUploads("admin#{$uid}"),
        'full'     => $service->backupFull("admin#{$uid}"),
    };

    \Ruya\App\Services\AuditService::log(
        'backup.create', 'backups',
        $result['backup_id'] ?? null,
        null, ['type' => $type, 'success' => $result['success']]
    );

    $result['success']
        ? ApiResponse::created($result, 'تم إنشاء النسخة الاحتياطية')
        : ApiResponse::error(500, $result['error'] ?? 'فشل إنشاء النسخة الاحتياطية');
}

ApiResponse::methodNotAllowed(['GET', 'POST']);
