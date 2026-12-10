<?php
$name     = htmlspecialchars($name ?? 'المستخدم');
$resetUrl = htmlspecialchars($reset_url ?? '#');
$expires  = $expires ?? '30 دقيقة';

$content = <<<HTML
<h2>🔑 إعادة تعيين كلمة المرور</h2>
<p>مرحباً {$name}،</p>
<p>تلقينا طلباً لإعادة تعيين كلمة المرور الخاصة بك. اضغط على الزر أدناه للمتابعة:</p>
<div style="text-align:center">
  <a href="{$resetUrl}" class="btn">إعادة تعيين كلمة المرور</a>
</div>
<div class="warning-box" style="margin-top:16px">
  <p>⏰ هذا الرابط صالح لمدة <strong>{$expires}</strong> فقط</p>
  <p>إذا لم تطلب إعادة التعيين، تجاهل هذه الرسالة.</p>
</div>
HTML;

include __DIR__ . '/_layout.php';
