<?php
// =====================================================
// student_page.php — View Only
// Business Logic → StudentController::index()
// =====================================================
if (!defined('RUYA_ROOT')) {
    // وصول مباشر للـ view — يجب أن يأتي عبر Router فقط
    define('RUYA_ROOT', dirname(__DIR__, 2));
    require_once RUYA_ROOT . '/bootstrap.php';
    (new StudentController())->index();
    exit;
}
$pageTitle = 'لوحة الطالب';
$pageLabel = '🎓 لوحة الطالب';
require RUYA_ROOT . '/views/partials/head.php';
?><body>
<?php require RUYA_ROOT . '/views/partials/header.php'; ?>
<?php require RUYA_ROOT . '/views/partials/flash.php'; ?>
<div class="dashboard-layout">
  <aside class="sidebar">
    <div class="sidebar-user">
      <div class="avatar avatar-lg"><?= htmlspecialchars(mb_substr($_SESSION['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
      <div>
        <div class="sidebar-user-name"><?= htmlspecialchars($_SESSION['username']) ?></div>
        <div class="sidebar-user-role">🎓 طالب</div>
        <?php foreach ($myInstitutions as $inst): ?>
        <div style="font-size:10px;color:#64748b;margin-top:2px;">🏫 <?= htmlspecialchars($inst['name']) ?></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">التعلّم</div>
      <a href="?tab=my_courses"    class="sidebar-item <?= $active_tab=='my_courses'?'active':'' ?>"><span class="icon">📚</span><span class="label">كورساتي</span><span class="count"><?= $stats['courses'] ?></span></a>
      <a href="?tab=explore"       class="sidebar-item <?= $active_tab=='explore'?'active':'' ?>"><span class="icon">🔍</span><span class="label">استكشاف</span></a>
      <a href="?tab=grades"        class="sidebar-item <?= $active_tab=='grades'?'active':'' ?>"><span class="icon">📊</span><span class="label">نتائجي</span></a>
      <a href="?tab=quizzes"       class="sidebar-item <?= $active_tab=='quizzes'?'active':'' ?>"><span class="icon">📝</span><span class="label">اختباراتي</span></a>
      <a href="?tab=certificates"  class="sidebar-item <?= $active_tab=='certificates'?'active':'' ?>"><span class="icon">🏆</span><span class="label">شهاداتي</span><span class="count"><?= $stats['certs'] ?></span></a>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">الخدمات</div>
      <a href="?tab=requests"      class="sidebar-item <?= $active_tab=='requests'?'active':'' ?>"><span class="icon">📋</span><span class="label">طلباتي</span></a>
      <a href="?tab=announcements" class="sidebar-item <?= $active_tab=='announcements'?'active':'' ?>"><span class="icon">📢</span><span class="label">الإعلانات</span></a>
    </div>
    <div class="sidebar-bottom">
      <a href="courses.php" class="btn btn-primary btn-full btn-sm" style="margin-bottom:8px;">🔍 استعرض الكورسات</a>
      <a href="index.php" class="btn btn-ghost btn-full btn-sm" style="color:#94a3b8;">🏠 الرئيسية</a>
    </div>
  </aside>

  <main class="main-content">
    <?php if ($msgText): ?>
    <div class="alert alert-<?= $msgType ?>" data-autohide="4000"><?= $msgText ?></div>
    <?php endif; ?>

    <?php if ($active_tab === 'my_courses'): ?>
    <!-- ===== كورساتي ===== -->
    <div class="stats-grid">
      <div class="stat-card"><div class="stat-icon blue">📚</div><div><div class="stat-value"><?= $stats['courses'] ?></div><div class="stat-label">كورس مسجّل</div></div></div>
      <div class="stat-card"><div class="stat-icon green">✅</div><div><div class="stat-value"><?= $stats['lessons'] ?></div><div class="stat-label">درس مكتمل</div></div></div>
      <div class="stat-card"><div class="stat-icon amber">🏆</div><div><div class="stat-value"><?= $stats['completed'] ?></div><div class="stat-label">كورس مكتمل</div></div></div>
      <div class="stat-card"><div class="stat-icon purple">🎖️</div><div><div class="stat-value"><?= $stats['certs'] ?></div><div class="stat-label">شهادة</div></div></div>
    </div>

    <div class="section-header">
      <h2 class="section-title">📚 كورساتي</h2>
      <a href="?tab=explore" class="btn btn-outline btn-sm">+ الالتحاق بكورس</a>
    </div>

    <?php if (!empty($myCourses)): ?>
    <div class="courses-grid">
      <?php $emojis=['💻','🌐','📱','🔬','🎨','📐','🧮','🔐']; $i=0;
      foreach ($myCourses as $c):
        $pct = $c['total_lessons']>0 ? round($c['done_lessons']/$c['total_lessons']*100) : 0;
        $emoji = $emojis[$i++%count($emojis)]; ?>
      <div class="enrolled-card">
        <div class="enrolled-thumb" style="background:linear-gradient(135deg,var(--primary),#7c3aed);"><?= $emoji ?></div>
        <div class="enrolled-body">
          <div class="enrolled-title"><?= htmlspecialchars($c['title']) ?></div>
          <div class="enrolled-instructor">👨‍🏫 <?= htmlspecialchars($c['instructor_name']) ?></div>
          <div>
            <div style="display:flex;justify-content:space-between;font-size:12px;font-weight:700;margin-bottom:4px;">
              <span>التقدم</span>
              <span class="<?= $pct==100?'badge badge-success':'' ?>"><?= $pct ?>%</span>
            </div>
            <div class="progress-bar"><div class="progress-fill <?= $pct==100?'green':'' ?>" style="width:<?= $pct ?>%"></div></div>
            <div style="font-size:11px;color:var(--mid);margin-top:3px;"><?= $c['done_lessons'] ?>/<?= $c['total_lessons'] ?> درس</div>
          </div>
          <div class="enrolled-footer" style="margin-top:12px;">
            <a href="course_detail.php?id=<?= $c['course_id'] ?>" class="btn btn-primary btn-full btn-sm">
              <?= $pct==0?'▶️ ابدأ':($pct==100?'🔄 مراجعة':'▶️ متابعة') ?>
            </a>
          </div>
          <?php if ($c['certificate_issued']): ?>
          <a href="?tab=certificates" class="btn btn-ghost btn-full btn-sm" style="margin-top:6px;">🏆 عرض الشهادة</a>
          <?php endif; ?>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="empty-state">
      <div class="icon">📭</div>
      <h3>لم تلتحق بأي كورس بعد</h3>
      <p>استعرض الكورسات المتاحة وابدأ رحلتك التعليمية</p>
      <a href="?tab=explore" class="btn btn-primary" style="margin-top:16px;">🔍 استعرض الكورسات</a>
    </div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'explore'): ?>
    <!-- ===== استكشاف ===== -->
    <div class="section-header">
      <h2 class="section-title">🔍 استكشاف الكورسات</h2>
      <input type="text" class="form-control" placeholder="🔍 بحث..." style="width:200px;" oninput="filterCards(this)">
    </div>
    <div class="courses-grid" id="explore-grid">
    <?php foreach ($allCourses as $i=>$c):
      $emojis=['💻','🌐','📱','🔬','🎨','📐','🧮','🔐','📊','🤖'];
      $emoji = $emojis[$i%count($emojis)]; ?>
    <a href="course_detail.php?id=<?= $c['course_id'] ?>" class="course-card" data-search="<?= strtolower(htmlspecialchars($c['title'].' '.$c['category'])) ?>">
      <div class="course-thumb"><?= $emoji ?>
        <?php if ($c['is_enrolled']): ?><span class="course-badge"><span class="badge badge-success">✅ مسجّل</span></span><?php endif; ?>
      </div>
      <div class="course-info">
        <div class="course-category"><?= htmlspecialchars($c['category']??'عام') ?></div>
        <div class="course-title"><?= htmlspecialchars($c['title']) ?></div>
        <div class="course-desc"><?= htmlspecialchars($c['description']??'') ?></div>
        <div class="course-meta">
          <span>🎓 <?= $c['lesson_count'] ?> درس</span>
          <span>👥 <?= $c['enroll_count'] ?></span>
          <span class="badge badge-mid"><?= htmlspecialchars($c['level']) ?></span>
        </div>
      </div>
      <div class="course-footer">
        <span class="course-price <?= ($c['price']??0)==0?'free':'' ?>"><?= ($c['price']??0)==0?'مجاني':number_format($c['price']).' ر.س' ?></span>
        <span class="btn btn-primary btn-sm"><?= $c['is_enrolled']?'متابعة':'الالتحاق' ?></span>
      </div>
    </a>
    <?php endforeach; ?>
    <?php if (empty($allCourses)): ?>
    <div class="empty-state" style="grid-column:1/-1;"><div class="icon">📭</div><p>لا توجد كورسات متاحة</p></div>
    <?php endif; ?>
    </div>

    <?php elseif ($active_tab === 'grades'): ?>
    <!-- ===== نتائجي ===== -->
    <div class="section-header"><h2 class="section-title">📊 نتائجي وتقييماتي</h2></div>
    <?php if (!empty($myGrades)):
      $avg = count($myGrades)>0 ? array_sum(array_map(fn($g)=>$g['max_score']>0?$g['score']/$g['max_score']*100:0,$myGrades))/count($myGrades) : 0; ?>
    <div class="stats-grid" style="margin-bottom:20px;">
      <div class="stat-card"><div class="stat-icon green">📊</div><div><div class="stat-value"><?= round($avg) ?>%</div><div class="stat-label">متوسط الدرجات</div></div></div>
      <div class="stat-card"><div class="stat-icon blue">📝</div><div><div class="stat-value"><?= count($myGrades) ?></div><div class="stat-label">تقييم</div></div></div>
    </div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>المادة / الكورس</th><th>نوع التقييم</th><th>الدرجة</th><th>النسبة</th><th>التقدير</th><th>الأستاذ</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($myGrades as $g):
            $pct = $g['max_score']>0 ? round($g['score']/$g['max_score']*100) : 0;
            $letter = $pct>=90?'A+':($pct>=80?'A':($pct>=70?'B':($pct>=60?'C':($pct>=50?'D':'F')))); ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($g['course_title']) ?></td>
            <td><span class="badge badge-mid"><?= ['exam'=>'📝 اختبار','midterm'=>'📋 نصفي','final'=>'🎯 نهائي','quiz'=>'❓ مسابقة','assignment'=>'📌 واجب','participation'=>'🙋 مشاركة'][$g['grade_type']] ?? $g['grade_type'] ?></span></td>
            <td style="font-weight:900;font-size:17px;color:<?= $pct>=60?'var(--success)':'var(--danger)' ?>;"><?= $g['score'] ?><small style="font-size:12px;font-weight:400;color:var(--mid);">/<?= $g['max_score'] ?></small></td>
            <td>
              <div style="display:flex;align-items:center;gap:8px;">
                <div class="progress-bar" style="width:70px;"><div class="progress-fill <?= $pct<60?'red':'' ?>" style="width:<?= $pct ?>%"></div></div>
                <span style="font-size:12px;font-weight:700;"><?= $pct ?>%</span>
              </div>
            </td>
            <td><span class="badge <?= $pct>=60?'badge-success':'badge-danger' ?>"><?= $letter ?></span></td>
            <td style="font-size:13px;"><?= htmlspecialchars($g['teacher_name']) ?></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($g['graded_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php else: ?>
    <div class="card"><div class="empty-state"><div class="icon">📊</div><h3>لا توجد نتائج بعد</h3></div></div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'quizzes'): ?>
    <!-- ===== اختباراتي ===== -->
    <div class="section-header"><h2 class="section-title">📝 نتائج اختباراتي</h2></div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>الاختبار</th><th>الكورس</th><th>الدرجة</th><th>النسبة</th><th>النتيجة</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($quizAttempts as $a): ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($a['quiz_title']) ?></td>
            <td style="font-size:13px;"><?= htmlspecialchars($a['course_title']) ?></td>
            <td><?= $a['score'] ?></td>
            <td><?= $a['percentage'] ?>%</td>
            <td><span class="badge <?= $a['passed']?'badge-success':'badge-danger' ?>"><?= $a['passed']?'✅ ناجح':'❌ راسب' ?></span></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($a['attempted_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($quizAttempts)): ?>
          <tr><td colspan="6"><div class="empty-state" style="padding:32px;"><div class="icon">📝</div><p>لم تؤدِ أي اختبار بعد</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'certificates'): ?>
    <!-- ===== شهاداتي ===== -->
    <div class="section-header"><h2 class="section-title">🏆 شهاداتي</h2></div>
    <?php // certs loaded by Controller
    if (!empty($certs)): ?>
    <div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:20px;">
      <?php foreach ($certs as $cert): ?>
      <div class="card" style="background:linear-gradient(135deg,#0f172a,#1e3a8a);color:white;border:none;">
        <div class="card-body" style="text-align:center;padding:32px;">
          <div style="font-size:52px;margin-bottom:12px;">🏆</div>
          <div style="font-size:11px;opacity:0.6;letter-spacing:2px;text-transform:uppercase;margin-bottom:8px;">شهادة إتمام</div>
          <div style="font-size:18px;font-weight:900;margin-bottom:8px;"><?= htmlspecialchars($cert['course_title']) ?></div>
          <div style="font-size:13px;opacity:0.7;">مُنحت لـ: <?= htmlspecialchars($_SESSION['username']) ?></div>
          <div style="font-size:12px;opacity:0.5;margin-top:8px;">📅 <?= date('d/m/Y',strtotime($cert['issued_at'])) ?></div>
          <div style="font-size:10px;opacity:0.4;margin-top:4px;">رقم: <?= htmlspecialchars($cert['cert_number']??'—') ?></div>
          <button onclick="printCert(this)" class="btn btn-accent btn-sm" style="margin-top:16px;">🖨️ طباعة</button>
        </div>
      </div>
      <?php endforeach; ?>
    </div>
    <?php else: ?>
    <div class="card"><div class="empty-state"><div class="icon">🏆</div><h3>لا توجد شهادات بعد</h3><p>أكمل الكورسات للحصول على شهاداتك</p></div></div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'requests'): ?>
    <!-- ===== الطلبات ===== -->
    <div class="section-header"><h2 class="section-title">📋 طلباتي</h2></div>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-header"><h3>➕ طلب جديد</h3></div>
      <div class="card-body">
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">نوع الطلب <span>*</span></label>
              <select name="req_type" class="form-control" required>
                <option value="medical_excuse">🏥 عذر مرضي</option>
                <option value="certificate">📜 شهادة</option>
                <option value="transcript">📄 كشف درجات</option>
                <option value="other">📋 طلب آخر</option>
              </select>
            </div>
            <?php if (!empty($myInstitutions)): ?>
            <div class="form-group">
              <label class="form-label">المؤسسة</label>
              <select name="institution_id" class="form-control">
                <option value="">— اختر —</option>
                <?php foreach ($myInstitutions as $inst): ?>
                <option value="<?= $inst['institution_id'] ?>"><?= htmlspecialchars($inst['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
          </div>
          <div class="form-group">
            <label class="form-label">عنوان الطلب <span>*</span></label>
            <input type="text" name="req_title" class="form-control" placeholder="اكتب عنوان الطلب" required>
          </div>
          <div class="form-group">
            <label class="form-label">التفاصيل</label>
            <textarea name="req_desc" class="form-control" rows="3" placeholder="اشرح طلبك..."></textarea>
          </div>
          <button type="submit" name="submit_request" class="btn btn-primary">📋 تقديم الطلب</button>
        </form>
      </div>
    </div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>العنوان</th><th>النوع</th><th>الحالة</th><th>الرد</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($myRequests as $r): ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($r['title']) ?></td>
            <td><span class="badge badge-mid"><?= ['medical_excuse'=>'🏥','certificate'=>'📜','transcript'=>'📄','other'=>'📋'][$r['type']]??'' ?> <?= $r['type'] ?></span></td>
            <td><span class="badge <?= ['pending'=>'badge-warning','approved'=>'badge-success','rejected'=>'badge-danger','processing'=>'badge-info'][$r['status']]??'badge-mid' ?>">
              <?= ['pending'=>'⏳','approved'=>'✅','rejected'=>'❌','processing'=>'🔄'][$r['status']]??'' ?> <?= $r['status'] ?>
            </span></td>
            <td style="font-size:13px;color:var(--mid);"><?= htmlspecialchars($r['response_notes']??'—') ?></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($r['created_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($myRequests)): ?>
          <tr><td colspan="5"><div class="empty-state" style="padding:24px;"><div class="icon">📋</div><p>لا توجد طلبات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'announcements'): ?>
    <!-- ===== الإعلانات ===== -->
    <div class="section-header"><h2 class="section-title">📢 الإعلانات</h2></div>
    <div class="announce-list">
      <?php foreach ($announcements as $a): ?>
      <div class="announce-item">
        <div class="announce-dot" style="<?= $a['is_pinned']?'background:var(--danger)':'' ?>"></div>
        <div>
          <div class="announce-title">
            <?php if ($a['is_pinned']): ?><span class="announce-pinned">📌 </span><?php endif; ?>
            <?= htmlspecialchars($a['title']) ?>
          </div>
          <div style="font-size:14px;color:var(--dark-3);margin-bottom:4px;"><?= nl2br(htmlspecialchars($a['content'])) ?></div>
          <div class="announce-date">📅 <?= date('d/m/Y',strtotime($a['post_date'])) ?></div>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (empty($announcements)): ?>
      <div class="empty-state"><div class="icon">📭</div><p>لا توجد إعلانات</p></div>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </main>
</div>

<nav class="mobile-nav">
  <a href="?tab=my_courses"    class="mobile-nav-item <?= $active_tab=='my_courses'?'active':'' ?>"><span class="icon">📚</span>كورساتي</a>
  <a href="?tab=explore"       class="mobile-nav-item <?= $active_tab=='explore'?'active':'' ?>"><span class="icon">🔍</span>استكشاف</a>
  <a href="?tab=grades"        class="mobile-nav-item <?= $active_tab=='grades'?'active':'' ?>"><span class="icon">📊</span>نتائج</a>
  <a href="?tab=requests"      class="mobile-nav-item <?= $active_tab=='requests'?'active':'' ?>"><span class="icon">📋</span>طلبات</a>
  <a href="?tab=announcements" class="mobile-nav-item <?= $active_tab=='announcements'?'active':'' ?>"><span class="icon">📢</span>إعلانات</a>
</nav>

<script src="js/app.js"></script>
<script nonce="<?= Security::getNonce() ?>">
function filterCards(input) {
  const filter = input.value.toLowerCase();
  document.querySelectorAll('#explore-grid .course-card').forEach(card => {
    card.style.display = (card.dataset.search||'').includes(filter) ? '' : 'none';
  });
}
function printCert(btn) {
  const card = btn.closest('.card');
  // استخدام blob URL بدلاً من document.write لتجنب XSS
  const style = '<style>body{font-family:Cairo,sans-serif;background:#0f172a;color:white;display:flex;justify-content:center;align-items:center;min-height:100vh;}</style>';
  const html  = '<!DOCTYPE html><html lang="ar" dir="rtl"><head><meta charset="UTF-8"><title>شهادة</title>' + style + '</head><body>' + card.innerHTML + '</body></html>';
  const blob  = new Blob([html], { type: 'text/html;charset=utf-8' });
  const url   = URL.createObjectURL(blob);
  const w     = window.open(url, '_blank');
  if (w) {
    w.addEventListener('load', () => { w.print(); URL.revokeObjectURL(url); });
  }
}
</script>
</body>
</html>
