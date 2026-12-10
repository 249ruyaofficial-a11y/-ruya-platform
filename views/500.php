<?php
http_response_code(500);
$nonce = function_exists('\\Ruya\\Core\\Security::getNonce')
    ? \Ruya\Core\Security::getNonce()
    : base64_encode(random_bytes(16));
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>500 — خطأ في الخادم | رؤية</title>
<style nonce="<?= htmlspecialchars($nonce) ?>">
  *{margin:0;padding:0;box-sizing:border-box}
  body{font-family:'Segoe UI',Tahoma,sans-serif;background:#0f172a;
       display:flex;align-items:center;justify-content:center;min-height:100vh;direction:rtl}
  .box{background:#1e293b;border-radius:16px;padding:48px 40px;
       text-align:center;max-width:480px;border:1px solid #334155}
  .code{font-size:88px;font-weight:800;color:#ef4444;line-height:1;margin-bottom:12px}
  h1{color:#f1f5f9;font-size:22px;margin-bottom:12px}
  p{color:#94a3b8;font-size:15px;line-height:1.7;margin-bottom:24px}
  .btn{display:inline-block;background:#1B3A5C;color:#fff;padding:12px 28px;
       border-radius:8px;text-decoration:none;font-size:14px;font-weight:600;
       transition:background .2s}
  .btn:hover{background:#C9A84C}
  .ref{margin-top:20px;color:#475569;font-size:12px;font-family:monospace}
</style>
</head>
<body>
<div class="box">
  <div class="code">500</div>
  <h1>⚠️ خطأ في الخادم</h1>
  <p>حدث خطأ غير متوقع. تم تسجيله تلقائياً وسيعمل الفريق على إصلاحه.<br>
     إذا استمر المشكلة، تواصل معنا.</p>
  <a href="/" class="btn">🏠 العودة للرئيسية</a>
  <?php if (defined('APP_ENV') && APP_ENV !== 'production' && isset($e)): ?>
  <div class="ref">
    <?= htmlspecialchars($e->getMessage()) ?><br>
    <?= htmlspecialchars($e->getFile()) ?>:<?= $e->getLine() ?>
  </div>
  <?php else: ?>
  <div class="ref">Ref: <?= date('YmdHis') ?>-<?= substr(session_id() ?: uniqid(), 0, 8) ?></div>
  <?php endif; ?>
</div>
</body>
</html>
