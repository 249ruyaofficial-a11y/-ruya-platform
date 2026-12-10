<?php
require_once 'bootstrap.php';
if (Auth::check()) { header('Location: ' . Auth::getDashboard($_SESSION['role_id'])); exit; }
$error = '';
$redirect = $_GET['redirect'] ?? '';
// FIX H2: منع Open Redirect — local paths only (v16)
// نتحقق: يبدأ بـ / وليس // وليس /javascript: أو أي protocol
// ونُضيف APP_URL prefix عند التوجيه لضمان أننا داخل نفس الـ host
$redirect = (
    $redirect !== '' &&
    str_starts_with($redirect, '/') &&
    !str_starts_with($redirect, '//') &&
    !preg_match('/^\/[a-z][a-z0-9+\-.]*:/i', $redirect)  // block /javascript: /data: etc
) ? $redirect : '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $error = 'طلب غير صالح. أعد المحاولة.';
    } else {
        // Basic validation before Auth::login
        $v = Validator::make($_POST, ['email' => 'required|email', 'password' => 'required']);
        if ($v->fails()) {
            $error = $v->firstError();
        } else {
            $result = Auth::login(trim($_POST['email']), $_POST['password'] ?? '');
        if ($result['success']) {
            // FIX H2: بناء URL كامل مع APP_URL لضمان عدم الـ open redirect
            $destPath = !empty($redirect) ? $redirect : Auth::getDashboard($result['user']['role_id']);
            $dest = rtrim(defined('APP_URL') ? APP_URL : '', '/') . $destPath;
            header('Location: ' . $dest); exit;
        } else { $error = $result['error']; }
        }
    }
}
$csrf = Auth::csrfToken();
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<meta name="csrf-token" content="<?= Auth::csrfToken() ?>">
<title>تسجيل الدخول — رؤية Roya</title>
<link rel="stylesheet" href="css/style.css">
<style nonce="<?= Security::getNonce() ?>">
body {
  background: var(--navy-dark);
  display: flex; align-items: stretch;
  min-height: 100vh; margin: 0;
  position: relative; overflow: hidden;
}
/* زخرفة الخلفية */
body::before {
  content: '';
  position: fixed; inset: 0;
  opacity: 0.05;
  background-image:
    repeating-linear-gradient(45deg, var(--gold) 0,var(--gold) 1px, transparent 1px, transparent 30px),
    repeating-linear-gradient(-45deg,var(--gold) 0,var(--gold) 1px, transparent 1px, transparent 30px);
  pointer-events: none;
}

.login-wrap {
  display: grid;
  grid-template-columns: 1fr 460px;
  width: 100%; min-height: 100vh;
  position: relative; z-index: 1;
}

/* اللوحة اليمنى - البراند */
.brand-panel {
  background: linear-gradient(155deg, var(--navy-dark) 0%, var(--navy) 70%, #1A4A72 100%);
  display: flex; flex-direction: column;
  justify-content: space-between;
  padding: 52px 48px;
  position: relative; overflow: hidden;
}
.brand-panel::after {
  content: '';
  position: absolute; left: 0; top: 0; bottom: 0;
  width: 3px;
  background: linear-gradient(180deg, transparent, var(--gold), transparent);
}
/* الشمس الكبيرة في الخلفية */
.brand-sun-bg {
  position: absolute;
  width: 500px; height: 500px;
  background: radial-gradient(circle, rgba(200,150,46,0.12) 0%, transparent 70%);
  top: -100px; right: -100px;
  border-radius: 50%;
  pointer-events: none;
}

.brand-logo-big {
  display: flex; align-items: center; gap: 16px;
  text-decoration: none;
}
.brand-sun-icon {
  width: 62px; height: 62px;
  background: linear-gradient(135deg, var(--gold), var(--gold-light));
  border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-size: 28px;
  box-shadow: 0 6px 24px rgba(200,150,46,0.45);
  animation: sunGlow 3s ease-in-out infinite;
}
.brand-name-ar { font-size: 30px; font-weight: 900; color: var(--gold); font-family: 'Noto Naskh Arabic',serif; }
.brand-name-en { font-size: 14px; color: rgba(255,255,255,0.5); letter-spacing: 3px; text-transform: uppercase; }

.brand-headline {
  font-size: 38px; font-weight: 900; color: white; line-height: 1.25;
  font-family: 'Noto Naskh Arabic', serif;
}
.brand-headline span { color: var(--gold); }
.brand-sub { font-size: 15px; color: rgba(255,255,255,0.6); margin-top: 14px; line-height: 1.8; }

.brand-features { display: flex; flex-direction: column; gap: 14px; }
.brand-feat {
  display: flex; align-items: center; gap: 14px;
  padding: 14px 18px;
  background: rgba(255,255,255,0.05);
  border-radius: var(--radius-sm);
  border: 1px solid rgba(200,150,46,0.15);
}
.brand-feat .f-icon {
  width: 38px; height: 38px; flex-shrink: 0;
  background: rgba(200,150,46,0.18);
  border-radius: 10px;
  display: flex; align-items: center; justify-content: center;
  font-size: 18px;
}
.brand-feat-text { font-size: 14px; color: rgba(255,255,255,0.8); font-weight: 600; }
.brand-bottom { font-size: 12px; color: rgba(255,255,255,0.3); }

/* اللوحة اليسرى - النموذج */
.form-panel {
  background: var(--warm-white);
  display: flex; flex-direction: column;
  justify-content: center;
  padding: 52px 44px;
  border-right: none;
}

.form-header { margin-bottom: 36px; }
.form-logo-mini {
  display: flex; align-items: center; gap: 10px;
  margin-bottom: 20px;
}
.mini-sun {
  width: 40px; height: 40px;
  background: linear-gradient(135deg, var(--gold), var(--gold-light));
  border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-size: 18px;
  box-shadow: 0 3px 12px rgba(200,150,46,0.3);
}
.form-header h1 { font-size: 28px; font-weight: 900; color: var(--navy); }
.form-header p  { font-size: 14px; color: var(--mid); margin-top: 6px; }

/* الخط الفاصل الذهبي */
.gold-line {
  width: 48px; height: 3px;
  background: linear-gradient(90deg, var(--gold), var(--gold-light));
  border-radius: 2px;
  margin-bottom: 28px;
}

/* حسابات تجريبية */
.demo-section { margin-top: 28px; }
.demo-title {
  font-size: 11px; font-weight: 800;
  color: var(--gold-dark); text-transform: uppercase;
  letter-spacing: 1.5px; margin-bottom: 10px;
}
.demo-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 6px; }
.demo-btn {
  display: flex; align-items: center; gap: 8px;
  padding: 8px 12px;
  border-radius: var(--radius-sm);
  border: 1.5px solid var(--border);
  background: white; font-family: inherit;
  font-size: 12px; font-weight: 700;
  color: var(--navy); cursor: pointer;
  transition: var(--transition-sm);
  text-align: right;
}
.demo-btn:hover {
  background: var(--gold-pale);
  border-color: var(--gold);
  color: var(--gold-dark);
}
.demo-btn .demo-icon { font-size: 16px; }

/* toggle password */
.pass-toggle {
  position: absolute; left: 12px; top: 50%;
  transform: translateY(-50%);
  background: none; border: none;
  cursor: pointer; color: var(--mid);
  font-size: 16px; padding: 4px;
  transition: var(--transition-sm);
}
.pass-toggle:hover { color: var(--gold); }

@media(max-width: 800px) {
  .login-wrap { grid-template-columns: 1fr; }
  .brand-panel { display: none; }
  .form-panel { padding: 40px 24px; }
}
</style>
</head>
<body>

<div class="login-wrap">

  <!-- لوحة البراند -->
  <div class="brand-panel">
    <div class="brand-sun-bg"></div>

    <a href="index.php" class="brand-logo-big">
      <div class="brand-sun-icon">☀️</div>
      <div>
        <div class="brand-name-ar">رؤية</div>
        <div class="brand-name-en">Roya</div>
      </div>
    </a>

    <div>
      <h2 class="brand-headline">بوابة <span>المعرفة</span><br>لمستقبل مشرق</h2>
      <p class="brand-sub">Explore accredited online courses deeply rooted in our rich cultural heritage. Start your journey today!</p>
    </div>

    <div class="brand-features">
      <div class="brand-feat">
        <div class="f-icon">🏫</div>
        <div class="brand-feat-text">دعم كامل للمؤسسات التعليمية</div>
      </div>
      <div class="brand-feat">
        <div class="f-icon">👨‍👩‍👧</div>
        <div class="brand-feat-text">متابعة أولياء الأمور للطلاب</div>
      </div>
      <div class="brand-feat">
        <div class="f-icon">📜</div>
        <div class="brand-feat-text">شهادات إتمام معتمدة رقمياً</div>
      </div>
      <div class="brand-feat">
        <div class="f-icon">🔐</div>
        <div class="brand-feat-text">أمان وحماية على مستوى عالمي</div>
      </div>
    </div>

    <p class="brand-bottom">&copy; <?= date('Y') ?> منصة رؤية — جميع الحقوق محفوظة</p>
  </div>

  <!-- لوحة النموذج -->
  <div class="form-panel">
    <div class="form-logo-mini">
      <div class="mini-sun">☀️</div>
      <div>
        <div style="font-size:16px;font-weight:900;color:var(--navy);font-family:'Noto Naskh Arabic',serif;">رؤية</div>
        <div style="font-size:10px;color:var(--gold);letter-spacing:2px;">ROYA</div>
      </div>
    </div>

    <div class="form-header">
      <h1>👋 أهلاً بك</h1>
      <p>سجّل دخولك للوصول إلى لوحتك</p>
    </div>
    <div class="gold-line"></div>

    <?php if ($error): ?>
    <div class="alert alert-danger" data-autohide="5000">⚠️ <?= htmlspecialchars($error) ?></div>
    <?php endif; ?>

    <form method="POST" id="login-form" novalidate>
      <input type="hidden" name="csrf_token" value="<?= $csrf ?>">

      <div class="form-group">
        <label class="form-label">البريد الإلكتروني <span>*</span></label>
        <div class="input-icon-wrap">
          <span class="input-icon">📧</span>
          <input type="email" name="email" id="email" class="form-control"
                 placeholder="example@email.com" required autofocus
                 value="<?= htmlspecialchars($_POST['email'] ?? '') ?>">
        </div>
      </div>

      <div class="form-group">
        <label class="form-label">كلمة المرور <span>*</span></label>
        <div class="input-icon-wrap" style="position:relative;">
          <span class="input-icon">🔐</span>
          <input type="password" name="password" id="password" class="form-control"
                 placeholder="••••••••" required style="padding-left:40px;padding-right:42px;">
          <button type="button" class="pass-toggle" onclick="togglePass()">👁️</button>
        </div>
      </div>

      <button type="submit" class="btn btn-primary btn-full btn-lg" style="margin-top:8px;">
        🚀 تسجيل الدخول
      </button>
    </form>

    <div class="gold-divider" style="margin:20px 0;">أو</div>

    <a href="register.php" class="btn btn-outline btn-full">✨ إنشاء حساب جديد</a>

    <div style="text-align:center;margin-top:14px;">
      <a href="index.php" style="font-size:13px;color:var(--mid);">← العودة للرئيسية</a>
    </div>

    <!-- حسابات تجريبية — تُخفى في الإنتاج -->
    <?php if (!defined("APP_ENV") || APP_ENV !== "production"): ?>
    <div class="demo-section">
      <div class="demo-title">🧪 حسابات تجريبية (كلمة المرور: password)</div>
      <div class="demo-grid">
        <button class="demo-btn" onclick="fillDemo('owner@ruya.edu')"><span class="demo-icon">👑</span>مالك المنصة</button>
        <button class="demo-btn" onclick="fillDemo('institution@ruya.edu')"><span class="demo-icon">🏫</span>مؤسسة</button>
        <button class="demo-btn" onclick="fillDemo('teacher@ruya.edu')"><span class="demo-icon">👨‍🏫</span>أستاذ</button>
        <button class="demo-btn" onclick="fillDemo('student@ruya.edu')"><span class="demo-icon">🎓</span>طالب</button>
        <button class="demo-btn" onclick="fillDemo('parent@ruya.edu')" style="grid-column:span 2;"><span class="demo-icon">👨‍👩‍👧</span>ولي أمر</button>
      </div>
    </div>
    <?php endif; ?>
  </div>
</div>

<script src="js/app.js"></script>
<script nonce="<?= Security::getNonce() ?>">
function togglePass() {
  const p = document.getElementById('password');
  p.type = p.type === 'password' ? 'text' : 'password';
}
function fillDemo(email) {
  document.getElementById('email').value = email;
  document.getElementById('password').value = 'password';
  document.getElementById('login-form').submit();
}
</script>
</body>
</html>
