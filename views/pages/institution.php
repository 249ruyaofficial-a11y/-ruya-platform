<?php
// =====================================================
// institution_page.php — View Only
// Business Logic → InstitutionController::index()
// =====================================================
if (!defined('RUYA_ROOT')) {
    // وصول مباشر للـ view — يجب أن يأتي عبر Router فقط
    define('RUYA_ROOT', dirname(__DIR__, 2));
    require_once RUYA_ROOT . '/bootstrap.php';
    (new InstitutionController())->index();
    exit;
}
$pageTitle = 'لوحة المؤسسة';
$pageLabel = '🏫 لوحة المؤسسة';
require RUYA_ROOT . '/views/partials/head.php';
?><body>
<?php require RUYA_ROOT . '/views/partials/header.php'; ?>
<?php require RUYA_ROOT . '/views/partials/flash.php'; ?>
<div class="dashboard-layout">
  <!-- SIDEBAR -->
  <aside class="sidebar">
    <div class="sidebar-user">
      <div class="avatar avatar-lg"><?= htmlspecialchars(mb_substr($_SESSION['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
      <div>
        <div class="sidebar-user-name"><?= htmlspecialchars($_SESSION['username']) ?></div>
        <div class="sidebar-user-role">🏫 مؤسسة تعليمية</div>
      </div>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">لوحة التحكم</div>
      <a href="?tab=overview" class="sidebar-item <?= $active_tab=='overview'?'active':'' ?>">
        <span class="icon">📊</span><span class="label">نظرة عامة</span>
      </a>
      <a href="?tab=students" class="sidebar-item <?= $active_tab=='students'?'active':'' ?>">
        <span class="icon">🎓</span><span class="label">الطلاب</span>
        <span class="count"><?= $stats['students'] ?? 0 ?></span>
      </a>
      <a href="?tab=teachers" class="sidebar-item <?= $active_tab=='teachers'?'active':'' ?>">
        <span class="icon">👨‍🏫</span><span class="label">الأساتذة</span>
        <span class="count"><?= $stats['teachers'] ?? 0 ?></span>
      </a>
      <a href="?tab=courses" class="sidebar-item <?= $active_tab=='courses'?'active':'' ?>">
        <span class="icon">📚</span><span class="label">الكورسات</span>
      </a>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">المالية والطلبات</div>
      <a href="?tab=receipts" class="sidebar-item <?= $active_tab=='receipts'?'active':'' ?>">
        <span class="icon">💳</span><span class="label">إيصالات الدفع</span>
        <?php if (($stats['pending_receipts'] ?? 0) > 0): ?>
        <span class="count"><?= $stats['pending_receipts'] ?></span>
        <?php endif; ?>
      </a>
      <a href="?tab=requests" class="sidebar-item <?= $active_tab=='requests'?'active':'' ?>">
        <span class="icon">📋</span><span class="label">طلبات الطلاب</span>
        <?php if (($stats['pending_requests'] ?? 0) > 0): ?>
        <span class="count"><?= $stats['pending_requests'] ?></span>
        <?php endif; ?>
      </a>
      <a href="?tab=announcements" class="sidebar-item <?= $active_tab=='announcements'?'active':'' ?>">
        <span class="icon">📢</span><span class="label">الإعلانات</span>
      </a>
      <a href="?tab=subscription" class="sidebar-item <?= $active_tab=='subscription'?'active':'' ?>">
        <span class="icon">💳</span><span class="label">الاشتراك والخطة</span>
      </a>
      <a href="?tab=branding" class="sidebar-item <?= $active_tab=='branding'?'active':'' ?>">
        <span class="icon">🎨</span><span class="label">الهوية البصرية</span>
      </a>
    </div>
    <div class="sidebar-bottom">
      <a href="index.php" class="btn btn-ghost btn-full btn-sm" style="color:#94a3b8;">🏠 الرئيسية</a>
    </div>
  </aside>

  <!-- MAIN -->
  <main class="main-content">
    <?php if ($msgText): ?>
    <div class="alert alert-<?= $msgType ?>" data-autohide="4000"><?= $msgText ?></div>
    <?php endif; ?>

    <?php if ($active_tab === 'overview'): ?>
    <!-- ===== نظرة عامة ===== -->
    <div class="section-header">
      <h2 class="section-title">📊 نظرة عامة - <?= htmlspecialchars($institution['name'] ?? '') ?></h2>
    </div>

    <div class="stats-grid">
      <div class="stat-card">
        <div class="stat-icon green">🎓</div>
        <div><div class="stat-value"><?= $stats['students'] ?? 0 ?></div><div class="stat-label">طالب مسجّل</div></div>
      </div>
      <div class="stat-card">
        <div class="stat-icon blue">👨‍🏫</div>
        <div><div class="stat-value"><?= $stats['teachers'] ?? 0 ?></div><div class="stat-label">أستاذ</div></div>
      </div>
      <div class="stat-card">
        <div class="stat-icon indigo">📚</div>
        <div><div class="stat-value"><?= $stats['courses'] ?? 0 ?></div><div class="stat-label">كورس منشور</div></div>
      </div>
      <div class="stat-card">
        <div class="stat-icon amber">💳</div>
        <div><div class="stat-value"><?= $stats['pending_receipts'] ?? 0 ?></div><div class="stat-label">إيصال معلّق</div></div>
      </div>
      <div class="stat-card">
        <div class="stat-icon red">📋</div>
        <div><div class="stat-value"><?= $stats['pending_requests'] ?? 0 ?></div><div class="stat-label">طلب معلّق</div></div>
      </div>
    </div>

    <!-- أحدث الطلاب -->
    <div class="card">
      <div class="card-header">
        <h3>🎓 أحدث الطلاب المسجّلين</h3>
        <a href="?tab=students" class="btn btn-outline btn-sm">عرض الكل</a>
      </div>
      <div class="table-wrap">
        <table>
          <thead><tr><th>الطالب</th><th>الصف</th><th>الشعبة</th><th>رقم الطالب</th><th>تاريخ الانضمام</th></tr></thead>
          <tbody>
          <?php foreach (array_slice($students, 0, 5) as $s): ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:8px;">
                <div class="avatar" style="width:32px;height:32px;font-size:13px;"><?= htmlspecialchars(mb_substr($s['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
                <div>
                  <div style="font-weight:700;"><?= htmlspecialchars($s['username']) ?></div>
                  <div style="font-size:12px;color:var(--mid);"><?= htmlspecialchars($s['email']) ?></div>
                </div>
              </div>
            </td>
            <td><?= htmlspecialchars($s['grade_level'] ?? '—') ?></td>
            <td><?= htmlspecialchars($s['section'] ?? '—') ?></td>
            <td><span class="badge badge-info"><?= htmlspecialchars($s['student_number'] ?? '—') ?></span></td>
            <td style="font-size:13px;"><?= date('d/m/Y', strtotime($s['joined_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($students)): ?>
          <tr><td colspan="5"><div class="empty-state" style="padding:24px;"><div class="icon">📭</div><p>لا يوجد طلاب بعد</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'students'): ?>
    <!-- ===== الطلاب ===== -->
    <div class="section-header">
      <h2 class="section-title">🎓 الطلاب</h2>
      <div style="display:flex;gap:8px;">
        <input type="text" id="student-search" class="form-control" placeholder="🔍 بحث..." style="width:200px;" oninput="filterTable(this,'students-table')">
      </div>
    </div>
    <div class="card">
      <div class="table-wrap">
        <table id="students-table">
          <thead><tr><th>الطالب</th><th>البريد</th><th>الصف</th><th>الشعبة</th><th>رقم الطالب</th><th>تاريخ الانضمام</th></tr></thead>
          <tbody>
          <?php foreach ($students as $s): ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:8px;">
                <div class="avatar" style="width:32px;height:32px;font-size:13px;"><?= htmlspecialchars(mb_substr($s['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
                <div style="font-weight:700;"><?= htmlspecialchars($s['username']) ?></div>
              </div>
            </td>
            <td style="font-size:13px;color:var(--mid);"><?= htmlspecialchars($s['email']) ?></td>
            <td><?= htmlspecialchars($s['grade_level'] ?? '—') ?></td>
            <td><?= htmlspecialchars($s['section'] ?? '—') ?></td>
            <td><span class="badge badge-info"><?= htmlspecialchars($s['student_number'] ?? '—') ?></span></td>
            <td style="font-size:13px;"><?= date('d/m/Y', strtotime($s['joined_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($students)): ?>
          <tr><td colspan="6"><div class="empty-state" style="padding:32px;"><div class="icon">📭</div><p>لا يوجد طلاب</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'teachers'): ?>
    <!-- ===== الأساتذة ===== -->
    <div class="section-header">
      <h2 class="section-title">👨‍🏫 الأساتذة</h2>
    </div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>الأستاذ</th><th>البريد</th><th>الكورسات</th><th>تاريخ الانضمام</th></tr></thead>
          <tbody>
          <?php foreach ($teachers as $t): ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:8px;">
                <div class="avatar" style="width:32px;height:32px;font-size:13px;"><?= htmlspecialchars(mb_substr($t['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
                <div style="font-weight:700;"><?= htmlspecialchars($t['username']) ?></div>
              </div>
            </td>
            <td style="font-size:13px;color:var(--mid);"><?= htmlspecialchars($t['email']) ?></td>
            <td><span class="badge badge-primary"><?= $t['course_count'] ?> كورس</span></td>
            <td style="font-size:13px;"><?= date('d/m/Y', strtotime($t['joined_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($teachers)): ?>
          <tr><td colspan="4"><div class="empty-state" style="padding:32px;"><div class="icon">👨‍🏫</div><p>لا يوجد أساتذة</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'courses'): ?>
    <!-- ===== الكورسات ===== -->
    <div class="section-header">
      <h2 class="section-title">📚 الكورسات</h2>
    </div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>الكورس</th><th>الأستاذ</th><th>التصنيف</th><th>المستوى</th><th>الطلاب</th><th>الدروس</th><th>الحالة</th></tr></thead>
          <tbody>
          <?php foreach ($courses as $c): ?>
          <tr>
            <td style="font-weight:700;max-width:200px;"><?= htmlspecialchars($c['title']) ?></td>
            <td style="font-size:13px;"><?= htmlspecialchars($c['instructor_name']) ?></td>
            <td><span class="tag"><?= htmlspecialchars($c['category'] ?? '—') ?></span></td>
            <td><span class="badge badge-mid"><?= htmlspecialchars($c['level']) ?></span></td>
            <td><?= $c['enroll_count'] ?></td>
            <td><?= $c['lesson_count'] ?></td>
            <td><span class="badge <?= $c['is_published'] ? 'badge-success' : 'badge-warning' ?>"><?= $c['is_published'] ? '✅ منشور' : '⏳ مسودة' ?></span></td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($courses)): ?>
          <tr><td colspan="7"><div class="empty-state" style="padding:32px;"><div class="icon">📚</div><p>لا توجد كورسات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'receipts'): ?>
    <!-- ===== إيصالات الدفع ===== -->
    <div class="section-header">
      <h2 class="section-title">💳 إيصالات الدفع</h2>
    </div>
    <?php foreach ($receipts as $r): ?>
    <div class="card" style="margin-bottom:12px;">
      <div class="card-body">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;">
          <div>
            <div style="font-weight:800;font-size:16px;margin-bottom:4px;"><?= htmlspecialchars($r['student_name']) ?></div>
            <div style="font-size:13px;color:var(--mid);margin-bottom:8px;"><?= htmlspecialchars($r['student_email']) ?></div>
            <?php if ($r['amount']): ?>
            <div style="font-size:15px;font-weight:700;color:var(--success);">💰 <?= number_format($r['amount'],2) ?> <?= htmlspecialchars($r['currency']) ?></div>
            <?php endif; ?>
            <?php if ($r['description']): ?>
            <div style="font-size:13px;color:var(--dark-3);margin-top:4px;"><?= htmlspecialchars($r['description']) ?></div>
            <?php endif; ?>
            <div style="font-size:12px;color:var(--mid);margin-top:8px;">📅 <?= date('d/m/Y H:i', strtotime($r['uploaded_at'])) ?></div>
          </div>
          <div style="display:flex;flex-direction:column;gap:8px;align-items:flex-end;">
            <span class="badge <?= ['pending'=>'badge-warning','verified'=>'badge-success','rejected'=>'badge-danger'][$r['status']] ?? 'badge-mid' ?>">
              <?= ['pending'=>'⏳ معلّق','verified'=>'✅ مقبول','rejected'=>'❌ مرفوض'][$r['status']] ?? $r['status'] ?>
            </span>
            <?php if ($r['receipt_url']): ?>
            <a href="<?= htmlspecialchars($r['receipt_url']) ?>" target="_blank" class="btn btn-ghost btn-sm">📎 عرض الإيصال</a>
            <?php endif; ?>
            <?php if ($r['status'] === 'pending'): ?>
            <div style="display:flex;gap:6px;">
              <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                <input type="hidden" name="receipt_id" value="<?= $r['receipt_id'] ?>">
                <button type="submit" name="verify_receipt" class="btn btn-success btn-sm">✅ قبول</button>
              </form>
              <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                <input type="hidden" name="receipt_id" value="<?= $r['receipt_id'] ?>">
                <button type="submit" name="reject_receipt" class="btn btn-danger btn-sm">❌ رفض</button>
              </form>
            </div>
            <?php endif; ?>
          </div>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($receipts)): ?>
    <div class="card"><div class="empty-state"><div class="icon">💳</div><h3>لا توجد إيصالات</h3></div></div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'requests'): ?>
    <!-- ===== طلبات الطلاب ===== -->
    <div class="section-header">
      <h2 class="section-title">📋 طلبات الطلاب</h2>
    </div>
    <?php foreach ($requests as $r): ?>
    <div class="card" style="margin-bottom:12px;">
      <div class="card-body">
        <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:16px;flex-wrap:wrap;">
          <div style="flex:1;">
            <div style="display:flex;align-items:center;gap:10px;margin-bottom:8px;">
              <span class="badge <?= ['medical_excuse'=>'badge-danger','certificate'=>'badge-info','transcript'=>'badge-purple','other'=>'badge-mid'][$r['type']] ?? 'badge-mid' ?>">
                <?= ['medical_excuse'=>'🏥 عذر طبي','certificate'=>'📜 شهادة','transcript'=>'📄 كشف درجات','other'=>'📋 طلب آخر'][$r['type']] ?? $r['type'] ?>
              </span>
              <span class="badge <?= ['pending'=>'badge-warning','approved'=>'badge-success','rejected'=>'badge-danger','processing'=>'badge-info'][$r['status']] ?? 'badge-mid' ?>">
                <?= ['pending'=>'⏳ معلّق','approved'=>'✅ موافق','rejected'=>'❌ مرفوض','processing'=>'🔄 قيد المعالجة'][$r['status']] ?? $r['status'] ?>
              </span>
            </div>
            <div style="font-weight:800;font-size:15px;margin-bottom:4px;"><?= htmlspecialchars($r['title']) ?></div>
            <div style="font-size:13px;color:var(--mid);margin-bottom:8px;">👤 <?= htmlspecialchars($r['student_name']) ?></div>
            <?php if ($r['description']): ?>
            <div style="font-size:13px;color:var(--dark-3);"><?= nl2br(htmlspecialchars($r['description'])) ?></div>
            <?php endif; ?>
            <div style="font-size:12px;color:var(--mid);margin-top:8px;">📅 <?= date('d/m/Y H:i', strtotime($r['created_at'])) ?></div>
          </div>
          <?php if ($r['status'] === 'pending'): ?>
          <div style="min-width:240px;">
            <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
              <input type="hidden" name="request_id" value="<?= $r['request_id'] ?>">
              <div class="form-group">
                <label class="form-label">الرد / الملاحظة</label>
                <textarea name="response_notes" class="form-control" rows="2" placeholder="أضف ملاحظة..."></textarea>
              </div>
              <div style="display:flex;gap:6px;">
                <select name="req_status" class="form-control" style="flex:1;">
                  <option value="approved">✅ موافقة</option>
                  <option value="rejected">❌ رفض</option>
                  <option value="processing">🔄 قيد المعالجة</option>
                </select>
                <button type="submit" name="process_request" class="btn btn-primary btn-sm">تحديث</button>
              </div>
            </form>
          </div>
          <?php elseif ($r['response_notes']): ?>
          <div style="background:var(--lighter);border-radius:var(--radius-sm);padding:12px;min-width:200px;">
            <div style="font-size:12px;font-weight:700;color:var(--mid);margin-bottom:4px;">الرد:</div>
            <div style="font-size:13px;"><?= nl2br(htmlspecialchars($r['response_notes'])) ?></div>
          </div>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <?php endforeach; ?>
    <?php if (empty($requests)): ?>
    <div class="card"><div class="empty-state"><div class="icon">📋</div><h3>لا توجد طلبات</h3></div></div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'announcements'): ?>
    <!-- ===== الإعلانات ===== -->
    <div class="section-header">
      <h2 class="section-title">📢 الإعلانات</h2>
    </div>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-header"><h3>➕ إضافة إعلان</h3></div>
      <div class="card-body">
        <form method="POST">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">عنوان الإعلان <span>*</span></label>
              <input type="text" name="ann_title" class="form-control" placeholder="عنوان الإعلان" required>
            </div>
            <div class="form-group" style="display:flex;align-items:flex-end;">
              <label style="display:flex;align-items:center;gap:8px;cursor:pointer;">
                <input type="checkbox" name="is_pinned"> تثبيت الإعلان 📌
              </label>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">محتوى الإعلان <span>*</span></label>
            <textarea name="ann_content" class="form-control" rows="3" placeholder="تفاصيل الإعلان..." required></textarea>
          </div>
          <button type="submit" name="add_announcement" class="btn btn-primary">📢 نشر الإعلان</button>
        </form>
      </div>
    </div>
    <div class="announce-list">
      <?php foreach ($announcements as $a): ?>
      <div class="announce-item">
        <div class="announce-dot" style="<?= $a['is_pinned'] ? 'background:var(--danger)' : '' ?>"></div>
        <div style="flex:1;">
          <div class="announce-title">
            <?php if ($a['is_pinned']): ?><span class="announce-pinned">📌 </span><?php endif; ?>
            <?= htmlspecialchars($a['title']) ?>
          </div>
          <div style="font-size:14px;color:var(--dark-3);margin-bottom:4px;"><?= nl2br(htmlspecialchars($a['content'])) ?></div>
          <div class="announce-date">📅 <?= date('d/m/Y H:i', strtotime($a['post_date'])) ?></div>
        </div>
      </div>
      <?php endforeach; ?>
      <?php if (empty($announcements)): ?>
      <div class="empty-state"><div class="icon">📭</div><p>لا توجد إعلانات</p></div>
      <?php endif; ?>
    </div>

    <?php elseif ($active_tab === 'subscription'): ?>
    <!-- ===== الاشتراك ===== -->
    <?php
    $plans   = (new SubscriptionModel())->allPlans();
    $invoices= $instId ? (new SubscriptionModel())->getInvoices($instId) : [];
    ?>
    <div class="section-header"><h2 class="section-title">💳 الاشتراك والخطة</h2></div>

    <?php if ($currentSub): ?>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-body">
        <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:12px;">
          <div>
            <h3 style="margin:0 0 4px;">خطتك الحالية: <strong><?= htmlspecialchars($currentSub['plan_name']) ?></strong></h3>
            <p style="color:var(--mid);margin:0;">
              الحالة:
              <span class="badge <?= in_array($currentSub['status'],['active','trial'])?'badge-success':'badge-danger' ?>">
                <?= match($currentSub['status']){
                    'active'=>'✅ نشط','trial'=>'🔔 تجريبي',
                    'cancelled'=>'❌ ملغى','expired'=>'⏰ منتهي',default=>$currentSub['status']} ?>
              </span>
              &nbsp;ينتهي في: <?= date('Y-m-d', strtotime($currentSub['current_period_end'])) ?>
            </p>
          </div>
          <div style="display:grid;grid-template-columns:repeat(3,1fr);gap:12px;text-align:center;">
            <div><div style="font-size:20px;font-weight:800;color:var(--primary);"><?= $currentSub['max_students'] ?></div><div style="font-size:12px;color:var(--mid);">طالب</div></div>
            <div><div style="font-size:20px;font-weight:800;color:var(--primary);"><?= $currentSub['max_courses'] ?></div><div style="font-size:12px;color:var(--mid);">كورس</div></div>
            <div><div style="font-size:20px;font-weight:800;color:var(--primary);"><?= $currentSub['max_storage_gb'] ?> GB</div><div style="font-size:12px;color:var(--mid);">تخزين</div></div>
          </div>
        </div>
      </div>
    </div>
    <?php endif; ?>

    <!-- الخطط المتاحة -->
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:16px;margin-bottom:28px;">
    <?php foreach ($plans as $plan): ?>
    <div class="card <?= $plan['is_popular']?'':''; ?>" style="<?= $plan['is_popular']?'border:2px solid var(--primary);':'' ?>">
      <?php if ($plan['is_popular']): ?>
      <div style="background:var(--primary);color:#fff;text-align:center;font-size:12px;padding:4px;border-radius:10px 10px 0 0;">⭐ الأكثر شيوعاً</div>
      <?php endif; ?>
      <div class="card-body" style="text-align:center;">
        <h3 style="margin-bottom:8px;"><?= htmlspecialchars($plan['name']) ?></h3>
        <div style="font-size:28px;font-weight:900;color:var(--primary);margin-bottom:4px;">
          $<?= $plan['price_monthly'] ?><span style="font-size:13px;font-weight:400;color:var(--mid);">/شهر</span>
        </div>
        <?php if ($plan['price_yearly']): ?>
        <div style="font-size:12px;color:#22c55e;margin-bottom:12px;">أو $<?= $plan['price_yearly'] ?>/سنة (وفر 20%)</div>
        <?php endif; ?>
        <ul style="text-align:right;font-size:13px;color:var(--mid);margin:12px 0;padding:0;list-style:none;">
          <li>👨‍🎓 <?= $plan['max_students'] >= 9999 ? 'غير محدود' : $plan['max_students'] ?> طالب</li>
          <li>📚 <?= $plan['max_courses']  >= 9999 ? 'غير محدود' : $plan['max_courses']  ?> كورس</li>
          <li>💾 <?= $plan['max_storage_gb'] ?> GB تخزين</li>
          <?php foreach (json_decode($plan['features_json']??'[]',true) as $f): ?>
          <li>✅ <?= htmlspecialchars($f === 'all' ? 'جميع المميزات' : $f) ?></li>
          <?php endforeach; ?>
        </ul>
        <?php if ($currentSub && $currentSub['plan_slug'] === $plan['slug']): ?>
        <span class="btn btn-ghost btn-full" style="cursor:default;">الخطة الحالية</span>
        <?php elseif ($plan['price_monthly'] == 0): ?>
        <span class="btn btn-outline btn-full" style="cursor:default;">مجاني</span>
        <?php else: ?>
        <a href="mailto:<?= APP_EMAIL ?>?subject=<?= urlencode('طلب ترقية إلى خطة ' . $plan['name']) ?>"
           class="btn btn-primary btn-full">ترقية الآن</a>
        <?php endif; ?>
      </div>
    </div>
    <?php endforeach; ?>
    </div>

    <!-- الفواتير -->
    <?php if ($invoices): ?>
    <div class="card">
      <div class="card-header"><h3>📄 الفواتير</h3></div>
      <div class="table-responsive">
        <table class="table">
          <thead><tr><th>رقم الفاتورة</th><th>الخطة</th><th>المبلغ</th><th>الحالة</th><th>التاريخ</th></tr></thead>
          <tbody>
          <?php foreach ($invoices as $inv): ?>
          <tr>
            <td><?= htmlspecialchars($inv['invoice_number']) ?></td>
            <td><?= htmlspecialchars($inv['plan_name']) ?></td>
            <td><?= $inv['currency'] ?> <?= number_format($inv['amount'],2) ?></td>
            <td><span class="badge <?= $inv['status']==='paid'?'badge-success':'badge-warning' ?>"><?= $inv['status'] ?></span></td>
            <td><?= date('Y-m-d', strtotime($inv['created_at'])) ?></td>
          </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'branding'): ?>
    <!-- ===== الهوية البصرية ===== -->
    <?php
    Gate::authorize('system.settings');
    $branding = Tenant::getSubscription() ? $instId ? (new SubscriptionModel())->getBranding($instId) : [] : [];
    ?>
    <div class="section-header"><h2 class="section-title">🎨 الهوية البصرية (White Label)</h2></div>
    <?php if (!Tenant::hasFeature('white_label')): ?>
    <div class="alert alert-warning">
      ⚠️ ميزة White Label متاحة في خطة الاحترافي والمؤسسي فقط.
      <a href="?tab=subscription" class="btn btn-primary btn-sm" style="margin-right:12px;">ترقية الخطة</a>
    </div>
    <?php else: ?>
    <div class="card">
      <div class="card-body">
        <form method="POST" data-loading>
          <input type="hidden" name="csrf_token"     value="<?= Auth::generateCsrf() ?>">
          <input type="hidden" name="save_branding"  value="1">
          <div class="form-row-3">
            <div class="form-group">
              <label>اللون الرئيسي</label>
              <div style="display:flex;gap:8px;align-items:center;">
                <input type="color" name="primary_color" value="<?= htmlspecialchars($branding['primary_color']??'#4a6cf7') ?>" class="form-control" style="width:60px;padding:4px;">
                <input type="text"  id="primary_hex"     value="<?= htmlspecialchars($branding['primary_color']??'#4a6cf7') ?>" class="form-control" style="flex:1;" placeholder="#4a6cf7">
              </div>
            </div>
            <div class="form-group">
              <label>لون التمييز</label>
              <div style="display:flex;gap:8px;align-items:center;">
                <input type="color" name="accent_color" value="<?= htmlspecialchars($branding['accent_color']??'#f59e0b') ?>" class="form-control" style="width:60px;padding:4px;">
                <input type="text"  value="<?= htmlspecialchars($branding['accent_color']??'#f59e0b') ?>" class="form-control" style="flex:1;" placeholder="#f59e0b">
              </div>
            </div>
            <div class="form-group">
              <label>نوع الخط</label>
              <select name="font_family" class="form-control">
                <?php foreach (['Cairo','Tajawal','Almarai','Rubik','IBM Plex Sans Arabic'] as $font): ?>
                <option value="<?= $font ?>" <?= ($branding['font_family']??'')===$font?'selected':'' ?>><?= $font ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label>نص التذييل</label>
              <input type="text" name="footer_text" class="form-control" value="<?= htmlspecialchars($branding['footer_text']??'') ?>" placeholder="© 2025 اسم المؤسسة">
            </div>
            <div class="form-group">
              <label>بريد الدعم</label>
              <input type="email" name="support_email" class="form-control" value="<?= htmlspecialchars($branding['support_email']??'') ?>" placeholder="support@institution.com">
            </div>
          </div>
          <div class="form-group">
            <label>CSS مخصص (للمتقدمين)</label>
            <textarea name="custom_css" class="form-control" rows="4" style="font-family:monospace;" placeholder=".card { border-radius: 4px; }"><?= htmlspecialchars($branding['custom_css']??'') ?></textarea>
          </div>
          <button class="btn btn-primary">💾 حفظ الهوية البصرية</button>
        </form>
      </div>
    </div>
    <?php endif; ?>

    <?php endif; ?>
  </main>
</div>

<!-- Mobile Nav -->
<nav class="mobile-nav">
  <a href="?tab=overview"  class="mobile-nav-item <?= $active_tab=='overview'?'active':'' ?>"><span class="icon">📊</span>رئيسية</a>
  <a href="?tab=students"  class="mobile-nav-item <?= $active_tab=='students'?'active':'' ?>"><span class="icon">🎓</span>الطلاب</a>
  <a href="?tab=receipts"  class="mobile-nav-item <?= $active_tab=='receipts'?'active':'' ?>"><span class="icon">💳</span>الإيصالات</a>
  <a href="?tab=requests"  class="mobile-nav-item <?= $active_tab=='requests'?'active':'' ?>"><span class="icon">📋</span>الطلبات</a>
  <a href="?tab=announcements" class="mobile-nav-item <?= $active_tab=='announcements'?'active':'' ?>"><span class="icon">📢</span>إعلانات</a>
</nav>

<script src="js/app.js"></script>
<script nonce="<?= Security::getNonce() ?>">
function filterTable(input, tableId) {
  const filter = input.value.toLowerCase();
  const rows = document.getElementById(tableId).querySelectorAll('tbody tr');
  rows.forEach(row => {
    row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
  });
}
</script>
</body>
</html>
