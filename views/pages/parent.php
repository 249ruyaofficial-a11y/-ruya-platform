<?php
// =====================================================
// parent_page.php — View Only
// Business Logic → ParentController::index()
// =====================================================
if (!defined('RUYA_ROOT')) {
    // وصول مباشر للـ view — يجب أن يأتي عبر Router فقط
    define('RUYA_ROOT', dirname(__DIR__, 2));
    require_once RUYA_ROOT . '/bootstrap.php';
    (new ParentController())->index();
    exit;
}
$pageTitle = 'لوحة ولي الأمر';
$pageLabel = '👨‍👩‍👧 لوحة ولي الأمر';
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
        <div class="sidebar-user-role">👨‍👩‍👧 ولي أمر</div>
      </div>
    </div>

    <!-- اختيار الطالب -->
    <?php if (count($children) > 1): ?>
    <div style="padding:0 16px 12px;">
      <label class="form-label" style="color:#94a3b8;">الطالب</label>
      <select class="form-control" style="font-size:13px;"
              onchange="window.location='?tab=<?= $active_tab ?>&child_id='+this.value">
        <?php foreach ($children as $ch): ?>
        <option value="<?= $ch['user_id'] ?>" <?= $ch['user_id']==$selected_child?'selected':'' ?>>
          <?= htmlspecialchars($ch['username']) ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>
    <?php endif; ?>

    <div class="sidebar-section">
      <div class="sidebar-label">المتابعة</div>
      <a href="?tab=overview&child_id=<?= $selected_child ?>"  class="sidebar-item <?= $active_tab=='overview'?'active':'' ?>"><span class="icon">📊</span><span class="label">نظرة عامة</span></a>
      <a href="?tab=courses&child_id=<?= $selected_child ?>"   class="sidebar-item <?= $active_tab=='courses'?'active':'' ?>"><span class="icon">📚</span><span class="label">الكورسات</span></a>
      <a href="?tab=grades&child_id=<?= $selected_child ?>"    class="sidebar-item <?= $active_tab=='grades'?'active':'' ?>"><span class="icon">📝</span><span class="label">النتائج</span></a>
      <a href="?tab=attendance&child_id=<?= $selected_child ?>" class="sidebar-item <?= $active_tab=='attendance'?'active':'' ?>"><span class="icon">📅</span><span class="label">الحضور</span></a>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">الإجراءات</div>
      <a href="?tab=receipts&child_id=<?= $selected_child ?>"  class="sidebar-item <?= $active_tab=='receipts'?'active':'' ?>"><span class="icon">💳</span><span class="label">إيصالات الدفع</span></a>
      <a href="?tab=requests&child_id=<?= $selected_child ?>"  class="sidebar-item <?= $active_tab=='requests'?'active':'' ?>"><span class="icon">📋</span><span class="label">الطلبات</span></a>
    </div>
    <div class="sidebar-bottom">
      <a href="index.php" class="btn btn-ghost btn-full btn-sm" style="color:#94a3b8;">🏠 الرئيسية</a>
    </div>
  </aside>

  <main class="main-content">
    <?php if ($msgText): ?>
    <div class="alert alert-<?= $msgType ?>" data-autohide="4000"><?= $msgText ?></div>
    <?php endif; ?>

    <?php if (!$selected_child || empty($children)): ?>
    <div class="empty-state card" style="padding:60px;">
      <div class="icon">👨‍👩‍👧</div>
      <h3>لا يوجد طلاب مرتبطون</h3>
      <p>تواصل مع إدارة المؤسسة لربط حسابك بحساب أبنائك</p>
    </div>
    <?php else: ?>

    <!-- معلومات الطالب -->
    <div class="card" style="margin-bottom:20px;">
      <div class="card-body" style="display:flex;align-items:center;gap:16px;">
        <div class="avatar avatar-xl"><?= htmlspecialchars(mb_substr($childData['username']??'ط',0,1), ENT_QUOTES, 'UTF-8') ?></div>
        <div>
          <div style="font-size:20px;font-weight:900;"><?= htmlspecialchars($childData['username']??'') ?></div>
          <div style="font-size:13px;color:var(--mid);">📧 <?= htmlspecialchars($childData['email']??'') ?></div>
          <?php foreach ($childInstitutions as $inst): ?>
          <span class="badge badge-primary" style="margin-top:6px;">🏫 <?= htmlspecialchars($inst['name']) ?></span>
          <?php endforeach; ?>
        </div>
        <div style="margin-right:auto;display:flex;gap:16px;flex-wrap:wrap;">
          <div style="text-align:center;">
            <div style="font-size:22px;font-weight:900;color:var(--primary);"><?= count($childCourses) ?></div>
            <div style="font-size:12px;color:var(--mid);">كورس</div>
          </div>
          <div style="text-align:center;">
            <div style="font-size:22px;font-weight:900;color:var(--success);"><?= count($childGrades) ?></div>
            <div style="font-size:12px;color:var(--mid);">تقييم</div>
          </div>
          <?php if ($attendanceStats && $attendanceStats['total'] > 0): ?>
          <div style="text-align:center;">
            <div style="font-size:22px;font-weight:900;color:var(--accent);">
              <?= round($attendanceStats['present_count']/$attendanceStats['total']*100) ?>%
            </div>
            <div style="font-size:12px;color:var(--mid);">حضور</div>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>

    <?php if ($active_tab === 'overview'): ?>
    <!-- ===== نظرة عامة ===== -->
    <h2 class="section-title" style="margin-bottom:16px;">📊 نظرة عامة على مستوى <?= htmlspecialchars($childData['username']??'') ?></h2>

    <!-- الكورسات المسجّلة -->
    <div class="section-header"><h3 class="section-title" style="font-size:16px;">📚 الكورسات</h3></div>
    <div class="courses-grid" style="grid-template-columns:repeat(auto-fill,minmax(240px,1fr));margin-bottom:24px;">
      <?php foreach (array_slice($childCourses,0,4) as $i=>$c):
        $pct = $c['total_lessons']>0 ? round($c['done_lessons']/$c['total_lessons']*100) : 0;
        $emojis=['💻','🌐','📱','🔬','🎨','📐']; ?>
      <div class="enrolled-card">
        <div class="enrolled-thumb" style="background:linear-gradient(135deg,var(--primary),#7c3aed);height:100px;">
          <?= $emojis[$i%count($emojis)] ?>
        </div>
        <div class="enrolled-body">
          <div class="enrolled-title"><?= htmlspecialchars($c['title']) ?></div>
          <div class="enrolled-instructor">👨‍🏫 <?= htmlspecialchars($c['instructor_name']) ?></div>
          <div style="margin-bottom:8px;">
            <div style="display:flex;justify-content:space-between;font-size:12px;font-weight:700;margin-bottom:4px;">
              <span>التقدم</span><span><?= $pct ?>%</span>
            </div>
            <div class="progress-bar"><div class="progress-fill" style="width:<?= $pct ?>%"></div></div>
            <div style="font-size:11px;color:var(--mid);margin-top:3px;"><?= $c['done_lessons'] ?>/<?= $c['total_lessons'] ?> درس</div>
          </div>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (empty($childCourses)): ?>
      <div class="empty-state" style="grid-column:1/-1;padding:32px;"><div class="icon">📚</div><p>لم يلتحق بأي كورس</p></div>
      <?php endif; ?>
    </div>

    <!-- آخر النتائج -->
    <?php if (!empty($childGrades)): ?>
    <div class="section-header"><h3 class="section-title" style="font-size:16px;">📝 آخر النتائج</h3></div>
    <div class="card" style="margin-bottom:20px;">
      <div class="table-wrap">
        <table>
          <thead><tr><th>المادة</th><th>نوع التقييم</th><th>الدرجة</th><th>من</th><th>التقدير</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach (array_slice($childGrades,0,5) as $g):
            $pct2 = $g['max_score']>0 ? round($g['score']/$g['max_score']*100) : 0;
            $letter = $pct2>=90?'A+':($pct2>=80?'A':($pct2>=70?'B':($pct2>=60?'C':($pct2>=50?'D':'F'))));
            $color  = $pct2>=60?'badge-success':'badge-danger'; ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($g['course_title']) ?></td>
            <td><span class="badge badge-mid"><?= ['exam'=>'اختبار','midterm'=>'نصفي','final'=>'نهائي','quiz'=>'مسابقة','assignment'=>'واجب','participation'=>'مشاركة'][$g['grade_type']] ?? $g['grade_type'] ?></span></td>
            <td style="font-weight:900;font-size:16px;color:<?= $pct2>=60?'var(--success)':'var(--danger)' ?>;"><?= $g['score'] ?></td>
            <td style="color:var(--mid);"><?= $g['max_score'] ?></td>
            <td><span class="badge <?= $color ?>"><?= $letter ?></span></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($g['graded_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'courses'): ?>
    <!-- ===== الكورسات الكاملة ===== -->
    <div class="section-header"><h2 class="section-title">📚 كورسات <?= htmlspecialchars($childData['username']??'') ?></h2></div>
    <div class="courses-grid">
      <?php foreach ($childCourses as $i=>$c):
        $pct = $c['total_lessons']>0 ? round($c['done_lessons']/$c['total_lessons']*100) : 0;
        $emojis=['💻','🌐','📱','🔬','🎨','📐','🧮','🔐']; ?>
      <div class="enrolled-card">
        <div class="enrolled-thumb" style="background:linear-gradient(135deg,var(--primary),var(--primary-dark));height:120px;">
          <?= $emojis[$i%count($emojis)] ?>
        </div>
        <div class="enrolled-body">
          <div class="enrolled-title"><?= htmlspecialchars($c['title']) ?></div>
          <div class="enrolled-instructor">👨‍🏫 <?= htmlspecialchars($c['instructor_name']) ?></div>
          <div>
            <div style="display:flex;justify-content:space-between;font-size:12px;font-weight:700;margin-bottom:4px;">
              <span>التقدم</span><span class="<?= $pct==100?'badge badge-success':'badge badge-info' ?>"><?= $pct ?>%</span>
            </div>
            <div class="progress-bar"><div class="progress-fill <?= $pct==100?'green':'' ?>" style="width:<?= $pct ?>%"></div></div>
            <div style="font-size:11px;color:var(--mid);margin-top:3px;"><?= $c['done_lessons'] ?>/<?= $c['total_lessons'] ?> درس مكتمل</div>
          </div>
          <div style="font-size:12px;color:var(--mid);margin-top:8px;">📅 التحاق: <?= date('d/m/Y',strtotime($c['enrolled_at'])) ?></div>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (empty($childCourses)): ?>
      <div class="empty-state" style="grid-column:1/-1;"><div class="icon">📚</div><p>لا توجد كورسات</p></div>
      <?php endif; ?>
    </div>

    <?php elseif ($active_tab === 'grades'): ?>
    <!-- ===== النتائج ===== -->
    <div class="section-header"><h2 class="section-title">📝 نتائج <?= htmlspecialchars($childData['username']??'') ?></h2></div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>المادة</th><th>نوع التقييم</th><th>الدرجة</th><th>من</th><th>النسبة</th><th>التقدير</th><th>الأستاذ</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($childGrades as $g):
            $pct2 = $g['max_score']>0 ? round($g['score']/$g['max_score']*100) : 0;
            $letter = $pct2>=90?'A+':($pct2>=80?'A':($pct2>=70?'B':($pct2>=60?'C':($pct2>=50?'D':'F')))); ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($g['course_title']) ?></td>
            <td><span class="badge badge-mid"><?= ['exam'=>'اختبار','midterm'=>'نصفي','final'=>'نهائي','quiz'=>'مسابقة','assignment'=>'واجب','participation'=>'مشاركة'][$g['grade_type']] ?? $g['grade_type'] ?></span></td>
            <td style="font-weight:900;font-size:17px;color:<?= $pct2>=60?'var(--success)':'var(--danger)' ?>;"><?= $g['score'] ?></td>
            <td style="color:var(--mid);"><?= $g['max_score'] ?></td>
            <td>
              <div style="display:flex;align-items:center;gap:8px;">
                <div class="progress-bar" style="width:80px;"><div class="progress-fill <?= $pct2<60?'red':'' ?>" style="width:<?= $pct2 ?>%"></div></div>
                <span style="font-size:12px;font-weight:700;"><?= $pct2 ?>%</span>
              </div>
            </td>
            <td><span class="badge <?= $pct2>=60?'badge-success':'badge-danger' ?>"><?= $letter ?></span></td>
            <td style="font-size:13px;"><?= htmlspecialchars($g['teacher_name']) ?></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($g['graded_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($childGrades)): ?>
          <tr><td colspan="8"><div class="empty-state" style="padding:32px;"><div class="icon">📝</div><p>لا توجد نتائج بعد</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'attendance'): ?>
    <!-- ===== الحضور ===== -->
    <div class="section-header"><h2 class="section-title">📅 سجل الحضور</h2></div>
    <?php if ($attendanceStats && $attendanceStats['total'] > 0):
      $attendPct = round($attendanceStats['present_count']/$attendanceStats['total']*100); ?>
    <div class="stats-grid" style="margin-bottom:20px;">
      <div class="stat-card"><div class="stat-icon green">✅</div><div><div class="stat-value"><?= $attendanceStats['present_count'] ?></div><div class="stat-label">حضور (آخر 30 يوم)</div></div></div>
      <div class="stat-card"><div class="stat-icon red">❌</div><div><div class="stat-value"><?= $attendanceStats['absent_count'] ?></div><div class="stat-label">غياب</div></div></div>
      <div class="stat-card"><div class="stat-icon blue">📊</div><div><div class="stat-value"><?= $attendPct ?>%</div><div class="stat-label">نسبة الحضور</div></div></div>
    </div>
    <?php else: ?>
    <div class="card"><div class="empty-state"><div class="icon">📅</div><h3>لا يوجد سجل حضور</h3></div></div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'receipts'): ?>
    <!-- ===== إيصالات الدفع ===== -->
    <div class="section-header">
      <h2 class="section-title">💳 إيصالات الدفع</h2>
    </div>
    <!-- نموذج رفع إيصال جديد -->
    <div class="card" style="margin-bottom:20px;">
      <div class="card-header"><h3>➕ رفع إيصال دفع جديد</h3></div>
      <div class="card-body">
        <form method="POST" enctype="multipart/form-data">
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">المبلغ</label>
              <input type="number" name="amount" class="form-control" placeholder="0.00" step="0.01" min="0">
            </div>
            <?php if (!empty($childInstitutions)): ?>
            <div class="form-group">
              <label class="form-label">المؤسسة</label>
              <select name="institution_id" class="form-control">
                <option value="">— اختر المؤسسة —</option>
                <?php foreach ($childInstitutions as $inst): ?>
                <option value="<?= $inst['institution_id'] ?>"><?= htmlspecialchars($inst['name']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <?php endif; ?>
          </div>
          <div class="form-group">
            <label class="form-label">البيان / الوصف</label>
            <input type="text" name="description" class="form-control" placeholder="مثال: رسوم الفصل الثاني">
          </div>
          <div class="form-group">
            <label class="form-label">صورة الإيصال</label>
            <input type="file" name="receipt_file" class="form-control" accept="image/*,application/pdf" data-preview="receipt-preview">
            <div id="receipt-preview"></div>
            <div class="form-hint">JPG أو PNG أو PDF - حتى 10MB</div>
          </div>
          <button type="submit" name="submit_receipt" class="btn btn-primary">💳 رفع الإيصال</button>
        </form>
      </div>
    </div>
    <!-- سجل الإيصالات -->
    <div class="card">
      <div class="card-header"><h3>📄 سجل الإيصالات</h3></div>
      <div class="table-wrap">
        <table>
          <thead><tr><th>المبلغ</th><th>البيان</th><th>الحالة</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($childReceipts as $r): ?>
          <tr>
            <td style="font-weight:700;"><?= $r['amount'] ? number_format($r['amount'],2).' '.$r['currency'] : '—' ?></td>
            <td><?= htmlspecialchars($r['description']??'') ?></td>
            <td><span class="badge <?= ['pending'=>'badge-warning','verified'=>'badge-success','rejected'=>'badge-danger'][$r['status']] ?? 'badge-mid' ?>">
              <?= ['pending'=>'⏳ معلّق','verified'=>'✅ مقبول','rejected'=>'❌ مرفوض'][$r['status']] ?? $r['status'] ?>
            </span></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($r['uploaded_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($childReceipts)): ?>
          <tr><td colspan="4"><div class="empty-state" style="padding:24px;"><div class="icon">💳</div><p>لا توجد إيصالات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'requests'): ?>
    <!-- ===== الطلبات ===== -->
    <div class="section-header"><h2 class="section-title">📋 الطلبات</h2></div>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-header"><h3>➕ تقديم طلب جديد</h3></div>
      <div class="card-body">
        <form method="POST">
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
            <?php if (!empty($childInstitutions)): ?>
            <div class="form-group">
              <label class="form-label">المؤسسة</label>
              <select name="institution_id" class="form-control">
                <option value="">— اختر —</option>
                <?php foreach ($childInstitutions as $inst): ?>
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
            <textarea name="req_desc" class="form-control" rows="3" placeholder="اشرح طلبك بالتفصيل..."></textarea>
          </div>
          <button type="submit" name="submit_request" class="btn btn-primary">📋 تقديم الطلب</button>
        </form>
      </div>
    </div>
    <div class="card">
      <div class="card-header"><h3>📄 طلباتك السابقة</h3></div>
      <div class="table-wrap">
        <table>
          <thead><tr><th>العنوان</th><th>النوع</th><th>الحالة</th><th>الرد</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($childRequests as $r): ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($r['title']) ?></td>
            <td><span class="badge badge-mid"><?= ['medical_excuse'=>'🏥 طبي','certificate'=>'📜 شهادة','transcript'=>'📄 درجات','other'=>'📋 آخر'][$r['type']] ?? $r['type'] ?></span></td>
            <td><span class="badge <?= ['pending'=>'badge-warning','approved'=>'badge-success','rejected'=>'badge-danger','processing'=>'badge-info'][$r['status']] ?? 'badge-mid' ?>">
              <?= ['pending'=>'⏳','approved'=>'✅','rejected'=>'❌','processing'=>'🔄'][$r['status']] ?? '' ?> <?= $r['status'] ?>
            </span></td>
            <td style="font-size:13px;color:var(--mid);"><?= htmlspecialchars($r['response_notes']??'—') ?></td>
            <td style="font-size:13px;"><?= date('d/m/Y',strtotime($r['created_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($childRequests)): ?>
          <tr><td colspan="5"><div class="empty-state" style="padding:24px;"><div class="icon">📋</div><p>لا توجد طلبات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>
    <?php endif; // end if selected_child ?>
  </main>
</div>

<nav class="mobile-nav">
  <a href="?tab=overview&child_id=<?= $selected_child ?>"  class="mobile-nav-item <?= $active_tab=='overview'?'active':'' ?>"><span class="icon">📊</span>عامة</a>
  <a href="?tab=courses&child_id=<?= $selected_child ?>"   class="mobile-nav-item <?= $active_tab=='courses'?'active':'' ?>"><span class="icon">📚</span>كورسات</a>
  <a href="?tab=grades&child_id=<?= $selected_child ?>"    class="mobile-nav-item <?= $active_tab=='grades'?'active':'' ?>"><span class="icon">📝</span>نتائج</a>
  <a href="?tab=receipts&child_id=<?= $selected_child ?>"  class="mobile-nav-item <?= $active_tab=='receipts'?'active':'' ?>"><span class="icon">💳</span>إيصالات</a>
  <a href="?tab=requests&child_id=<?= $selected_child ?>"  class="mobile-nav-item <?= $active_tab=='requests'?'active':'' ?>"><span class="icon">📋</span>طلبات</a>
</nav>

<script src="js/app.js"></script>
</body>
</html>
