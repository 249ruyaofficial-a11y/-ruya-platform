<?php
$status   = $status ?? 'verified';
$approved = $status === 'verified';
$icon     = $approved ? '✅' : '❌';
$title    = $approved ? 'تم قبول إيصال الدفع' : 'تم رفض إيصال الدفع';
$boxClass = $approved ? 'success-box' : 'warning-box';
$title    = htmlspecialchars($title);

$content = <<<HTML
<h2>{$icon} {$title}</h2>
<div class="{$boxClass}">
  <p>{$title}</p>
</div>
HTML;

if (!$approved) {
    $content .= '<p>يرجى التواصل مع إدارة المؤسسة لمزيد من المعلومات.</p>';
}

include __DIR__ . '/_layout.php';
