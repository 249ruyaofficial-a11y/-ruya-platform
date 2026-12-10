<?php
// GET /api/v1/audit — عرض سجل العمليات
// Admin/Owner فقط
require_once __DIR__ . '/api_bootstrap.php';

$user = api_auth();
\Ruya\Core\Gate::authorizeApi('system.logs');

$request->requireMethod('GET');

$filters = array_filter([
    'user_id'        => $request->queryInt('user_id')    ?: null,
    'action'         => $request->queryStr('action','',80) ?: null,
    'entity_type'    => $request->queryStr('entity_type','',60) ?: null,
    'entity_id'      => $request->queryInt('entity_id')  ?: null,
    'institution_id' => $request->queryInt('institution_id') ?: null,
    'severity'       => $request->queryStr('severity','',20) ?: null,
    'from'           => $request->queryStr('from','',30) ?: null,
    'to'             => $request->queryStr('to','',30)   ?: null,
]);

// v18: عزل المؤسسات أصبح مركزياً داخل AuditRepository عبر TenantContext —
// institution_id هنا يُقرأ من الطلب لكن يُتجاهَل/يُستبدَل تلقائياً لغير
// Owner/Admin عبر buildFilterConditions(). راجع
// app/Repositories/AuditRepository.php.
$page    = $request->page();
$perPage = $request->perPage(50, 50);
$result  = \Ruya\App\Services\AuditService::query($filters, $page, $perPage);

ApiResponse::paginated(
    $result['rows'],
    $result['total'],
    $page,
    $perPage
);
