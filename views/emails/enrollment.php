<?php
$course = htmlspecialchars($course ?? 'الكورس');
$content = <<<HTML
<h2>📚 تم التسجيل بنجاح!</h2>
<div class="success-box">
  <p>تم تسجيلك في: <strong>{$course}</strong></p>
</div>
<p>يمكنك الآن الوصول إلى محتوى الكورس والبدء في التعلم.</p>
<div style="text-align:center">
  <a href="APP_URL/student_page.php" class="btn">اذهب إلى الكورس</a>
</div>
HTML;

include __DIR__ . '/_layout.php';
