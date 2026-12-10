<?php
$name = htmlspecialchars($name ?? 'عزيزي المستخدم');
$content = <<<HTML
<h2>🎉 مرحباً بك {$name}!</h2>
<p>يسعدنا انضمامك إلى منصة رؤية التعليمية. حسابك جاهز الآن ويمكنك البدء فوراً.</p>
<div class="info-box">
  <p><strong>ما يمكنك فعله الآن:</strong></p>
  <ul style="margin-right:20px;margin-top:8px">
    <li>تصفح الكورسات المتاحة</li>
    <li>إكمال ملفك الشخصي</li>
    <li>التسجيل في أول كورس لك</li>
  </ul>
</div>
<div style="text-align:center">
  <a href="APP_URL" class="btn">ابدأ الآن</a>
</div>
HTML;

include __DIR__ . '/_layout.php';
