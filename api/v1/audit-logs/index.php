<?php
// =====================================================
// GET /api/v1/audit-logs — Audit Trail Query API
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$user = api_auth();
Gate::authorizeApi('system.logs');

$request->requireMethod('GET');

$allowedSeverities = ['', 'info', 'warning', 'critical'];
$rawSeverity = $request->queryStr('severity', '', 20);

$filters = [
    'user_id'        => $request->queryInt('user_id'),
    'action'         => $request->queryStr('action', '', 80),
    'entity_type'    => $request->queryStr('entity', '', 60),
    'entity_id'      => $request->queryInt('entity_id'),
    'severity'       => in_array($rawSeverity, $allowedSeverities, true) ? $rawSeverity : '',
    'from'           => $request->queryStr('from', '', 30),
    'to'             => $request->queryStr('to', '', 30),
    'institution_id' => $request->queryInt('institution_id'),
];
$filters = array_filter($filters);

// v18: عزل المؤسسات أصبح مركزياً داخل AuditRepository عبر TenantContext
// (Owner/Admin بلا قيد، غيرهم مقيّد بمؤسسته دائماً بغض النظر عمّا يُرسله
// هنا) — لا حاجة للتحقق اليدوي هنا بعد الآن. كان هذا الفحص يستثني
// ROLE_OWNER فقط (ليس Admin)، وهو عدم اتساق مع بقية المنصة — التفويض
// لـ TenantContext يصحّح ذلك تلقائياً.

$page    = $request->page();
$perPage = $request->perPage(50, 30);

$result = \Ruya\App\Services\AuditService::query($filters, $page, $perPage);

ApiResponse::paginated(
    $result['rows'],
    $result['total'],
    $page,
    $perPage
);
