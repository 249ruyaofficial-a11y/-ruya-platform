<?php
// =====================================================
// cli/set-owner-password.php
// يُشغَّل مرة واحدة بعد أول تثبيت لتحديد كلمة مرور المالك
// php cli/set-owner-password.php
// =====================================================

if (php_sapi_name() !== 'cli') {
    exit("يُشغَّل من command line فقط.\n");
}

define('RUYA_ROOT', dirname(__DIR__));
require_once RUYA_ROOT . '/bootstrap.php';

// This one-time owner bootstrap is a trusted CLI-only global operation.
\\Ruya\\Tenant\\TenantContext::bypass();

$db = Database::getInstance();

// تحقق من أن الحساب لا يزال يحمل الـ placeholder hash
$owner = $db->fetchOne(
    "SELECT user_id, username, password FROM users WHERE user_id = 1 LIMIT 1"
);

if (!$owner) {
    echo "❌ لم يُوجد حساب المالك (user_id=1). شغّل ruya_v3.sql أولاً.\n";
    exit(1);
}

if (!str_contains($owner['password'], 'REPLACEME') && !str_contains($owner['password'], 'devSeedHash')) {
    echo "⚠️  كلمة المرور تبدو مُعدَّلة مسبقاً.\n";
    echo "هل تريد تغييرها مجدداً؟ (yes/no): ";
    $confirm = trim(fgets(STDIN));
    if ($confirm !== 'yes') { echo "تم الإلغاء.\n"; exit(0); }
}

// طلب كلمة المرور الجديدة
echo "\n=== تعيين كلمة مرور المالك ({$owner['username']}) ===\n";
echo "كلمة المرور الجديدة (لن تُعرض): ";

// PHASE 1 FIX: إخفاء الإدخال بدون system() — readline_callback_handler_install أو /dev/tty
if (PHP_OS_FAMILY === 'Windows') {
    $password = trim(fgets(STDIN));
} else {
    // استخدام stty عبر proc_open المباشر (CLI فقط، binarywhitelist لا تسري)
    $tty = popen('stty -echo 2>/dev/null', 'w');
    if ($tty) pclose($tty);
    $password = trim(fgets(STDIN));
    $tty2 = popen('stty echo 2>/dev/null', 'w');
    if ($tty2) pclose($tty2);
    echo "\n";
}

// Validation
if (strlen($password) < 12) {
    echo "❌ كلمة المرور يجب أن تكون 12 حرفاً على الأقل.\n";
    exit(1);
}
if (!preg_match('/[A-Z]/', $password) || !preg_match('/[0-9]/', $password) || !preg_match('/[^a-zA-Z0-9]/', $password)) {
    echo "❌ يجب أن تحتوي على: حرف كبير + رقم + رمز خاص.\n";
    exit(1);
}

// التأكيد
echo "تأكيد كلمة المرور: ";
if (PHP_OS_FAMILY !== 'Windows') {
    $tty3 = popen('stty -echo 2>/dev/null', 'w');
    if ($tty3) pclose($tty3);
}
$confirm = trim(fgets(STDIN));
if (PHP_OS_FAMILY !== 'Windows') {
    $tty4 = popen('stty echo 2>/dev/null', 'w');
    if ($tty4) pclose($tty4);
    echo "\n";
}

if ($password !== $confirm) {
    echo "❌ كلمتا المرور لا تتطابقان.\n";
    exit(1);
}

// Hash وتحديث
$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
$stmt = $db->query(
    "UPDATE users SET password = ?, updated_at = NOW() WHERE user_id = 1",
    's', $hash
);

if ($stmt !== false) {
    echo "✅ تم تحديث كلمة المرور بنجاح.\n";
    echo "   المستخدم: {$owner['username']} (user_id=1)\n";
    // سجّل العملية
    $db->query(
        "INSERT INTO activity_log (user_id, action, entity_type, entity_id, created_at)
         VALUES (1, 'password_set_via_cli', 'users', 1, NOW())"
    );
} else {
    echo "❌ فشل التحديث. تحقق من اتصال قاعدة البيانات.\n";
    exit(1);
}
