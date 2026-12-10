<?php
// =====================================================
// teacher_page.php — View Only
// Business Logic → TeacherController::index()
// =====================================================
if (!defined('RUYA_ROOT')) {
    // وصول مباشر للـ view — يجب أن يأتي عبر Router فقط
    define('RUYA_ROOT', dirname(__DIR__, 2));
    require_once RUYA_ROOT . '/bootstrap.php';
    (new TeacherController())->index();
    exit;
}
$pageTitle = 'لوحة المعلم';
$pageLabel = '👨‍🏫 لوحة المعلم';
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
        <div class="sidebar-user-role">👨‍🏫 أستاذ</div>
      </div>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">التدريس</div>
      <a href="?tab=overview"   class="sidebar-item <?= $active_tab=='overview'?'active':'' ?>"><span class="icon">📊</span><span class="label">نظرة عامة</span></a>
      <a href="?tab=courses"    class="sidebar-item <?= $active_tab=='courses'?'active':'' ?>"><span class="icon">📚</span><span class="label">كورساتي</span><span class="count"><?= $stats['courses'] ?></span></a>
      <a href="?tab=students"   class="sidebar-item <?= $active_tab=='students'?'active':'' ?>"><span class="icon">🎓</span><span class="label">طلابي</span><span class="count"><?= $stats['students'] ?></span></a>
      <a href="?tab=attendance" class="sidebar-item <?= $active_tab=='attendance'?'active':'' ?>"><span class="icon">📅</span><span class="label">الحضور والغياب</span></a>
      <a href="?tab=grades"     class="sidebar-item <?= $active_tab=='grades'?'active':'' ?>"><span class="icon">📝</span><span class="label">رصد الدرجات</span></a>
      <a href="?tab=exams"      class="sidebar-item <?= $active_tab=='exams'?'active':'' ?>"><span class="icon">📋</span><span class="label">الامتحانات</span></a>
      <a href="?tab=notes"      class="sidebar-item <?= $active_tab=='notes'?'active':'' ?>"><span class="icon">📌</span><span class="label">الملاحظات</span></a>
    </div>
    <div class="sidebar-section">
      <div class="sidebar-label">المحتوى</div>
      <a href="?tab=add_course"  class="sidebar-item <?= $active_tab=='add_course'?'active':'' ?>"><span class="icon">➕</span><span class="label">إضافة كورس</span></a>
      <a href="?tab=add_lesson"  class="sidebar-item <?= $active_tab=='add_lesson'?'active':'' ?>"><span class="icon">🎬</span><span class="label">إضافة درس</span></a>
    </div>
    <div class="sidebar-bottom">
      <a href="index.php" class="btn btn-ghost btn-full btn-sm" style="color:#94a3b8;">🏠 الرئيسية</a>
    </div>
  </aside>

  <main class="main-content">
    <?php if ($msgText): ?>
    <div class="alert alert-<?= $msgType ?>" data-autohide="4000"><?= $msgText ?></div>
    <?php endif; ?>

    <?php if ($active_tab === 'overview'): ?>
    <!-- ===== نظرة عامة ===== -->
    <div class="section-header">
      <h2 class="section-title">📊 نظرة عامة</h2>
      <a href="?tab=add_course" class="btn btn-primary btn-sm">➕ كورس جديد</a>
    </div>
    <div class="stats-grid">
      <div class="stat-card"><div class="stat-icon indigo">📚</div><div><div class="stat-value"><?= $stats['courses'] ?></div><div class="stat-label">كورس</div></div></div>
      <div class="stat-card"><div class="stat-icon green">✅</div><div><div class="stat-value"><?= $stats['published'] ?></div><div class="stat-label">منشور</div></div></div>
      <div class="stat-card"><div class="stat-icon blue">🎓</div><div><div class="stat-value"><?= $stats['students'] ?></div><div class="stat-label">طالب</div></div></div>
      <div class="stat-card"><div class="stat-icon amber">🎬</div><div><div class="stat-value"><?= $stats['lessons'] ?></div><div class="stat-label">درس</div></div></div>
    </div>

    <!-- كورساتي -->
    <div class="section-header" style="margin-top:8px;">
      <h3 class="section-title" style="font-size:16px;">📚 كورساتي</h3>
      <a href="?tab=courses" class="btn btn-outline btn-sm">عرض الكل</a>
    </div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>الكورس</th><th>الطلاب</th><th>الدروس</th><th>الحالة</th><th>إجراء</th></tr></thead>
          <tbody>
          <?php foreach (array_slice($myCourses,0,5) as $c): ?>
          <tr>
            <td style="font-weight:700;"><?= htmlspecialchars($c['title']) ?></td>
            <td><?= $c['enroll_count'] ?></td>
            <td><?= $c['lesson_count'] ?></td>
            <td><span class="badge <?= $c['is_published']?'badge-success':'badge-warning' ?>"><?= $c['is_published']?'✅ منشور':'⏳ مسودة' ?></span></td>
            <td>
              <div class="table-actions">
                <a href="course_detail.php?id=<?= $c['course_id'] ?>" class="btn btn-ghost btn-xs" target="_blank">👁️</a>
                <a href="?tab=add_lesson&course_id=<?= $c['course_id'] ?>" class="btn btn-primary btn-xs">+ درس</a>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($myCourses)): ?>
          <tr><td colspan="5"><div class="empty-state" style="padding:24px;"><div class="icon">📚</div><p>لا توجد كورسات بعد</p><a href="?tab=add_course" class="btn btn-primary" style="margin-top:12px;">➕ أضف كورسك الأول</a></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'courses'): ?>
    <!-- ===== الكورسات ===== -->
    <div class="section-header">
      <h2 class="section-title">📚 كورساتي</h2>
      <a href="?tab=add_course" class="btn btn-primary btn-sm">➕ كورس جديد</a>
    </div>
    <div class="card">
      <div class="table-wrap">
        <table>
          <thead><tr><th>الكورس</th><th>التصنيف</th><th>المستوى</th><th>الطلاب</th><th>الدروس</th><th>الحالة</th><th>إجراء</th></tr></thead>
          <tbody>
          <?php foreach ($myCourses as $c): ?>
          <tr>
            <td style="font-weight:700;max-width:200px;"><?= htmlspecialchars($c['title']) ?></td>
            <td><span class="tag"><?= htmlspecialchars($c['category']??'—') ?></span></td>
            <td><span class="badge badge-mid"><?= htmlspecialchars($c['level']) ?></span></td>
            <td><?= $c['enroll_count'] ?></td>
            <td><?= $c['lesson_count'] ?></td>
            <td><span class="badge <?= $c['is_published']?'badge-success':'badge-warning' ?>"><?= $c['is_published']?'✅ منشور':'⏳ مسودة' ?></span></td>
            <td>
              <div class="table-actions">
                <a href="course_detail.php?id=<?= $c['course_id'] ?>" class="btn btn-ghost btn-xs" target="_blank">👁️</a>
                <a href="?tab=add_lesson&course_id=<?= $c['course_id'] ?>" class="btn btn-primary btn-xs">+ درس</a>
                <form method="POST" style="display:inline;">
                  <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
                  <input type="hidden" name="course_id" value="<?= $c['course_id'] ?>">
                  <input type="hidden" name="publish" value="<?= $c['is_published']?0:1 ?>">
                  <button type="submit" name="toggle_publish" class="btn btn-xs <?= $c['is_published']?'btn-ghost':'btn-success' ?>">
                    <?= $c['is_published']?'إخفاء':'نشر' ?>
                  </button>
                </form>
              </div>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($myCourses)): ?>
          <tr><td colspan="7"><div class="empty-state" style="padding:32px;"><div class="icon">📚</div><p>لا توجد كورسات</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'students'): ?>
    <!-- ===== الطلاب ===== -->
    <div class="section-header">
      <h2 class="section-title">🎓 طلابي (<?= count($myStudents) ?>)</h2>
      <input type="text" class="form-control" placeholder="🔍 بحث..." style="width:200px;" oninput="filterTable(this,'students-tbl')">
    </div>
    <div class="card">
      <div class="table-wrap">
        <table id="students-tbl">
          <thead><tr><th>الطالب</th><th>البريد</th><th>الكورسات المشتركة</th><th>إجراءات</th></tr></thead>
          <tbody>
          <?php foreach ($myStudents as $s): ?>
          <tr>
            <td>
              <div style="display:flex;align-items:center;gap:8px;">
                <div class="avatar" style="width:32px;height:32px;font-size:13px;"><?= htmlspecialchars(mb_substr($s['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
                <span style="font-weight:700;"><?= htmlspecialchars($s['username']) ?></span>
              </div>
            </td>
            <td style="font-size:13px;color:var(--mid);"><?= htmlspecialchars($s['email']) ?></td>
            <td><span class="badge badge-primary"><?= $s['my_courses_count'] ?> كورس</span></td>
            <td>
              <a href="?tab=grades&student_id=<?= $s['user_id'] ?>" class="btn btn-ghost btn-xs">📝 درجات</a>
              <a href="?tab=notes&student_id=<?= $s['user_id'] ?>"  class="btn btn-ghost btn-xs">📌 ملاحظة</a>
            </td>
          </tr>
          <?php endforeach; ?>
          <?php if (empty($myStudents)): ?>
          <tr><td colspan="4"><div class="empty-state" style="padding:32px;"><div class="icon">🎓</div><p>لا يوجد طلاب مسجّلون في كورساتك بعد</p></div></td></tr>
          <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>

    <?php elseif ($active_tab === 'attendance'): ?>
    <!-- ===== الحضور والغياب ===== -->
    <div class="section-header">
      <h2 class="section-title">📅 تسجيل الحضور والغياب</h2>
    </div>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-body">
        <form method="GET" style="display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end;">
          <input type="hidden" name="tab" value="attendance">
          <div class="form-group" style="margin:0;flex:1;min-width:200px;">
            <label class="form-label">الكورس</label>
            <select name="course_id" class="form-control">
              <?php foreach ($myCourses as $c): ?>
              <option value="<?= $c['course_id'] ?>" <?= $c['course_id']==$selectedCourseId?'selected':'' ?>><?= htmlspecialchars($c['title']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-group" style="margin:0;">
            <label class="form-label">التاريخ</label>
            <input type="date" name="att_date" class="form-control" value="<?= $attendDate ?>">
          </div>
          <button type="submit" class="btn btn-primary">عرض</button>
        </form>
      </div>
    </div>

    <?php if (!empty($courseStudents)): ?>
    <form method="POST">
      <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
      <input type="hidden" name="att_course" value="<?= $selectedCourseId ?>">
      <input type="hidden" name="att_date" value="<?= $attendDate ?>">
      <div class="card">
        <div class="card-header">
          <h3>📋 طلاب الكورس - <?= date('d/m/Y', strtotime($attendDate)) ?></h3>
          <div style="display:flex;gap:8px;">
            <button type="button" class="btn btn-ghost btn-sm" onclick="setAll('present')">✅ حضور الكل</button>
            <button type="button" class="btn btn-ghost btn-sm" onclick="setAll('absent')">❌ غياب الكل</button>
          </div>
        </div>
        <div class="table-wrap">
          <table>
            <thead><tr><th>#</th><th>الطالب</th><th>حضور</th><th>غياب</th><th>تأخر</th><th>عذر</th></tr></thead>
            <tbody>
            <?php foreach ($courseStudents as $i=>$s):
              $att = $s['att_status'] ?? 'present'; ?>
            <tr>
              <td style="font-size:13px;color:var(--mid);"><?= $i+1 ?></td>
              <td>
                <div style="display:flex;align-items:center;gap:8px;">
                  <div class="avatar" style="width:28px;height:28px;font-size:12px;"><?= htmlspecialchars(mb_substr($s['username'],0,1), ENT_QUOTES, 'UTF-8') ?></div>
                  <span style="font-weight:600;"><?= htmlspecialchars($s['username']) ?></span>
                </div>
              </td>
              <?php foreach (['present'=>'✅','absent'=>'❌','late'=>'⏰','excused'=>'📋'] as $val=>$icon): ?>
              <td style="text-align:center;">
                <label style="cursor:pointer;font-size:18px;">
                  <input type="radio" name="attendance[<?= $s['user_id'] ?>]" value="<?= $val ?>"
                         class="att-radio" data-status="<?= $val ?>"
                         <?= $att===$val?'checked':'' ?> style="display:none;">
                  <span class="att-display" style="opacity:<?= $att===$val?1:0.3 ?>;"><?= $icon ?></span>
                </label>
              </td>
              <?php endforeach; ?>
            </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        </div>
        <div class="card-footer">
          <button type="submit" name="save_attendance" class="btn btn-success">💾 حفظ سجل الحضور</button>
        </div>
      </div>
    </form>
    <?php else: ?>
    <div class="card"><div class="empty-state"><div class="icon">🎓</div><p>لا يوجد طلاب في هذا الكورس</p></div></div>
    <?php endif; ?>

    <?php elseif ($active_tab === 'grades'): ?>
    <!-- ===== رصد الدرجات ===== -->
    <div class="section-header"><h2 class="section-title">📝 رصد الدرجات</h2></div>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-header"><h3>➕ إضافة درجة</h3></div>
      <div class="card-body">
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <div class="form-row-3">
            <div class="form-group">
              <label class="form-label">الطالب <span>*</span></label>
              <select name="student_id" class="form-control" required>
                <option value="">— اختر الطالب —</option>
                <?php foreach ($myStudents as $s): ?>
                <option value="<?= $s['user_id'] ?>" <?= isset($_GET['student_id'])&&$_GET['student_id']==$s['user_id']?'selected':'' ?>><?= htmlspecialchars($s['username']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">الكورس <span>*</span></label>
              <select name="grade_course" class="form-control" required>
                <option value="">— اختر الكورس —</option>
                <?php foreach ($myCourses as $c): ?>
                <option value="<?= $c['course_id'] ?>"><?= htmlspecialchars($c['title']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">نوع التقييم</label>
              <select name="grade_type" class="form-control">
                <option value="exam">اختبار</option>
                <option value="midterm">نصف فصل</option>
                <option value="final">نهائي</option>
                <option value="quiz">مسابقة</option>
                <option value="assignment">واجب</option>
                <option value="participation">مشاركة</option>
              </select>
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">الدرجة <span>*</span></label>
              <input type="number" name="score" class="form-control" min="0" step="0.5" placeholder="0" required>
            </div>
            <div class="form-group">
              <label class="form-label">من (الدرجة الكاملة)</label>
              <input type="number" name="max_score" class="form-control" min="1" value="100">
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">ملاحظة</label>
            <input type="text" name="notes" class="form-control" placeholder="ملاحظة اختيارية...">
          </div>
          <button type="submit" name="add_grade" class="btn btn-primary">📊 تسجيل الدرجة</button>
        </form>
      </div>
    </div>

    <?php elseif ($active_tab === 'exams'): ?>
    <!-- ===== الامتحانات ===== -->
    <?php
    $teacherCourses = (new CourseModel())->byInstructor($uid);
    $selectedCourse = Security::sanitizeInt($_GET['course_id'] ?? ($teacherCourses[0]['course_id'] ?? 0));
    $courseQuizzes  = $selectedCourse ? $examController->getQuizzesByCourse($selectedCourse) : [];
    ?>
    <div class="section-header" style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
      <h2 class="section-title">📋 الامتحانات</h2>
      <select onchange="location='?tab=exams&course_id='+this.value" class="form-control" style="width:auto;">
        <?php foreach ($teacherCourses as $tc): ?>
        <option value="<?= $tc['course_id'] ?>" <?= $tc['course_id']==$selectedCourse?'selected':'' ?>>
          <?= htmlspecialchars($tc['title']) ?>
        </option>
        <?php endforeach; ?>
      </select>
    </div>

    <!-- قائمة الامتحانات -->
    <?php if (empty($courseQuizzes)): ?>
    <div class="empty-state"><div class="empty-icon">📋</div><h3>لا توجد امتحانات</h3><p>أنشئ أول امتحان لهذا الكورس</p></div>
    <?php else: ?>
    <div style="display:grid;gap:12px;margin-bottom:24px;">
    <?php foreach ($courseQuizzes as $quiz): ?>
    <div class="card" style="padding:0;">
      <div style="padding:16px 20px;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:10px;">
        <div>
          <strong><?= htmlspecialchars($quiz['title']) ?></strong>
          <div style="font-size:13px;color:var(--mid);margin-top:4px;">
            ❓ <?= $quiz['question_count'] ?> سؤال &nbsp;|&nbsp;
            👥 <?= $quiz['attempt_count'] ?> محاولة &nbsp;|&nbsp;
            ⏱ <?= $quiz['time_limit_min'] ?: '∞' ?> دقيقة &nbsp;|&nbsp;
            📊 نجاح: <?= $quiz['pass_score'] ?>%
          </div>
        </div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;">
          <a href="exam.php?quiz_id=<?= $quiz['quiz_id'] ?>&view=report" class="btn btn-ghost btn-sm">📊 تقرير</a>
          <a href="?tab=exams&course_id=<?= $selectedCourse ?>&edit_quiz=<?= $quiz['quiz_id'] ?>" class="btn btn-ghost btn-sm">✏️ تعديل</a>
          <form method="POST" style="display:inline;">
           <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
            <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
            <input type="hidden" name="quiz_id"    value="<?= $quiz['quiz_id'] ?>">
            <input type="hidden" name="publish"    value="<?= $quiz['is_published']?0:1 ?>">
            <button name="toggle_quiz" class="btn btn-sm <?= $quiz['is_published']?'btn-warning':'btn-success' ?>">
              <?= $quiz['is_published']?'🔒 إخفاء':'✅ نشر' ?>
            </button>
          </form>
          <form method="POST" style="display:inline;">
           <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
            <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
            <input type="hidden" name="quiz_id"    value="<?= $quiz['quiz_id'] ?>">
            <button name="delete_quiz" class="btn btn-sm btn-danger" data-confirm="هل تريد حذف هذا الامتحان؟">🗑️</button>
          </form>
        </div>
      </div>
      <!-- إضافة سؤال لهذا الامتحان -->
      <?php if (isset($_GET['edit_quiz']) && $_GET['edit_quiz'] == $quiz['quiz_id']): ?>
      <div style="border-top:1px solid var(--border);padding:16px 20px;background:var(--light);">
        <h4 style="margin-bottom:12px;">➕ إضافة سؤال</h4>
        <form method="POST">
         <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <input type="hidden" name="csrf_token"  value="<?= Auth::generateCsrf() ?>">
          <input type="hidden" name="quiz_id"     value="<?= $quiz['quiz_id'] ?>">
          <div class="form-row-3" style="margin-bottom:12px;">
            <div class="form-group">
              <label>نوع السؤال</label>
              <select name="question_type" class="form-control" id="qtype-<?= $quiz['quiz_id'] ?>"
                onchange="toggleOptions(this,<?= $quiz['quiz_id'] ?>)">
                <option value="mcq">اختيار متعدد</option>
                <option value="true_false">صح/خطأ</option>
              </select>
            </div>
            <div class="form-group">
              <label>الدرجة</label>
              <input type="number" name="points" class="form-control" value="1" min="1" max="10">
            </div>
            <div class="form-group">
              <label>الإجابة الصحيحة (رقم الخيار 0-3)</label>
              <input type="number" name="correct_answer" class="form-control" value="0" min="0" max="3">
            </div>
          </div>
          <div class="form-group" style="margin-bottom:10px;">
            <textarea name="question_text" class="form-control" rows="2" placeholder="نص السؤال *" required></textarea>
          </div>
          <div id="options-<?= $quiz['quiz_id'] ?>" class="form-row-2" style="margin-bottom:10px;">
            <input type="text" name="opt_0" class="form-control" placeholder="الخيار أ *">
            <input type="text" name="opt_1" class="form-control" placeholder="الخيار ب *">
            <input type="text" name="opt_2" class="form-control" placeholder="الخيار ج">
            <input type="text" name="opt_3" class="form-control" placeholder="الخيار د">
          </div>
          <div class="form-group" style="margin-bottom:10px;">
            <input type="text" name="explanation" class="form-control" placeholder="الشرح (اختياري)">
          </div>
          <button name="add_question" class="btn btn-primary btn-sm">➕ إضافة السؤال</button>
        </form>

        <!-- قائمة الأسئلة الحالية -->
        <?php $questions = (new ExamModel())->getQuestions($quiz['quiz_id']); ?>
        <?php if ($questions): ?>
        <hr style="margin:16px 0;">
        <h4 style="margin-bottom:10px;">أسئلة الامتحان (<?= count($questions) ?>)</h4>
        <?php foreach ($questions as $qi => $q): ?>
        <div style="display:flex;justify-content:space-between;align-items:flex-start;padding:10px 0;border-bottom:1px solid var(--border);gap:10px;">
          <div style="flex:1;">
            <strong><?= $qi+1 ?>.</strong> <?= htmlspecialchars(mb_substr($q['question_text'],0,80)) ?>
            <span class="badge badge-mid" style="margin-right:6px;"><?= $q['points'] ?> نقطة</span>
          </div>
          <form method="POST" style="flex-shrink:0;">
           <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
            <input type="hidden" name="csrf_token"   value="<?= Auth::generateCsrf() ?>">
            <input type="hidden" name="question_id"  value="<?= $q['question_id'] ?>">
            <input type="hidden" name="quiz_id"      value="<?= $quiz['quiz_id'] ?>">
            <button name="delete_question" class="btn btn-danger btn-xs" data-confirm="حذف السؤال؟">🗑️</button>
          </form>
        </div>
        <?php endforeach; ?>
        <?php endif; ?>
      </div>
      <?php endif; ?>
    </div>
    <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- إنشاء امتحان جديد -->
    <div class="card">
      <div class="card-header"><h3>➕ إنشاء امتحان جديد</h3></div>
      <div class="card-body">
        <form method="POST" data-loading>
         <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <input type="hidden" name="course_id"  value="<?= $selectedCourse ?>">
          <div class="form-row-3">
            <div class="form-group">
              <label>عنوان الامتحان *</label>
              <input type="text" name="quiz_title" class="form-control" placeholder="اختبار الوحدة الأولى" required>
            </div>
            <div class="form-group">
              <label>الوقت (دقيقة، 0=بلا حد)</label>
              <input type="number" name="time_limit_min" class="form-control" value="30" min="0">
            </div>
            <div class="form-group">
              <label>درجة النجاح (%)</label>
              <input type="number" name="pass_score" class="form-control" value="60" min="0" max="100">
            </div>
            <div class="form-group">
              <label>عدد المحاولات (0=غير محدود)</label>
              <input type="number" name="max_attempts" class="form-control" value="3" min="0">
            </div>
            <div class="form-group">
              <label>متاح من</label>
              <input type="datetime-local" name="available_from" class="form-control">
            </div>
            <div class="form-group">
              <label>متاح حتى</label>
              <input type="datetime-local" name="available_until" class="form-control">
            </div>
          </div>
          <div class="form-group">
            <label>تعليمات الامتحان</label>
            <textarea name="instructions" class="form-control" rows="2" placeholder="اقرأ الأسئلة بعناية..."></textarea>
          </div>
          <div style="display:flex;gap:16px;flex-wrap:wrap;margin-bottom:16px;">
            <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
              <input type="checkbox" name="shuffle_questions"> خلط الأسئلة عشوائياً
            </label>
            <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
              <input type="checkbox" name="show_answers" checked> إظهار الإجابات بعد التسليم
            </label>
            <label style="display:flex;align-items:center;gap:6px;cursor:pointer;">
              <input type="checkbox" name="allow_review" checked> السماح بمراجعة الإجابات
            </label>
          </div>
          <button name="create_quiz" class="btn btn-primary">🆕 إنشاء الامتحان</button>
        </form>
      </div>
    </div>

    <?php elseif ($active_tab === 'notes'): ?>
    <!-- ===== الملاحظات ===== -->
    <div class="section-header"><h2 class="section-title">📌 الملاحظات</h2></div>
    <div class="card" style="margin-bottom:20px;">
      <div class="card-header"><h3>➕ إضافة ملاحظة</h3></div>
      <div class="card-body">
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">الطالب <span>*</span></label>
              <select name="note_student" class="form-control" required>
                <option value="">— اختر الطالب —</option>
                <?php foreach ($myStudents as $s): ?>
                <option value="<?= $s['user_id'] ?>" <?= isset($_GET['student_id'])&&$_GET['student_id']==$s['user_id']?'selected':'' ?>><?= htmlspecialchars($s['username']) ?></option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group" style="display:flex;align-items:flex-end;">
              <label style="cursor:pointer;display:flex;align-items:center;gap:8px;font-weight:600;">
                <input type="checkbox" name="is_private"> 🔒 ملاحظة خاصة (للمعلم فقط)
              </label>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">الملاحظة <span>*</span></label>
            <textarea name="note_text" class="form-control" rows="4" placeholder="اكتب ملاحظتك هنا..." required></textarea>
          </div>
          <button type="submit" name="add_note" class="btn btn-primary">📌 إضافة الملاحظة</button>
        </form>
      </div>
    </div>
    <?php
    // notes loaded by Controller ?>
    <div class="card">
      <div class="card-header"><h3>📋 الملاحظات السابقة</h3></div>
      <?php foreach ($notes as $n): ?>
      <div style="padding:16px;border-bottom:1px solid var(--border);">
        <div style="display:flex;align-items:center;justify-content:space-between;margin-bottom:6px;">
          <div style="display:flex;align-items:center;gap:8px;">
            <div class="avatar" style="width:28px;height:28px;font-size:12px;"><?= mb_substr($n['student_name'],0,1) ?></div>
            <span style="font-weight:700;"><?= htmlspecialchars($n['student_name']) ?></span>
          </div>
          <div style="display:flex;align-items:center;gap:8px;">
            <?php if ($n['is_private']): ?><span class="badge badge-warning">🔒 خاصة</span><?php endif; ?>
            <span style="font-size:12px;color:var(--mid);"><?= date('d/m/Y H:i',strtotime($n['created_at'])) ?></span>
          </div>
        </div>
        <div style="font-size:14px;color:var(--dark-3);line-height:1.7;"><?= nl2br(htmlspecialchars($n['note'])) ?></div>
      </div>
      <?php endforeach; ?>
      <?php if (empty($notes)): ?>
      <div class="empty-state" style="padding:32px;"><div class="icon">📌</div><p>لا توجد ملاحظات</p></div>
      <?php endif; ?>
    </div>

    <?php elseif ($active_tab === 'add_course'): ?>
    <!-- ===== إضافة كورس ===== -->
    <div class="section-header"><h2 class="section-title">➕ إضافة كورس جديد</h2></div>
    <div class="card">
      <div class="card-body">
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <div class="form-group">
            <label class="form-label">عنوان الكورس <span>*</span></label>
            <input type="text" name="title" class="form-control" placeholder="اكتب عنوان الكورس" required maxlength="255">
          </div>
          <div class="form-group">
            <label class="form-label">وصف الكورس</label>
            <textarea name="description" class="form-control" rows="4" placeholder="وصف تفصيلي للكورس ومحتواه..."></textarea>
          </div>
          <div class="form-row-3">
            <div class="form-group">
              <label class="form-label">التصنيف</label>
              <input type="text" name="category" class="form-control" placeholder="مثال: تقنية، أعمال، لغات">
            </div>
            <div class="form-group">
              <label class="form-label">المستوى</label>
              <select name="level" class="form-control">
                <option value="مبتدئ">مبتدئ</option>
                <option value="متوسط">متوسط</option>
                <option value="متقدم">متقدم</option>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">مدة الكورس (ساعات)</label>
              <input type="number" name="duration_hours" class="form-control" min="0" step="0.5" placeholder="0">
            </div>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">السعر (0 = مجاني)</label>
              <input type="number" name="price" class="form-control" min="0" step="0.01" value="0">
            </div>
            <div class="form-group" style="display:flex;align-items:flex-end;">
              <label style="cursor:pointer;display:flex;align-items:center;gap:8px;font-weight:600;">
                <input type="checkbox" name="certificate_enabled"> 🏆 تمكين شهادة الإتمام
              </label>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">ما الذي سيتعلمه الطالب؟</label>
            <textarea name="learning_outcomes" class="form-control" rows="3" placeholder="كل سطر هدف تعليمي مستقل..."></textarea>
          </div>
          <button type="submit" name="add_course" class="btn btn-accent btn-lg">✨ إنشاء الكورس</button>
        </form>
      </div>
    </div>

    <?php elseif ($active_tab === 'add_lesson'): ?>
    <!-- ===== إضافة درس ===== -->
    <div class="section-header"><h2 class="section-title">🎬 إضافة درس</h2></div>
    <div class="card">
      <div class="card-body">
        <form method="POST">
          <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">الكورس <span>*</span></label>
              <select name="course_id" class="form-control" required>
                <option value="">— اختر الكورس —</option>
                <?php foreach ($myCourses as $c): ?>
                <option value="<?= $c['course_id'] ?>" <?= (isset($_GET['course_id'])&&$_GET['course_id']==$c['course_id'])?'selected':'' ?>>
                  <?= htmlspecialchars($c['title']) ?>
                </option>
                <?php endforeach; ?>
              </select>
            </div>
            <div class="form-group">
              <label class="form-label">نوع الدرس</label>
              <select name="lesson_type" class="form-control" id="lesson-type">
                <option value="video">🎬 فيديو</option>
                <option value="audio">🎵 صوتي</option>
                <option value="reading">📖 قراءة</option>
                <option value="file">📎 ملف</option>
              </select>
            </div>
          </div>
          <div class="form-group">
            <label class="form-label">عنوان الدرس <span>*</span></label>
            <input type="text" name="lesson_title" class="form-control" placeholder="عنوان الدرس" required>
          </div>
          <div id="video-url-wrap" class="form-group">
            <label class="form-label">رابط الفيديو (YouTube/Vimeo)</label>
            <div class="input-icon-wrap">
              <span class="input-icon">🔗</span>
              <input type="url" name="video_url" class="form-control" placeholder="https://www.youtube.com/watch?v=...">
            </div>
            <div class="form-hint">يمكنك لصق رابط YouTube أو Vimeo مباشرة</div>
          </div>
          <div id="content-wrap" class="form-group" style="display:none;">
            <label class="form-label">محتوى الدرس النصي</label>
            <textarea name="content" class="form-control" rows="8" placeholder="اكتب محتوى الدرس هنا (يدعم Markdown)..."></textarea>
          </div>
          <div class="form-row">
            <div class="form-group">
              <label class="form-label">مدة الدرس (دقيقة)</label>
              <input type="number" name="duration_min" class="form-control" min="0" placeholder="0">
            </div>
            <div class="form-group" style="display:flex;align-items:flex-end;">
              <label style="cursor:pointer;display:flex;align-items:center;gap:8px;font-weight:600;">
                <input type="checkbox" name="is_preview"> 👁️ متاح للمعاينة المجانية
              </label>
            </div>
          </div>
          <button type="submit" name="add_lesson" class="btn btn-primary btn-lg">➕ إضافة الدرس</button>
        </form>
      </div>
    </div>
    <?php endif; ?>
  </main>
</div>

<nav class="mobile-nav">
  <a href="?tab=overview"   class="mobile-nav-item <?= $active_tab=='overview'?'active':'' ?>"><span class="icon">📊</span>عامة</a>
  <a href="?tab=courses"    class="mobile-nav-item <?= $active_tab=='courses'?'active':'' ?>"><span class="icon">📚</span>كورسات</a>
  <a href="?tab=students"   class="mobile-nav-item <?= $active_tab=='students'?'active':'' ?>"><span class="icon">🎓</span>طلاب</a>
  <a href="?tab=attendance" class="mobile-nav-item <?= $active_tab=='attendance'?'active':'' ?>"><span class="icon">📅</span>حضور</a>
  <a href="?tab=grades"     class="mobile-nav-item <?= $active_tab=='grades'?'active':'' ?>"><span class="icon">📝</span>درجات</a>
</nav>

<script src="js/app.js"></script>
<script nonce="<?= Security::getNonce() ?>">
// تبديل نوع الدرس
document.getElementById('lesson-type')?.addEventListener('change', function() {
  const isText = ['reading'].includes(this.value);
  document.getElementById('video-url-wrap').style.display = isText ? 'none' : 'block';
  document.getElementById('content-wrap').style.display = isText ? 'block' : 'none';
});

// الحضور - تحديد الكل
function setAll(status) {
  document.querySelectorAll(`.att-radio[data-status="${status}"]`).forEach(r => {
    r.checked = true;
    r.closest('tr').querySelectorAll('.att-display').forEach(d => d.style.opacity = '0.3');
    r.nextElementSibling.style.opacity = '1';
  });
}

// تحديث أيقونة الحضور عند التغيير
document.querySelectorAll('.att-radio').forEach(radio => {
  radio.addEventListener('change', function() {
    const row = this.closest('tr');
    row.querySelectorAll('.att-display').forEach(d => d.style.opacity = '0.3');
    this.nextElementSibling.style.opacity = '1';
  });
});

function filterTable(input, tableId) {
  const filter = input.value.toLowerCase();
  document.getElementById(tableId).querySelectorAll('tbody tr').forEach(row => {
    row.style.display = row.textContent.toLowerCase().includes(filter) ? '' : 'none';
  });
}
</script>
<script nonce="<?= Security::getNonce() ?>">
function toggleOptions(sel, quizId) {
  const wrap = document.getElementById('options-' + quizId);
  if (!wrap) return;
  wrap.style.display = sel.value === 'true_false' ? 'none' : '';
}
</script>
</body>
</html>
