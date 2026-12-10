<?php
// =====================================================
// GET    /api/v1/notifications         — قائمة (paginated)
// POST   /api/v1/notifications         — إرسال (admin)
// PATCH  /api/v1/notifications         — mark read / archive
// DELETE /api/v1/notifications?id=N   — حذف
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$user    = api_auth();
$uid     = (int)$user['user_id'];
$service = \Ruya\Container\Container::getInstance()->make(\Ruya\App\Services\NotificationService::class);

// ── GET ──────────────────────────────────────────────
if ($request->isGet()) {
    $result = $service->getForUser($uid, [
        'page'             => $request->page(),
        'perPage'          => $request->perPage(50, 20),
        'unread_only'      => $request->queryStr('unread') === '1',
        'include_archived' => $request->queryStr('archived') === '1',
    ]);

    ApiResponse::paginated(
        $result['rows'],
        $result['total'],
        $request->page(),
        $request->perPage(50, 20),
        ['unread_count' => $result['unread']]
    );
}

// ── PATCH — mark read | archive ──────────────────────
if ($request->method() === 'PATCH') {
    $action  = $request->str('action', 'read', 20); // read | archive | archive_all_read | read_all
    $notifId = $request->int('notification_id');

    match ($action) {
        'read'             => $notifId
                                ? $service->markRead($notifId, $uid)
                                : ApiResponse::validation(['notification_id' => ['مطلوب']]),
        'read_all'         => $service->markAllRead($uid),
        'archive'          => $notifId
                                ? $service->archive($notifId, $uid)
                                : ApiResponse::validation(['notification_id' => ['مطلوب']]),
        'archive_all_read' => $service->archiveAllRead($uid),
        default            => ApiResponse::error(400, 'action غير صالح'),
    };

    ApiResponse::ok(['unread_count' => $service->unreadCount($uid)], 'تم التحديث');
}

// ── POST — إرسال (admin/owner) ────────────────────────
if ($request->isPost()) {
    Gate::authorizeApi('announcements.create');

    $request->validate(['title' => 'required|max:200']);

    $id = $service->send(
        $request->int('user_id') ?: 0,
        $request->str('title', '', 200),
        $request->str('body',  '', 1000),
        $request->enum('type', ['info','success','warning','grade','assignment',
                                'payment','system','absence','exam','announcement'], 'info'),
        $request->str('link', '', 300),
        $request->int('priority', 0)
    );

    // broadcast إذا لم يُحدَّد user_id
    if (!$request->int('user_id')) {
        // v18: عزل المؤسسات — مركزي عبر TenantContext بدل فحص Owner فقط
        // يدوياً (كان يستثني Owner فقط، ليس Admin — عدم اتساق مع بقية
        // المنصة). القرار المعتمد: Owner وAdmin كلاهما global scope.
        $broadcastInstId = \Ruya\Tenant\TenantContext::id();
        if ($broadcastInstId === null) {
            $broadcastInstId = $request->int('institution_id') ?: null;
        }

        $sent = $service->broadcast(
            $request->str('title', '', 200),
            $request->str('body', '', 1000),
            $request->enum('type', ['info','success','warning','system','announcement'], 'info'),
            $broadcastInstId,
            $request->int('role_id') ?: null
        );
        \Ruya\App\Services\AuditService::log('notification.broadcast', 'notifications', null,
            null, ['count' => $sent]);
        ApiResponse::created(['sent_to' => $sent], 'تم إرسال الإشعار الجماعي');
    }

    ApiResponse::created(['notification_id' => $id], 'تم إرسال الإشعار');
}

// ── DELETE ────────────────────────────────────────────
if ($request->isDelete()) {
    $notifId = $request->queryInt('id');
    if (!$notifId) ApiResponse::error(400, 'id مطلوب');
    $service->delete($notifId, $uid);
    ApiResponse::ok(null, 'تم الحذف');
}

ApiResponse::methodNotAllowed(['GET', 'POST', 'PATCH', 'DELETE']);
