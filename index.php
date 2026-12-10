<?php
require_once 'bootstrap.php';
if (Auth::check()) { header('Location: ' . Auth::getDashboard($_SESSION['role_id'])); exit; }
$db = Database::getInstance();
// v_dashboard_stats view — single query replaces 4 separate COUNTs
$_raw = $db->fetchOne("SELECT * FROM v_dashboard_stats");
$stats = [
    'courses'  => (int)($_raw['published_courses'] ?? 0),
    'students' => (int)($_raw['students']          ?? 0),
    'teachers' => (int)($_raw['teachers']          ?? 0),
    'inst'     => (int)($_raw['institutions']      ?? 0),
];
$featuredCourses = $db->fetchAll(
    "SELECT c.*, u.username as instructor_name,
     c.cached_enroll_count as enroll_count,
     c.cached_lesson_count as lesson_count
     FROM courses c JOIN users u ON c.instructor_id=u.user_id
     WHERE c.is_published=TRUE ORDER BY c.created_at DESC LIMIT 6"
);
$emojiMap = ['تقنية'=>'💻','أعمال'=>'📊','علوم'=>'🔬','لغات'=>'🌍','رياضيات'=>'🔢','تصميم'=>'🎨','صحة'=>'🏥'];
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<title>رؤية Roya — بوابة المعرفة لمستقبل مشرق</title>
<link rel="stylesheet" href="css/style.css">
<style nonce="<?= Security::getNonce() ?>">
/* ======== HERO ======== */
.hero {
  position: relative;
  background: linear-gradient(145deg, var(--navy-dark) 0%, var(--navy) 60%, #1A4A72 100%);
  min-height: 100vh;
  display: flex;
  align-items: center;
  overflow: hidden;
}

/* نقوش الزخارف السودانية في الخلفية */
.hero-pattern {
  position: absolute; inset: 0;
  opacity: 0.06;
  background-image:
    repeating-linear-gradient(45deg,  var(--gold) 0px, var(--gold) 1px, transparent 1px, transparent 28px),
    repeating-linear-gradient(-45deg, var(--gold) 0px, var(--gold) 1px, transparent 1px, transparent 28px);
  pointer-events: none;
}
/* توهج ذهبي */
.hero-glow {
  position: absolute;
  width: 700px; height: 700px;
  background: radial-gradient(circle, rgba(200,150,46,0.15) 0%, transparent 65%);
  top: -200px; left: -150px;
  pointer-events: none;
}
.hero-glow-2 {
  position: absolute;
  width: 500px; height: 500px;
  background: radial-gradient(circle, rgba(200,150,46,0.08) 0%, transparent 70%);
  bottom: -100px; right: 10%;
  pointer-events: none;
}

.hero-inner {
  position: relative; z-index: 2;
  max-width: 1200px;
  margin: 0 auto;
  padding: 80px 40px;
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 60px;
  align-items: center;
}

.hero-text { }
.hero-badge {
  display: inline-flex; align-items: center; gap: 8px;
  background: rgba(200,150,46,0.18);
  border: 1px solid rgba(200,150,46,0.4);
  color: var(--gold-light);
  padding: 7px 18px;
  border-radius: var(--radius-full);
  font-size: 13px; font-weight: 700;
  margin-bottom: 28px;
  animation: fadeUp 0.8s ease both;
}
.hero-title {
  font-size: clamp(36px, 4.5vw, 58px);
  font-weight: 900;
  color: white;
  line-height: 1.18;
  margin-bottom: 12px;
  animation: fadeUp 0.9s ease 0.1s both;
  font-family: 'Noto Naskh Arabic', serif;
}
.hero-title span { color: var(--gold); }
.hero-title-en {
  font-size: 18px; font-weight: 700;
  color: rgba(255,255,255,0.75);
  margin-bottom: 20px;
  animation: fadeUp 1s ease 0.2s both;
}
.hero-desc {
  font-size: 16px;
  color: rgba(255,255,255,0.7);
  line-height: 1.8;
  margin-bottom: 36px;
  animation: fadeUp 1s ease 0.3s both;
}
.hero-btns {
  display: flex; gap: 14px; flex-wrap: wrap;
  animation: fadeUp 1s ease 0.4s both;
}

/* الإحصائيات في Hero */
.hero-stats {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 16px;
  animation: fadeUp 1s ease 0.5s both;
  margin-top: 48px;
  border-top: 1px solid rgba(200,150,46,0.2);
  padding-top: 32px;
}
.hero-stat {
  display: flex; align-items: center; gap: 12px;
}
.hero-stat-num {
  font-size: 32px; font-weight: 900;
  color: var(--gold);
  line-height: 1;
}
.hero-stat-label { font-size: 13px; color: rgba(255,255,255,0.6); margin-top: 3px; font-weight: 600; }

/* بطاقة الكورس في Hero */
.hero-visual {
  animation: fadeUp 1s ease 0.2s both;
  position: relative;
}
.hero-card {
  background: rgba(255,255,255,0.07);
  border: 1px solid rgba(200,150,46,0.25);
  border-radius: var(--radius-lg);
  padding: 24px;
  backdrop-filter: blur(12px);
}
.hero-card-logo {
  display: flex; align-items: center; gap: 14px;
  margin-bottom: 24px;
}
.hero-mini-sun {
  width: 52px; height: 52px;
  background: linear-gradient(135deg, var(--gold), var(--gold-light));
  border-radius: 50%;
  display: flex; align-items: center; justify-content: center;
  font-size: 24px;
  box-shadow: 0 4px 20px rgba(200,150,46,0.4);
}
.hero-card h3 { font-size: 18px; font-weight: 900; color: white; }
.hero-card p  { font-size: 13px; color: rgba(255,255,255,0.6); }
.hero-features-list {
  display: flex; flex-direction: column; gap: 12px;
  margin-bottom: 24px;
}
.hero-feat {
  display: flex; align-items: center; gap: 12px;
  padding: 12px 16px;
  background: rgba(255,255,255,0.05);
  border-radius: var(--radius-sm);
  border: 1px solid rgba(255,255,255,0.08);
  font-size: 13px; color: rgba(255,255,255,0.85);
  font-weight: 600;
}
.hero-feat .f-icon {
  width: 32px; height: 32px;
  background: rgba(200,150,46,0.2);
  border-radius: 8px;
  display: flex; align-items: center; justify-content: center;
  font-size: 16px; flex-shrink: 0;
}

/* ======== SECTIONS ======== */
.section { padding: 80px 24px; }
.container { max-width: 1200px; margin: 0 auto; }
.section-centered { text-align: center; max-width: 600px; margin: 0 auto 48px; }
.section-eyebrow {
  display: inline-block;
  font-size: 12px; font-weight: 800;
  color: var(--gold-dark);
  text-transform: uppercase; letter-spacing: 2px;
  margin-bottom: 12px;
  padding: 4px 14px;
  background: var(--gold-pale);
  border-radius: var(--radius-full);
  border: 1px solid rgba(200,150,46,0.3);
}
.section-title-big {
  font-size: clamp(24px,3vw,38px);
  font-weight: 900;
  color: var(--navy);
  margin-bottom: 14px;
  font-family: 'Noto Naskh Arabic', serif;
}
.section-title-big span { color: var(--gold-dark); }
.section-sub { font-size: 16px; color: var(--mid); line-height: 1.8; }

/* ======== FEATURE CARDS ======== */
.features-grid { display: grid; grid-template-columns: repeat(auto-fit,minmax(240px,1fr)); gap: 20px; }
.feature-card {
  padding: 32px 24px;
  background: var(--white);
  border-radius: var(--radius-lg);
  border: 1px solid var(--border);
  border-top: 3px solid var(--gold);
  transition: var(--transition);
  text-align: center;
}
.feature-card:hover {
  transform: translateY(-5px);
  box-shadow: var(--shadow-lg);
  border-top-color: var(--navy);
}
.feature-icon {
  width: 68px; height: 68px;
  border-radius: 20px;
  display: flex; align-items: center; justify-content: center;
  font-size: 30px; margin: 0 auto 18px;
  background: linear-gradient(135deg, var(--gold-pale), var(--cream-2));
  border: 1px solid rgba(200,150,46,0.2);
}
.feature-title { font-size: 16px; font-weight: 800; color: var(--navy); margin-bottom: 8px; }
.feature-desc  { font-size: 14px; color: var(--mid); line-height: 1.7; }

/* ======== ROLES SECTION ======== */
.roles-grid { display: grid; grid-template-columns: repeat(auto-fit,minmax(200px,1fr)); gap: 16px; }
.role-card {
  padding: 28px 20px;
  border-radius: var(--radius-lg);
  text-align: center;
  transition: var(--transition);
  cursor: pointer;
  border: 2px solid transparent;
  position: relative;
  overflow: hidden;
}
.role-card::before {
  content: '';
  position: absolute; bottom: 0; left: 0; right: 0;
  height: 3px;
  background: linear-gradient(90deg, transparent, var(--gold), transparent);
  transform: scaleX(0); transition: var(--transition);
}
.role-card:hover::before { transform: scaleX(1); }
.role-card:hover { transform: translateY(-4px); box-shadow: var(--shadow-md); border-color: var(--gold); }
.role-icon { font-size: 46px; margin-bottom: 12px; }
.role-title { font-size: 16px; font-weight: 900; margin-bottom: 8px; }
.role-desc  { font-size: 13px; line-height: 1.7; opacity: 0.8; }

/* ======== CTA ======== */
.cta-section {
  background: linear-gradient(145deg, var(--navy-dark), var(--navy));
  padding: 90px 24px;
  text-align: center;
  position: relative;
  overflow: hidden;
}
.cta-section::before {
  content: '';
  position: absolute; inset: 0;
  opacity: 0.05;
  background-image:
    repeating-linear-gradient(45deg, var(--gold) 0px, var(--gold) 1px, transparent 1px, transparent 30px),
    repeating-linear-gradient(-45deg, var(--gold) 0px, var(--gold) 1px, transparent 1px, transparent 30px);
}
.cta-inner { position: relative; z-index: 1; }
.cta-section h2 { font-size: 38px; font-weight: 900; color: white; margin-bottom: 16px; font-family: 'Noto Naskh Arabic',serif; }
.cta-section p  { font-size: 17px; color: rgba(255,255,255,0.75); margin-bottom: 36px; }

@keyframes fadeUp {
  from { opacity: 0; transform: translateY(20px); }
  to   { opacity: 1; transform: translateY(0); }
}

@media(max-width:900px) {
  .hero-inner { grid-template-columns: 1fr; gap: 36px; padding: 60px 24px; }
  .hero-visual { display: none; }
}
@media(max-width:640px) {
  .hero-stats { grid-template-columns: 1fr 1fr; }
  .hero-title { font-size: 34px; }
}
</style>
</head>
<body>

<!-- ===== HEADER ===== -->
<header class="site-header">
  <a href="index.php" class="site-logo">
    <div class="logo-icon">
      <div class="logo-sun"></div>
      <div class="logo-book"></div>
    </div>
    <div class="logo-text-wrap">
      <span class="logo-ar">رؤية</span>
      <span class="logo-en">Roya</span>
    </div>
  </a>
  <nav class="header-nav">
    <a href="#features"  class="nav-link">المميزات</a>
    <a href="#courses"   class="nav-link">الكورسات</a>
    <a href="#roles"     class="nav-link">من نخدم؟</a>
    <a href="login.php"    class="btn btn-outline-white btn-sm">دخول</a>
    <a href="register.php" class="btn btn-primary btn-sm">ابدأ الآن</a>
  </nav>
</header>

<!-- ===== HERO ===== -->
<section class="hero">
  <div class="hero-pattern"></div>
  <div class="hero-glow"></div>
  <div class="hero-glow-2"></div>
  <div class="hero-inner">
    <div class="hero-text">
      <div class="hero-badge">🌟 منصة تعليمية سودانية متكاملة</div>
      <h1 class="hero-title">بوابة <span>المعرفة</span><br>لمستقبل مشرق</h1>
      <p class="hero-title-en">Roya: Empowering Sudan's Next Generation</p>
      <p class="hero-desc">
        استكشف كورسات معتمدة متجذّرة في تراثنا الثقافي الغني.<br>
        ابدأ رحلتك نحو التميّز الأكاديمي والمهني اليوم.
      </p>
      <div class="hero-btns">
        <a href="register.php" class="btn btn-primary btn-xl">بدء التعلم Start</a>
        <a href="login.php"    class="btn btn-outline-white btn-xl">تسجيل الدخول</a>
      </div>
      <div class="hero-stats">
        <div class="hero-stat">
          <div>
            <div class="hero-stat-num"><?= number_format($stats['courses']) ?>+</div>
            <div class="hero-stat-label">كورس تعليمي</div>
          </div>
        </div>
        <div class="hero-stat">
          <div>
            <div class="hero-stat-num"><?= number_format($stats['students']) ?>+</div>
            <div class="hero-stat-label">طالب مسجّل</div>
          </div>
        </div>
        <div class="hero-stat">
          <div>
            <div class="hero-stat-num"><?= number_format($stats['teachers']) ?>+</div>
            <div class="hero-stat-label">أستاذ متخصص</div>
          </div>
        </div>
        <div class="hero-stat">
          <div>
            <div class="hero-stat-num"><?= number_format($stats['inst']) ?>+</div>
            <div class="hero-stat-label">مؤسسة تعليمية</div>
          </div>
        </div>
      </div>
    </div>

    <!-- Visual Card -->
    <div class="hero-visual">
      <div class="hero-card">
        <div class="hero-card-logo">
          <div class="hero-mini-sun">☀️</div>
          <div>
            <div style="font-size:20px;font-weight:900;color:white;font-family:'Noto Naskh Arabic',serif;">رؤية</div>
            <div style="font-size:12px;color:var(--gold-light);letter-spacing:2px;">ROYA PLATFORM</div>
          </div>
        </div>
        <div class="hero-features-list">
          <div class="hero-feat"><div class="f-icon">🏫</div> إدارة مؤسسية شاملة</div>
          <div class="hero-feat"><div class="f-icon">🎬</div> محتوى تعليمي متعدد الأنواع</div>
          <div class="hero-feat"><div class="f-icon">👨‍👩‍👧</div> متابعة أولياء الأمور</div>
          <div class="hero-feat"><div class="f-icon">📊</div> تقارير وتحليلات فورية</div>
          <div class="hero-feat"><div class="f-icon">🔔</div> إشعارات ذكية للجميع</div>
          <div class="hero-feat"><div class="f-icon">📜</div> شهادات إتمام معتمدة</div>
        </div>
        <div style="padding:14px;background:rgba(200,150,46,0.12);border-radius:var(--radius-sm);border:1px solid rgba(200,150,46,0.25);text-align:center;">
          <div style="font-size:12px;color:rgba(255,255,255,0.6);margin-bottom:6px;">انضم اليوم — مجاناً</div>
          <a href="register.php" class="btn btn-primary btn-full">🚀 ابدأ الآن</a>
        </div>
      </div>
    </div>
  </div>
</section>

<!-- ===== FEATURES ===== -->
<section class="section" id="features" style="background:var(--lighter);">
  <div class="container">
    <div class="section-centered">
      <div class="section-eyebrow">لماذا رؤية؟</div>
      <h2 class="section-title-big">كل ما تحتاجه<br>في <span>منصة واحدة</span></h2>
      <p class="section-sub">مبنية بأحدث التقنيات لتوفير تجربة تعليمية متكاملة وآمنة لكل الجهات التعليمية</p>
    </div>
    <div class="features-grid">
      <div class="feature-card">
        <div class="feature-icon">🏫</div>
        <div class="feature-title">إدارة مؤسسية شاملة</div>
        <div class="feature-desc">لوحة تحكم مخصصة لكل مؤسسة مع صلاحيات مرنة وقابلة للتخصيص</div>
      </div>
      <div class="feature-card">
        <div class="feature-icon">🎬</div>
        <div class="feature-title">محتوى تعليمي متنوع</div>
        <div class="feature-desc">فيديوهات، ملفات صوتية، نصوص، اختبارات تفاعلية في مكان واحد</div>
      </div>
      <div class="feature-card">
        <div class="feature-icon">📊</div>
        <div class="feature-title">تقارير وتحليلات</div>
        <div class="feature-desc">متابعة التقدم الدراسي والحضور والدرجات بتقارير آنية تفصيلية</div>
      </div>
      <div class="feature-card">
        <div class="feature-icon">👨‍👩‍👧</div>
        <div class="feature-title">متابعة أولياء الأمور</div>
        <div class="feature-desc">لوحة خاصة لمتابعة الأبناء أكاديمياً ومالياً وتقديم الطلبات الرسمية</div>
      </div>
      <div class="feature-card">
        <div class="feature-icon">🔐</div>
        <div class="feature-title">أمان وحماية متقدمة</div>
        <div class="feature-desc">صلاحيات متعددة المستويات، تشفير كامل، وحماية من الاختراقات</div>
      </div>
      <div class="feature-card">
        <div class="feature-icon">📱</div>
        <div class="feature-title">يعمل على كل الأجهزة</div>
        <div class="feature-desc">تجربة مثالية على الهاتف واللوحي والحاسوب دون تطبيق إضافي</div>
      </div>
      <div class="feature-card">
        <div class="feature-icon">🔔</div>
        <div class="feature-title">إشعارات ذكية</div>
        <div class="feature-desc">تنبيهات فورية للواجبات والدرجات والإعلانات لجميع المستخدمين</div>
      </div>
      <div class="feature-card">
        <div class="feature-icon">📜</div>
        <div class="feature-title">شهادات معتمدة</div>
        <div class="feature-desc">إصدار شهادات رقمية قابلة للتحقق عند إتمام الكورسات بنجاح</div>
      </div>
    </div>
  </div>
</section>

<!-- ===== COURSES ===== -->
<?php if (!empty($featuredCourses)): ?>
<section class="section" id="courses">
  <div class="container">
    <div class="section-centered">
      <div class="section-eyebrow">ابدأ التعلم</div>
      <h2 class="section-title-big">أحدث <span>الكورسات</span> المتاحة</h2>
    </div>
    <div class="courses-grid">
      <?php foreach ($featuredCourses as $c):
        $emoji = $emojiMap[$c['category']] ?? '📚';
        $navyShades = ['#1B3A5C','#2A5080','#112336','#1A4A72','#0F2540'];
        $color = $navyShades[crc32($c['category']??'') % count($navyShades)];
      ?>
      <a href="course_detail.php?id=<?= $c['course_id'] ?>" class="course-card">
        <div class="course-thumb" style="background:linear-gradient(145deg,<?= $color ?>,#1B3A5C);">
          <?php if ($c['thumbnail_url']): ?>
            <img src="<?= htmlspecialchars($c['thumbnail_url']) ?>" alt="">
          <?php else: ?>
            <span style="font-size:62px;position:relative;z-index:1;"><?= $emoji ?></span>
          <?php endif; ?>
          <?php if ($c['price']==0): ?>
            <span class="course-badge badge badge-gold">مجاني</span>
          <?php endif; ?>
        </div>
        <div class="course-info">
          <div class="course-category"><?= htmlspecialchars($c['category']??'عام') ?></div>
          <div class="course-title"><?= htmlspecialchars($c['title']) ?></div>
          <div class="course-desc"><?= htmlspecialchars($c['description']??'') ?></div>
          <div class="course-instructor">
            <div class="avatar" style="width:22px;height:22px;font-size:10px;"><?= mb_substr($c['instructor_name'],0,1) ?></div>
            <?= htmlspecialchars($c['instructor_name']) ?>
          </div>
          <div class="course-meta" style="margin-top:10px;">
            <span>📚 <?= $c['lesson_count'] ?> درس</span>
            <span>⏱ <?= $c['duration_hours'] ?>س</span>
            <span>👥 <?= $c['enroll_count'] ?></span>
            <span class="badge badge-navy"><?= htmlspecialchars($c['level']) ?></span>
          </div>
        </div>
        <div class="course-footer">
          <span class="course-price <?= $c['price']==0?'free':'' ?>">
            <?= $c['price']==0 ? '🆓 مجاني' : number_format($c['price'],2).' '.$c['currency'] ?>
          </span>
          <span class="btn btn-navy btn-sm">سجّل الآن</span>
        </div>
      </a>
      <?php endforeach; ?>
    </div>
    <div style="text-align:center;margin-top:36px;">
      <a href="login.php" class="btn btn-outline btn-lg">عرض جميع الكورسات ←</a>
    </div>
  </div>
</section>
<?php endif; ?>

<!-- ===== ROLES ===== -->
<section class="section" id="roles" style="background:var(--lighter);">
  <div class="container">
    <div class="section-centered">
      <div class="section-eyebrow">للجميع</div>
      <h2 class="section-title-big">منصة <span>تخدم</span> الجميع</h2>
      <p class="section-sub">نظام متعدد المستويات يناسب كل دور في العملية التعليمية</p>
    </div>
    <div class="roles-grid">
      <div class="role-card" style="background:var(--gold-pale);" onclick="location.href='login.php'">
        <div class="role-icon">👑</div>
        <div class="role-title" style="color:var(--gold-dark);">المالك والمدير</div>
        <div class="role-desc" style="color:var(--gold-dark);">إدارة شاملة للمنصة والمؤسسات والتقارير المالية والتعليمية</div>
      </div>
      <div class="role-card" style="background:var(--navy-50);" onclick="location.href='login.php'">
        <div class="role-icon">🏫</div>
        <div class="role-title" style="color:var(--navy);">المؤسسات التعليمية</div>
        <div class="role-desc" style="color:var(--navy);">إدارة الطلاب والأساتذة، الرسوم والطلبات والإعلانات</div>
      </div>
      <div class="role-card" style="background:var(--success-light);" onclick="location.href='login.php'">
        <div class="role-icon">👨‍🏫</div>
        <div class="role-title" style="color:var(--success);">الأساتذة</div>
        <div class="role-desc" style="color:var(--success);">رفع محتوى تعليمي، إنشاء اختبارات، تقييم الطلاب وتسجيل الدرجات</div>
      </div>
      <div class="role-card" style="background:var(--warning-light);" onclick="location.href='login.php'">
        <div class="role-icon">👨‍👩‍👧</div>
        <div class="role-title" style="color:var(--warning);">أولياء الأمور</div>
        <div class="role-desc" style="color:var(--warning);">متابعة التقدم الدراسي، الحضور، ورفع إيصالات الدفع</div>
      </div>
      <div class="role-card" style="background:var(--info-light);" onclick="location.href='register.php'">
        <div class="role-icon">🎓</div>
        <div class="role-title" style="color:var(--info);">الطلاب</div>
        <div class="role-desc" style="color:var(--info);">الوصول للمحتوى التعليمي، الاختبارات، ومتابعة النتائج</div>
      </div>
    </div>
  </div>
</section>

<!-- ===== CTA ===== -->
<section class="cta-section">
  <div class="cta-inner">
    <div style="font-size:52px;margin-bottom:16px;">🎓</div>
    <h2>ابدأ رحلتك التعليمية اليوم</h2>
    <p>انضم لمئات الطلاب والمؤسسات التي تثق بمنصة رؤية</p>
    <div style="display:flex;gap:14px;justify-content:center;flex-wrap:wrap;">
      <a href="register.php" class="btn btn-primary btn-xl">🎓 إنشاء حساب مجاني</a>
      <a href="login.php"    class="btn btn-outline-white btn-xl">تسجيل الدخول</a>
    </div>
  </div>
</section>

<!-- ===== FOOTER ===== -->
<footer class="site-footer">
  <div class="footer-logo">رؤية | Roya</div>
  <div>بوابة المعرفة لمستقبل مشرق — منصة تعليمية إلكترونية متكاملة</div>
  <div style="margin-top:12px;display:flex;gap:20px;justify-content:center;flex-wrap:wrap;font-size:12px;">
    <a href="mailto:<?= APP_EMAIL ?>"><?= APP_EMAIL ?></a>
    <span>|</span>
    <span><?= APP_PHONE ?></span>
    <span>|</span>
    <span>&copy; <?= date('Y') ?> جميع الحقوق محفوظة</span>
  </div>
</footer>

<script src="js/app.js"></script>
</body>
</html>
