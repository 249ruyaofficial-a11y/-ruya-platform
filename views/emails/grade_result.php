<?php
$student     = htmlspecialchars($student ?? '');
$course      = htmlspecialchars($course  ?? '');
$grade       = htmlspecialchars($grade   ?? '');
$grade_type  = htmlspecialchars($grade_type ?? 'تقييم');
$max_score   = htmlspecialchars($max_score  ?? '');
$letter      = htmlspecialchars($letter ?? '');

$boxClass = (float)str_replace('%', '', $grade) >= 60 ? 'success-box' : 'warning-box';
$content  = <<<HTML
<h2>📊 نتيجة جديدة</h2>
<p>مرحباً {$student}،</p>
<p>تم نشر نتيجة <strong>{$grade_type}</strong> في كورس <strong>{$course}</strong></p>
<div class="{$boxClass}" style="text-align:center;padding:24px">
  <div style="font-size:40px;font-weight:700;color:#1a56db">{$grade}</div>
  <div style="font-size:16px;margin-top:4px">من {$max_score} | {$letter}</div>
</div>
<div style="text-align:center;margin-top:20px">
  <a href="APP_URL/student_page.php?tab=grades" class="btn">عرض جميع النتائج</a>
</div>
HTML;

include __DIR__ . '/_layout.php';
