<?php
// Base email layout — Arabic RTL
// $content comes from template that includes this
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= htmlspecialchars($subject ?? '') ?></title>
<style>
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body { font-family: 'Segoe UI', Tahoma, Arial, sans-serif; background: #f4f6f9; color: #333; direction: rtl; }
  .wrapper { max-width: 600px; margin: 30px auto; background: #fff; border-radius: 12px; overflow: hidden; box-shadow: 0 2px 12px rgba(0,0,0,0.1); }
  .header { background: linear-gradient(135deg, #1a56db, #1e429f); padding: 32px 24px; text-align: center; }
  .header img { height: 48px; margin-bottom: 12px; }
  .header h1 { color: #fff; font-size: 22px; font-weight: 700; }
  .body { padding: 32px 24px; line-height: 1.8; }
  .body h2 { font-size: 18px; margin-bottom: 16px; color: #1a56db; }
  .body p { margin-bottom: 12px; font-size: 15px; }
  .btn { display: inline-block; background: #1a56db; color: #fff !important; text-decoration: none; padding: 12px 28px; border-radius: 8px; font-size: 15px; font-weight: 600; margin: 16px 0; }
  .info-box { background: #f0f5ff; border-right: 4px solid #1a56db; padding: 16px; border-radius: 6px; margin: 16px 0; }
  .success-box { background: #f0fdf4; border-right: 4px solid #16a34a; padding: 16px; border-radius: 6px; }
  .warning-box { background: #fffbeb; border-right: 4px solid #d97706; padding: 16px; border-radius: 6px; }
  .footer { background: #f8fafc; padding: 20px 24px; text-align: center; font-size: 13px; color: #6b7280; border-top: 1px solid #e5e7eb; }
  .footer a { color: #1a56db; text-decoration: none; }
</style>
</head>
<body>
<div class="wrapper">
  <div class="header">
    <h1>منصة رؤية التعليمية</h1>
  </div>
  <div class="body">
    <?= $content ?? '' ?>
  </div>
  <div class="footer">
    <p>هذه رسالة تلقائية من منصة رؤية — يرجى عدم الرد عليها</p>
    <p style="margin-top:8px"><a href="#">إلغاء الاشتراك</a> | <a href="#">سياسة الخصوصية</a></p>
  </div>
</div>
</body>
</html>
