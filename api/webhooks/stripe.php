<?php
// =====================================================
// POST /api/webhooks/stripe
// Stripe Webhook Handler
//
// الحماية:
//   - Signature verification (HMAC-SHA256)
//   - Idempotency: نتجاهل events معالجة مسبقاً
//   - كل event يُخزَّن في payment_webhook_events
//   - المنطق الفعلي يُعالَج بـ Job Queue (غير متزامن)
// =====================================================
define('RUYA_ROOT', dirname(__DIR__, 2));
require_once RUYA_ROOT . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(json_encode(['error' => 'Method not allowed']));
}

$db      = \Ruya\Core\Database::getInstance();
$payload = file_get_contents('php://input');
$sigHeader = $_SERVER['HTTP_STRIPE_SIGNATURE'] ?? '';
$secret    = $_ENV['STRIPE_WEBHOOK_SECRET'] ?? getenv('STRIPE_WEBHOOK_SECRET') ?: '';

// ─── 1. Signature Verification ───────────────────────
$sigValid = false;

if ($secret && $sigHeader) {
    try {
        // Stripe signature format: t=timestamp,v1=hash
        $parts = [];
        foreach (explode(',', $sigHeader) as $part) {
            [$k, $v]   = explode('=', $part, 2);
            $parts[$k] = $v;
        }
        $timestamp    = $parts['t'] ?? 0;
        $expectedHash = $parts['v1'] ?? '';

        // التحقق من أن الـ timestamp ليس قديماً (±5 دقائق)
        if (abs(time() - (int)$timestamp) > 300) {
            http_response_code(400);
            exit(json_encode(['error' => 'Webhook timestamp too old']));
        }

        $signedPayload  = $timestamp . '.' . $payload;
        $computedHash   = hash_hmac('sha256', $signedPayload, $secret);
        $sigValid       = hash_equals($computedHash, $expectedHash);
    } catch (\Throwable $e) {
        $sigValid = false;
    }
} elseif (!$secret) {
    // بدون secret في development فقط
    $sigValid = (APP_ENV !== 'production');
}

// ─── 2. Parse Event ──────────────────────────────────
$event = json_decode($payload, true);
if (!$event || !isset($event['id'], $event['type'])) {
    http_response_code(400);
    exit(json_encode(['error' => 'Invalid payload']));
}

$eventId   = $event['id'];
$eventType = $event['type'];

// ─── 3. Idempotency Check ────────────────────────────
$existing = $db->fetchOne(
    "SELECT processed FROM payment_webhook_events
     WHERE provider = 'stripe' AND (payload->>'id') = ?",
    's', $eventId
);

if ($existing && $existing['processed']) {
    // event سبق معالجته — نُعيد 200 بدون إعادة معالجة
    http_response_code(200);
    exit(json_encode(['status' => 'already_processed']));
}

// ─── 4. تخزين الـ Event ──────────────────────────────
$db->query(
    "INSERT INTO payment_webhook_events
        (provider, event_type, payload, signature_valid)
     VALUES ('stripe', ?, ?::jsonb, ?)
     ON CONFLICT DO NOTHING",
    'ssb', $eventType, $payload, $sigValid
);

if (!$sigValid) {
    \Ruya\Core\Logger::warning('Stripe webhook: invalid signature', [
        'event_id' => $eventId, 'type' => $eventType,
    ]);
    // نُخزّن لكن لا ننفّذ
    http_response_code(200);
    exit(json_encode(['status' => 'stored_invalid_sig']));
}

// ─── 5. Job Queue — معالجة غير متزامنة ──────────────
// لا نُنفّذ الـ business logic هنا مباشرة
// نضعه في Queue ليُعالَج بأمان بعيداً عن timeout الـ webhook
try {
    $queue = \Ruya\Queue\JobQueue::getInstance();
    $queue->push('ProcessStripeWebhook', [
        'event_id'   => $eventId,
        'event_type' => $eventType,
        'payload'    => $event,
    ], 'high');  // webhook jobs → high priority queue
} catch (\Throwable $e) {
    // إذا فشل Queue: عالجه inline (fallback)
    _processEventInline($event, $db);
}

http_response_code(200);
echo json_encode(['status' => 'queued', 'event_id' => $eventId]);

// ─── Inline fallback (Queue فشل) ─────────────────────
function _processEventInline(array $event, \Ruya\Core\Database $db): void
{
    $type = $event['type'] ?? '';
    $data = $event['data']['object'] ?? [];

    match ($type) {
        'invoice.paid' => _handleInvoicePaid($data, $db),
        'customer.subscription.deleted' => _handleSubscriptionDeleted($data, $db),
        'customer.subscription.updated' => _handleSubscriptionUpdated($data, $db),
        default => null,
    };
}

function _handleInvoicePaid(array $data, \Ruya\Core\Database $db): void
{
    $customerId = $data['customer'] ?? null;
    if (!$customerId) return;

    // جلب المؤسسة المرتبطة بهذا الـ Stripe customer
    $inst = $db->fetchOne(
        "SELECT institution_id, subscription_plan
         FROM institutions WHERE stripe_customer_id = ?",
        's', $customerId
    );
    if (!$inst) return;

    // تجديد الاشتراك لـ 30 يوماً
    $db->query(
        "UPDATE institutions
         SET subscription_expires_at = NOW() + INTERVAL '30 days',
             subscription_status     = 'active',
             updated_at              = NOW()
         WHERE institution_id = ?",
        'i', $inst['institution_id']
    );

    // إلغاء أي grace period موجود
    $db->query(
        "DELETE FROM subscription_grace_periods WHERE institution_id = ?",
        'i', $inst['institution_id']
    );

    \Ruya\Core\Logger::info('Subscription renewed via Stripe', [
        'institution_id' => $inst['institution_id'],
        'customer'       => $customerId,
    ]);
}

function _handleSubscriptionDeleted(array $data, \Ruya\Core\Database $db): void
{
    $customerId = $data['customer'] ?? null;
    if (!$customerId) return;

    $inst = $db->fetchOne(
        "SELECT institution_id FROM institutions WHERE stripe_customer_id = ?",
        's', $customerId
    );
    if (!$inst) return;

    // إضافة grace period: 7 أيام قبل التجميد
    $db->query(
        "INSERT INTO subscription_grace_periods
            (institution_id, expires_at, grace_ends_at)
         VALUES (?, NOW(), NOW() + INTERVAL '7 days')
         ON CONFLICT (institution_id) DO UPDATE
         SET grace_ends_at = EXCLUDED.grace_ends_at,
             expires_at    = EXCLUDED.expires_at",
        'i', $inst['institution_id']
    );

    // إشعار الـ institution
    \Ruya\Core\Notify::subscriptionExpiringSoon(
        $inst['institution_id'], 7
    );

    \Ruya\Core\Logger::info('Subscription deleted — grace period started', [
        'institution_id' => $inst['institution_id'],
    ]);
}

function _handleSubscriptionUpdated(array $data, \Ruya\Core\Database $db): void
{
    $customerId = $data['customer'] ?? null;
    $newPlan    = $data['metadata']['ruya_plan'] ?? null;
    if (!$customerId || !$newPlan) return;

    $db->query(
        "UPDATE institutions
         SET subscription_plan   = ?,
             subscription_status = ?,
             updated_at          = NOW()
         WHERE stripe_customer_id = ?",
        'sss', $newPlan, $data['status'] ?? 'active', $customerId
    );
}
