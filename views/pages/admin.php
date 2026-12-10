<?php
// =====================================================
// admin_page.php — View Only
// Business Logic → AdminController::index()
// لا تضف هنا أي DB queries أو business logic.
// =====================================================
// المتغيرات المتاحة (تُحقَن من AdminController::index()):
// $stats, $msgType, $msgText, $active_tab, $notifCount
// $institutions, $courses, $enrs, $anns, $receipts, $requests, $logs
// =====================================================
if (!defined('RUYA_ROOT')) {
    // وصول مباشر بدون Router — حوّل عبر الـ Controller
    define('RUYA_ROOT', dirname(__DIR__, 2));
    require_once __DIR__ . '/bootstrap.php';
    $ctrl = new AdminController();
    $ctrl->index();
    exit;
}
?>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<meta name="csrf-token" content="<?= Auth::csrfToken() ?>">
<title>لوحة الإدارة - <?= APP_NAME ?></title>
<link rel="stylesheet" href="css/style.css">
</head>
<body>

<header class="site-header">
  <a href="index.php" class="site-logo">
    <div class="logo-icon"><div class="logo-sun"></div><div class="logo-book"></div></div>
    <div class="logo-text-wrap"><span class="logo-ar">رؤية</span><span class="logo-en">Roya</span></div>
  </a>
  <div style="flex:1;padding:0 16px;">
    <span style="font-weight:700;color:var(--dark);">⚙️ لوحة الإدارة</span>
    <?php if ($isOwner): ?><span class="badge badge-danger" style="margin-right:8px;">👑 مالك</span><?php else: ?><span class="badge badge-warning" style="margin-right:8px;">🛡️ مدير</span><?php endif; ?>
  </div>
  <nav class="header-nav">
    <button id="dark-mode-toggle" data-tip="تبديل الوضع الليلي">🌙</button>
    <div style="position:relative;">
      <button class="notif-btn" id="notif-btn">🔔
        <?php if ($notifCount>0): ?><span class="notif-badge"><?= min($notifCount,99) ?></span><?php endif; ?>
      </button>
      <div class="notif-panel" id="notif-panel">
        <div class="card-header"><h3>🔔 الإشعارات</h3></div>
        <?php foreach (Notify::getRecent($uid,6) as $n): ?>
        <div class="notif-item <?= !$n['is_read']?'unread':'' ?>">
          <span class="notif-item-icon">⚙️</span>
          <div>
            <div class="notif-item-title"><?= htmlspecialchars($n['title']) ?></div>
            <div class="notif-item-time"><?= date('d/m H:i',strtotime($n['created_at'])) ?></div>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="avatar" style="font-size:14px;"><?= htmlspecialchars(mb_substr($_SESSION['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
    <span style="font-size:13px;color:var(--mid);"><?= htmlspecialchars($_SESSION['username']) ?></span>
    <a href="logout.php" class="btn btn-ghost btn-sm">خروج</a>
  </nav>
</header>

<div class="dashboard-layout">
  <aside class="sidebar">
    <div class="sidebar-user">
      <div class="avatar avatar-lg"><?= htmlspecialchars(mb_substr($_SESSION['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
      <div>
        <div class="sidebar-user-name"><?= htmlspecialchars($_SESSION['username']) ?></div>
        <div class="sidebar-user-role"><?= $isOwner?'👑 مالك المنصة':'🛡️ مدير' ?></div>
      </div>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">الإدارة الرئيسية</div>
      <a href="?tab=overview"       class="sidebar-item <?= $active_tab=='overview'?'active':'' ?>"><span class="icon">📊</span><span class="label">نظرة عامة</span></a>
      <a href="?tab=institutions"   class="sidebar-item <?= $active_tab=='institutions'?'active':'' ?>"><span class="icon">🏫</span><span class="label">المؤسسات</span><span class="count"><?= $stats['institutions'] ?></span></a>
      <a href="?tab=users"          class="sidebar-item <?= $active_tab=='users'?'active':'' ?>"><span class="icon">👥</span><span class="label">المستخدمون</span><span class="count"><?= $stats['total_users'] ?></span></a>
      <a href="?tab=courses"        class="sidebar-item <?= $active_tab=='courses'?'active':'' ?>"><span class="icon">📚</span><span class="label">الكورسات</span></a>
      <a href="?tab=enrollments"    class="sidebar-item <?= $active_tab=='enrollments'?'active':'' ?>"><span class="icon">📋</span><span class="label">الالتحاقات</span></a>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">المتابعة</div>
      <a href="?tab=receipts"       class="sidebar-item <?= $active_tab=='receipts'?'active':'' ?>"><span class="icon">💳</span><span class="label">الإيصالات</span><?php if($stats['pending_receipts']>0):?><span class="count"><?= $stats['pending_receipts'] ?></span><?php endif;?></a>
      <a href="?tab=requests"       class="sidebar-item <?= $active_tab=='requests'?'active':'' ?>"><span class="icon">📑</span><span class="label">طلبات الطلاب</span><?php if($stats['pending_requests']>0):?><span class="count"><?= $stats['pending_requests'] ?></span><?php endif;?></a>
      <a href="?tab=announcements"  class="sidebar-item <?= $active_tab=='announcements'?'active':'' ?>"><span class="icon">📢</span><span class="label">الإعلانات</span></a>
      <a href="?tab=activity"       class="sidebar-item <?= $active_tab=='activity'?'active':'' ?>"><span class="icon">📈</span><span class="label">سجل النشاط</span></a>
    </div>
    <div class="sidebar-bottom">
      <a href="index.php" class="btn btn-ghost btn-full btn-sm" style="color:#94a3b8;">🏠 الرئيسية</a>
    </div>
  </aside>

  <main class="main-content">
    <?php if ($msgText): ?>
    <div class="alert alert-<?= $msgType ?>" data-autohide="5000"><?= $msgText ?></div>
    <?php endif; ?>

    <?php if ($active_tab === 'overview'): ?>
    <!-- ===== نظرة عامة ===== -->
    <div class="section-header"><h2 class="section-title">📊 إحصائيات المنصة</h2></div>
    <div class="stats-grid">
      <div class="stat-card"><div class="stat-icon blue">👤</div><div><div class="stat-value"><?= $stats['total_users'] ?></div><div class="stat-label">مستخدم</div></div></div>
      <div class="stat-card"><div class="stat-icon green">🎓</div><div><div class="stat-value"><?= $stats['students'] ?></div><div class="stat-label">طالب</div></div></div>
      <div class="stat-card"><div class="stat-icon amber">👨‍🏫</div><div><div class="stat-value"><?= $stats['teachers'] ?></div><div class="stat-label">أستاذ</div></div></div>
      <div class="stat-card"><div class="stat-icon purple">🏫</div><div><div class="stat-value"><?= $stats['institutions'] ?></div><div class="stat-label">مؤسسة</div></div></div>
      <div class="stat-card"><div class="stat-icon indigo">📚</div><div><div class="stat-value"><?= $stats['courses'] ?></div><div class="stat-label">كورس</div></div></div>
      <div class="stat-card"><div class="stat-icon green">✅</div><div><div class="stat-value"><?= $stats['published_courses'] ?></div><div class="stat-label">منشور</div></div></div>
      <div class="stat-card"><div class="stat-icon blue">📋</div><div><div class="stat-value"><?= $stats['enrollments'] ?></div><div class="stat-label">التحاق</div></div></div>
      <div class="stat-card"><div class="stat-icon red">⏳</div><div><div class="stat-value"><?= $stats['pending_receipts']+$stats['pending_requests'] ?></div><div class="stat-label">بانتظار</div></div></div>
    </div>
    <!-- بطاقات روابط سريعة -->
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(200px,1fr));gap:14px;margin-top:8px;">
      <?php
      $quickLinks = [
        ['?tab=institutions','🏫','المؤسسات','إدارة وإضافة المؤسسات'],
        ['?tab=users','👥','المستخدمون','إدارة الحسابات والأدوار'],
        ['?tab=courses','📚','الكورسات','مراجعة ونشر المحتوى'],
        ['?tab=receipts','💳','الإيصالات','مراجعة مدفوعات الرسوم'],
        ['?tab=requests','📑','الطلبات','طلبات الطلاب المعلّقة'],
        ['?tab=announcements','📢','الإعلانات','إدارة الإعلانات'],
      ];
      foreach ($quickLinks as [$url,$icon,$label,$sub]): ?>
      <a href="<?= $url ?>" class="card card-hover" style="text-decoration:none;padding:18px;display:flex;align-items:center;gap:12px;">
        <span style="font-size:26px;"><?= $icon ?></span>
        <div><div style="font-weight:700;font-size:14px;"><?= $label ?></div><div style="font-size:12px;color:var(--mid);"><?= $sub ?></div></div>
      </a>
      <?php endforeach; ?>
    </div>

    <?php elseif ($active_tab === 'institutions'): ?>
    <!-- ===== المؤسسات ===== -->
    <div class="section-header">
      <h2 class="section-title">🏫 المؤسسات التعليمية</h2>
    </div>
    <!-- إضافة مؤسسة -->
    <?php if (Gate::can('institutions.create')): ?>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-header"><h3>➕ إضافة مؤسسة جديدة</h3></div>
      <div class="card-body">
        <form method="POST">
             <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <div class="form-row-3">
            <div class="form-group">
              <label class="form-label">اسم المؤسسة <span>*</span></label>
              <input type="text" name="inst_name" class="form-control" placeholder="اسم المؤسسة" required>
            </div>
            <div class="form-group">
              <label class="form-label">نوع المؤسسة</label>
              <select name="inst_type" class="form-control">
                <option value="school">🏫 مدرسة</option>
                <option value="university">🎓 جامعة</option>
                <option value="training">📚 مركز تدريب</option>
                <option value="other">📋 أخرى</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">الخطة</label>
              <select name="inst_plan" class="form-control">
                <option value="free">مجانية</option>
                <option value="basic">أساسية</option>
                <option value="pro" selected>احترافية</option>
                <option value="enterprise">مؤسسية</option>
              </select>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">البريد الإلكتروني</label>
              <input type="email" name="inst_email" class="form-control" placeholder="contact@institution.edu">
            </div>
            <div class="form-group">
              <label class="form-label">الهاتف</label>
              <input type="text" name="inst_phone" class="form-control" placeholder="+249...">
            </div>
          </div>
          <button type="submit" name="add_institution" class="btn btn-accent">🏫 إضافة المؤسسة</button>
        </form>
      </div>
    </div>
    <?php endif; ?>
    <?php // institutions loaded by AdminController ?>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>المؤسسة</th><th>النوع</th><th>الخطة</th><th>الطلاب</th><th>الأساتذة</th><th>الكورسات</th><th>الحالة</th></tr></thead>
          <tbody>
          <?php foreach ($institutions as $inst): ?>
          <tr>
            <td>
              <div style="font-weight:700;"><?= htmlspecialchars($inst['name']) ?></div>
              <?php if ($inst['email']): ?><div style="font-size:12px;color:var(--mid);"><?= htmlspecialchars($inst['email']) ?></div><?php endif; ?>
            </td>
            <td><span class="badge badge-mid"><?= ['school'=>'🏫 مدرسة','university'=>'🎓 جامعة','training'=>'📚 تدريب','other'=>'📋 أخرى'][$inst['type']] ?? $inst['type'] ?></span></td>
            <td><span class="badge <?= ['free'=>'badge-mid','basic'=>'badge-info','pro'=>'badge-primary','enterprise'=>'badge-purple'][$inst['subscription_plan']] ?? 'badge-mid' ?>"><?= ucfirst($inst['subscription_plan']) ?></span></td>
            <td><?= $inst['student_count'] ?></td>
            <td><?= $inst['teacher_count'] ?></td>
            <td><?= $inst['course_count'] ?></td>
            <td><span class="badge <?= $inst['is_active']?'badge-success':'badge-danger' ?>"><?= $inst['is_active']?'✅ نشطة':'❌ معطّلة' ?></span></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($institutions)): ?>
          <tr><td colspan="7"><div class="empty-state" style="padding:32px;"><div class="icon">🏫</div><p>لا توجد مؤسسات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'users'): ?>
    <!-- ===== المستخدمون ===== -->
    <div class="section-header">
      <h2 class="section-title">👥 المستخدمون</h2>
      <input type="text" class="form-control" placeholder="🔍 بحث بالاسم أو البريد..." style="width:240px;" oninput="filterTable(this,'users-tbl')">
    </div>
    <div class="card">
      <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <h3>👥 المستخدمون</h3>
        <div class="table-search-wrap" style="margin:0;">
          <input type="text" class="table-search-input" data-search-table="users-tbl" placeholder="🔍 بحث في المستخدمين...">
        </div>
      </div>
      <div class="table-wrap table-responsive">
        <?php $users = $controller->getAllUsers(); ?>
        <table id="users-tbl">
          <thead><tr><th>المستخدم</th><th>البريد</th><th>الدور</th><th>الحالة</th><th>آخر دخول</th><th>إجراء</th></tr></thead>
          <tbody>
          <?php foreach ($users as $u): ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:8px;">
                <div class="avatar" style="width:32px;height:32px;font-size:13px;"><?= htmlspecialchars(mb_substr($u['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
                <span style="font-weight:700;"><?= htmlspecialchars($u['username']) ?></span>
              </div>
            </td>
            <td style="font-size:13px;color:var(--mid);"><?= htmlspecialchars($u['email']) ?></td>
            <td>
              <span class="badge <?= [1=>'badge-danger',2=>'badge-danger',3=>'badge-purple',4=>'badge-warning',5=>'badge-accent',6=>'badge-info'][$u['role_id']]??'badge-mid' ?>">
                <?= htmlspecialchars($u['role_label']) ?>
              </span>
            </td>
            <td><span class="badge <?= $u['is_active']?'badge-success':'badge-mid' ?>"><?= $u['is_active']?'✅ نشط':'⏸️ معطّل' ?></span></td>
            <td style="font-size:12px;color:var(--mid);"><?= $u['last_login'] ? date('d/m/Y H:i',strtotime($u['last_login'])) : '—' ?></td>
            <td>
              <?php if ($u['user_id'] != $uid): ?>
              <div class="table-actions">
                <form method="POST" style="display:flex;gap:4px;align-items:center;">
                 <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                  <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                  <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                  <select name="role_id" class="form-control" style="width:110px;padding:4px 8px;font-size:12px;">
                    <?php foreach ([2=>'مدير',3=>'مؤسسة',4=>'أستاذ',5=>'ولي أمر',6=>'طالب'] as $rid=>$rlabel): ?>
                    <option value="<?= $rid ?>" <?= $u['role_id']==$rid?'selected':'' ?>><?= $rlabel ?></option>
                    <?php endforeach; ?>
                  </select>
                  <button type="submit" name="change_role" class="btn btn-primary btn-xs">حفظ</button>
                </form>
                <form method="POST">
             <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                  <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                  <input type="hidden" name="is_active" value="<?= $u['is_active']?0:1 ?>">
                  <button type="submit" name="toggle_user" class="btn btn-ghost btn-xs"><?= $u['is_active']?'تعطيل':'تفعيل' ?></button>
                </form>
                <?php if (!in_array($u['role_id'],[1,2]) && Gate::can('users.delete')): ?>
                <form method="POST" onsubmit="return confirm('حذف المستخدم نهائياً؟')">
                  <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                  <input type="hidden" name="user_id" value="<?= $u['user_id'] ?>">
                  <button type="submit" name="delete_user" class="btn btn-danger btn-xs">حذف</button>
                </form>
                <?php endif; ?>
              </div>
              <?php else: ?>
              <span class="badge badge-info">أنت</span>
              <?php endif; ?>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'courses'): ?>
    <!-- ===== الكورسات ===== -->
    <div class="section-header"><h2 class="section-title">📚 إدارة الكورسات</h2></div>
    <div class="card">
      <div class="table-wrap">
        // courses loaded by AdminController
        <table>
          <thead><tr><th>الكورس</th><th>الأستاذ</th><th>المؤسسة</th><th>الطلاب</th><th>الدروس</th><th>السعر</th><th>الحالة</th><th>إجراء</th></tr></thead>
          <tbody>
          <?php foreach ($courses as $c): ?>
          <tr>
            <td style="font-weight:700;max-width:180px;"><?= htmlspecialchars($c['title']) ?></td>
            <td style="font-size:13px;"><?= htmlspecialchars($c['instructor_name']) ?></td>
            <td style="font-size:13px;"><?= htmlspecialchars($c['inst_name']??'عام') ?></td>
            <td><?= $c['enroll_count'] ?></td>
            <td><?= $c['lesson_count'] ?></td>
            <td style="font-weight:700;color:<?= ($c['price']??0)==0?'var(--success)':'var(--primary)' ?>;"><?= ($c['price']??0)==0?'مجاني':number_format($c['price']).' ر.س' ?></td>
            <td><span class="badge <?= $c['is_published']?'badge-success':'badge-warning' ?>"><?= $c['is_published']?'✅ منشور':'⏳ مسودة' ?></span></td>
            <td>
              <div class="table-actions">
                <a href="course_detail.php?id=<?= $c['course_id'] ?>" target="_blank" class="btn btn-ghost btn-xs">👁️</a>
                <form method="POST">
             <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                  <input type="hidden" name="course_id" value="<?= $c['course_id'] ?>">
                  <input type="hidden" name="publish" value="<?= $c['is_published']?0:1 ?>">
                  <button type="submit" name="toggle_course" class="btn btn-xs <?= $c['is_published']?'btn-ghost':'btn-success' ?>">
                    <?= $c['is_published']?'إخفاء':'نشر' ?>
                  </button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'enrollments'): ?>
    <!-- ===== الالتحاقات ===== -->
    <div class="section-header"><h2 class="section-title">📋 الالتحاقات (آخر 100)</h2></div>
    <div class="card">
      <div class="table-wrap">
        // enrollments loaded by AdminController
        <table>
          <thead><tr><th>الطالب</th><th>الكورس</th><th>حالة الدفع</th><th>تاريخ الالتحاق</th></tr></thead>
          <tbody>
          <?php foreach ($enrs as $e): ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:8px;">
                <div class="avatar" style="width:28px;height:28px;font-size:12px;"><?= htmlspecialchars(mb_substr($e['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
                <div><div style="font-weight:700;font-size:14px;"><?= htmlspecialchars($e['username']) ?></div><div style="font-size:12px;color:var(--mid);"><?= htmlspecialchars($e['email']) ?></div></div>
              </div>
            </td>
            <td><span class="badge badge-info"><?= htmlspecialchars($e['course_title']) ?></span></td>
            <td><span class="badge <?= ['free'=>'badge-success','paid'=>'badge-success','pending'=>'badge-warning','waived'=>'badge-mid'][$e['payment_status']]??'badge-mid' ?>"><?= $e['payment_status'] ?></span></td>
            <td style="font-size:13px;"><?= date('d/m/Y H:i',strtotime($e['enrolled_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($enrs)): ?>
          <tr><td colspan="4"><div class="empty-state" style="padding:24px;"><div class="icon">📭</div><p>لا توجد التحاقات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'announcements'): ?>
    <!-- ===== الإعلانات ===== -->
    <div class="section-header"><h2 class="section-title">📢 الإعلانات</h2></div>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-header"><h3>➕ إضافة إعلان</h3></div>
      <div class="card-body">
        <form method="POST">
             <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <div class="form-group">
            <label class="form-label">عنوان الإعلان <span>*</span></label>
            <input type="text" name="ann_title" class="form-control" placeholder="عنوان الإعلان" required>
          </div>
          <div class="form-group">
            <label class="form-label">محتوى الإعلان <span>*</span></label>
            <textarea name="ann_content" class="form-control" rows="3" placeholder="تفاصيل الإعلان..." required></textarea>
          </div>
          <div style="display:flex;align-items:center;justify-content:space-between;">
            <label style="cursor:pointer;display:flex;align-items:center;gap:8px;font-weight:600;">
              <input type="checkbox" name="is_pinned"> 📌 تثبيت الإعلان
            </label>
            <button type="submit" name="add_announcement" class="btn btn-primary">📢 نشر وإرسال للجميع</button>
          </div>
        </form>
      </div>
    </div>
    <?php
    // announcements loaded by AdminController
    ?>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>العنوان</th><th>الكاتب</th><th>مثبّت</th><th>التاريخ</th><th>حذف</th></tr></thead>
          <tbody>
          <?php foreach ($anns as $a): ?>
          <tr>
            <td>
              <div style="font-weight:700;"><?= htmlspecialchars($a['title']) ?></div>
              <div style="font-size:12px;color:var(--mid);max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"><?= htmlspecialchars($a['content']) ?></div>
            </td>
            <td style="font-size:13px;"><?= htmlspecialchars($a['author_name']??'النظام') ?></td>
            <td><?= $a['is_pinned']?'📌 نعم':'لا' ?></td>
            <td style="font-size:13px;"><?= date('d/m/Y H:i',strtotime($a['post_date'])) ?></td>
            <td>
              <form method="POST" onsubmit="return confirm('حذف هذا الإعلان؟')">
               <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                <input type="hidden" name="ann_id" value="<?= $a['announcement_id'] ?>">
                <button type="submit" name="delete_announcement" class="btn btn-danger btn-xs">🗑️</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($anns)): ?>
          <tr><td colspan="5"><div class="empty-state" style="padding:24px;"><div class="icon">📭</div><p>لا توجد إعلانات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'receipts'): ?>
    <!-- ===== إيصالات الدفع ===== -->
    <div class="section-header"><h2 class="section-title">💳 إيصالات الدفع</h2></div>
    // receipts loaded by AdminController
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>الطالب</th><th>المؤسسة</th><th>المبلغ</th><th>الحالة</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($receipts as $r): ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($r['student_name']) ?></td>
            <td style="font-size:13px;"><?= htmlspecialchars($r['inst_name']??'—') ?></td>
            <td style="font-weight:700;"><?= $r['amount']?number_format($r['amount'],2).' '.$r['currency']:'—' ?></td>
            <td><span class="badge <?= ['pending'=>'badge-warning','verified'=>'badge-success','rejected'=>'badge-danger'][$r['status']]??'badge-mid' ?>"><?= ['pending'=>'⏳ معلّق','verified'=>'✅ مقبول','rejected'=>'❌ مرفوض'][$r['status']]??$r['status'] ?></span></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($r['uploaded_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($receipts)): ?>
          <tr><td colspan="5"><div class="empty-state" style="padding:24px;"><div class="icon">💳</div><p>لا توجد إيصالات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'requests'): ?>
    <!-- ===== طلبات الطلاب ===== -->
    <div class="section-header"><h2 class="section-title">📑 طلبات الطلاب</h2></div>
    // requests loaded by AdminController
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>الطالب</th><th>العنوان</th><th>النوع</th><th>المؤسسة</th><th>الحالة</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($requests as $r): ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($r['student_name']) ?></td>
            <td><?= htmlspecialchars($r['title']) ?></td>
            <td><span class="badge badge-mid"><?= ['medical_excuse'=>'🏥','certificate'=>'📜','transcript'=>'📄','other'=>'📋'][$r['type']]??'' ?> <?= $r['type'] ?></span></td>
            <td style="font-size:13px;"><?= htmlspecialchars($r['inst_name']??'—') ?></td>
            <td><span class="badge <?= ['pending'=>'badge-warning','approved'=>'badge-success','rejected'=>'badge-danger','processing'=>'badge-info'][$r['status']]??'badge-mid' ?>"><?= $r['status'] ?></span></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($r['created_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($requests)): ?>
          <tr><td colspan="6"><div class="empty-state" style="padding:24px;"><div class="icon">📑</div><p>لا توجد طلبات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'activity'): ?>
    <!-- ===== سجل النشاط ===== -->
    <div class="section-header"><h2 class="section-title">📈 سجل النشاط (آخر 50)</h2></div>
    <div class="card">
      <div class="table-wrap">
        // logs loaded by AdminController
        <table>
          <thead><tr><th>المستخدم</th><th>الإجراء</th><th>النوع</th><th>عنوان IP</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($logs as $log): ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($log['username']??'النظام') ?></td>
            <td><span class="badge badge-mid"><?= htmlspecialchars($log['action']) ?></span></td>
            <td style="font-size:13px;color:var(--mid);"><?= htmlspecialchars($log['entity_type']??'—') ?></td>
            <td style="font-size:12px;color:var(--mid);"><?= htmlspecialchars($log['ip_address']??'—') ?></td>
            <td style="font-size:13px;"><?= date('d/m/Y H:i',strtotime($log['created_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($logs)): ?>
          <tr><td colspan="5"><div class="empty-state" style="padding:24px;"><div class="icon">📈</div><p>لا يوجد سجل بعد</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>
  </main>
</div>

<nav class="mobile-nav">
  <a href="?tab=overview"      class="mobile-nav-item <?= $active_tab=='overview'?'active':'' ?>"><span class="icon">📊</span>رئيسية</a>
  <a href="?tab=institutions"  class="mobile-nav-item <?= $active_tab=='institutions'?'active':'' ?>"><span class="icon">🏫</span>مؤسسات</a>
  <a href="?tab=users"         class="mobile-nav-item <?= $active_tab=='users'?'active':'' ?>"><span class="icon">👥</span>مستخدمون</a>
  <a href="?tab=courses"       class="mobile-nav-item <?= $active_tab=='courses'?'active':'' ?>"><span class="icon">📚</span>كورسات</a>
  <a href="?tab=announcements" class="mobile-nav-item <?= $active_tab=='announcements'?'active':'' ?>"><span class="icon">📢</span>إعلانات</a>
</nav>

<script src="js/app.js"></script>
<script nonce="<?= Security::getNonce() ?>">
function filterTable(input, tableId) {
  const filter = input.value.toLowerCase();
  document.getElementById(tableId)?.querySelectorAll('tbody tr').forEach(row => {
    row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
  });
}
</script>
</body>
</html>
