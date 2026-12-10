<?php
$name    = htmlspecialchars($name ?? 'المستخدم');
$content = <<<HTML
<h2>✅ تم تغيير كلمة المرور</h2>
<p>مرحباً {$name}،</p>
<p>تم تغيير كلمة المرور لحسابك بنجاح.</p>
<div class="warning-box">
  <p>⚠️ إذا لم تقم بهذا التغيير، تواصل معنا فوراً وغيّر كلمة مرورك من أي جهاز آخر.</p>
</div>
<div style="text-align:center;margin-top:24px">
  <a href="APP_URL/login.php" class="btn">تسجيل الدخول</a>
</div>
HTML;
include __DIR__ . '/_layout.php';
