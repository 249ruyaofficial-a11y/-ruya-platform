<?php
// =====================================================
// views/partials/head.php — Shared <head> block
//
// المتغيرات المطلوبة:
//   $pageTitle  — عنوان الصفحة (string)
//   $extraCss   — (اختياري) ملف CSS إضافي للصفحة
// =====================================================
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<meta name="csrf-token" content="<?= \Ruya\Core\Auth::csrfToken() ?>">
<meta name="theme-color" content="#1B3A5C">
<title><?= htmlspecialchars($pageTitle ?? APP_NAME) ?> - <?= APP_NAME ?></title>
<link rel="stylesheet" href="<?= rtrim(APP_URL,'/') ?>/css/style.css">
<?php if (!empty($extraCss)): ?>
<link rel="stylesheet" href="<?= rtrim(APP_URL,'/') ?>/css/pages/<?= htmlspecialchars($extraCss) ?>">
<?php endif; ?>
<link rel="manifest" href="/public/manifest.json">
</head>
