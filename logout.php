<?php
require_once 'bootstrap.php';

// Logout يجب أن يكون POST مع CSRF (منع CSRF logout attack)
// نقبل GET فقط للتوافق مع الـ links الحالية — لكن نتحقق من Referer
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? '')) {
        header('Location: /login.php');
        exit;
    }
} elseif ($_SERVER['REQUEST_METHOD'] === 'GET') {
    // GET logout — نقبله لكن نتحقق من Referer يكون نفس الدومين
    $referer = $_SERVER['HTTP_REFERER'] ?? '';
    $host    = $_SERVER['HTTP_HOST'] ?? '';
    if ($referer && !str_contains($referer, $host)) {
        // Referer خارجي — رفض
        header('Location: /login.php');
        exit;
    }
}

if (Auth::check()) {
    Auth::logout();
}

header('Location: /login.php?msg=logged_out');
exit;
