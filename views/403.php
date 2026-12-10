<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>403 — غير مصرح | رؤية</title>
<style nonce="<?= Security::getNonce() ?>">
  * { margin: 0; padding: 0; box-sizing: border-box; }
  body {
    font-family: 'Segoe UI', Tahoma, sans-serif;
    background: #f0f4ff;
    display: flex; align-items: center; justify-content: center;
    min-height: 100vh; direction: rtl;
  }
  .box {
    background: #fff;
    border-radius: 16px;
    padding: 48px 40px;
    text-align: center;
    max-width: 440px;
    width: 90%;
    box-shadow: 0 4px 24px rgba(0,0,0,.08);
  }
  .icon { font-size: 64px; margin-bottom: 16px; }
  h1 { font-size: 28px; color: #e53e3e; margin-bottom: 8px; }
  p  { color: #718096; font-size: 15px; line-height: 1.6; margin-bottom: 28px; }
  .btn {
    display: inline-block;
    background: #4a6cf7;
    color: #fff;
    padding: 12px 28px;
    border-radius: 8px;
    text-decoration: none;
    font-size: 15px;
    margin: 4px;
  }
  .btn-ghost { background: #e2e8f0; color: #4a5568; }
</style>
</head>
<body>
<div class="box">
  <div class="icon">🚫</div>
  <h1>403 — غير مصرح</h1>
  <p>ليس لديك صلاحية للوصول إلى هذه الصفحة أو تنفيذ هذا الإجراء.</p>
  <?php
  $back = $_SERVER['HTTP_REFERER'] ?? null;
  $dash = isset($_SESSION['role_id']) ? Auth::getDashboard($_SESSION['role_id']) : '/login.php';
  ?>
  <?php if ($back): ?><a href="<?= htmlspecialchars($back) ?>" class="btn btn-ghost">← رجوع</a><?php endif; ?>
  <a href="<?= $dash ?>" class="btn">🏠 لوحة التحكم</a>
</div>
</body>
</html>
