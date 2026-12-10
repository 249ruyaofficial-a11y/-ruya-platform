<?php
// =====================================================
// register.php - صفحة إنشاء حساب جديد
// =====================================================
require_once 'bootstrap.php';



if (Auth::check()) {
    header('Location: ' . Auth::getDashboard($_SESSION['role_id']));
    exit;
}

$errors = [];
$success = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Rate limiting على التسجيل — منع brute force email enumeration
    $rlKey = RateLimiter::buildEndpointKey('register');
    if (RateLimiter::isLocked($rlKey, 'register')) {
        $errors[] = 'محاولات كثيرة. حاول مرة أخرى لاحقاً.';
    } elseif (!Auth::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $errors[] = 'طلب غير صالح.';
    } else {
        $v = Validator::make($_POST, [
            'username' => 'required|min:3|max:100',
            'email'    => 'required|email',
            'password' => 'required|min:8|confirmed',
        ]);

        $username = Security::sanitizeString($_POST['username'] ?? '', 100);
        $email    = strtolower(trim($_POST['email'] ?? ''));
        $password = $_POST['password'] ?? '';
        $phone    = Security::sanitizeString($_POST['phone'] ?? '', 20);
        $role     = (int)($_POST['role'] ?? ROLE_STUDENT);

        if ($v->fails()) { $errors = array_values(array_column($v->errors(), 0)); }
        $errors = array_merge($errors, Security::validatePassword($password));
        // المعلمون يُضافون من قبل الإدارة فقط — منع self-registration كمعلم
        if (!in_array($role, [ROLE_PARENT, ROLE_STUDENT])) $role = ROLE_STUDENT;

        if (empty($errors)) {
            require_once 'app/Models/BaseModel.php';
            require_once 'app/Models/UserModel.php';
            $userModel = new UserModel();

            if ($userModel->emailExists($email)) {
                $errors[] = 'البريد الإلكتروني مستخدم بالفعل';
            } elseif (!empty($userModel->where('username', $username))) {
                $errors[] = 'اسم المستخدم مستخدم بالفعل';
            } else {
                $newId = $userModel->create([
                    'username' => $username,
                    'email'    => $email,
                    'password' => Auth::hashPassword($password),
                    'role_id'  => $role,
                    'phone'    => $phone ?: null,
                ]);
                if ($newId) {
                    Notify::welcomeUser($newId, $email, $username);
                    Auth::logActivity('register', 'user', $newId);
                    Logger::security('REGISTER_OK', ['user_id' => $newId, 'email' => $email]);
                    RateLimiter::hit($rlKey, 'register');
                    $success = true;
                } else {
                    $errors[] = 'حدث خطأ أثناء إنشاء الحساب. حاول مرة أخرى.';
                }
            }
        }
    }
}
