<?php
// =====================================================
// course_detail.php - صفحة تفاصيل الكورس والدروس
// =====================================================
require_once 'bootstrap.php';
Middleware::forAuthenticated();

$db  = Database::getInstance();
$uid = $_SESSION['user_id'];
$roleId = $_SESSION['role_id'];

$courseId  = (int)($_GET['id'] ?? 0);
$lessonId  = (int)($_GET['lesson'] ?? 0);

if (!$courseId) { header('Location: index.php'); exit; }

// بيانات الكورس
$course = $db->fetchOne(
    "SELECT c.*, u.username as instructor_name, u.bio as instructor_bio, u.avatar_url as instructor_avatar,
     c.cached_enroll_count as enroll_count,
     c.cached_lesson_count as lesson_count
     FROM courses c JOIN users u ON c.instructor_id=u.user_id
     WHERE c.course_id=?", 'i', $courseId
);

if (!$course || (!$course['is_published'] && !Gate::owns($course['instructor_id'], 'courses.publish'))) {
    header('Location: index.php');
    exit;
}

// هل الطالب مسجّل في الكورس؟
$isEnrolled     = false;
$isOwnerOrAdmin = Gate::hasRole(ROLE_OWNER, ROLE_ADMIN);
$isInstructor   = ((int)$course['instructor_id'] === $uid);

if (!$isOwnerOrAdmin && !$isInstructor) {
    $enrollment = $db->fetchOne(
        "SELECT * FROM enrollments WHERE student_id=? AND course_id=?",
        'ii', $uid, $courseId
    );
    $isEnrolled = (bool)$enrollment;
} else {
    $isEnrolled = true;
}

$msg = '';

// معالجة الإجراءات
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // ── CSRF Verification ────────────────────────────
    if (!Auth::verifyCsrf($_POST['csrf_token'] ?? '')) {
        $msg = 'error:طلب غير صالح — يرجى إعادة المحاولة';
        goto render;
    }
    // تسجيل في الكورس
    if (isset($_POST['enroll'])) {
        $existing = $db->fetchOne("SELECT enrollment_id FROM enrollments WHERE student_id=? AND course_id=?", 'ii', $uid, $courseId);
        if (!$existing) {
            // enrollments لا نحتاج enrollment_id هنا — نستخدم query() مباشرة
            $db->query("INSERT INTO enrollments (student_id, course_id, payment_status) VALUES (?,?,?)",
                'iis', $uid, $courseId, $course['price']>0 ? 'pending' : 'free');
            Notify::send($uid, "✅ تم تسجيلك في {$course['title']}", '', 'success');
            $isEnrolled = true;
        }
        $msg = 'success:🎉 تم تسجيلك في الكورس بنجاح!';
    }
    // تعليم الدرس كمكتمل
    if (isset($_POST['mark_complete']) && $isEnrolled) {
        $lid = (int)$_POST['lesson_id'];
        $db->query("INSERT INTO lesson_progress (student_id, lesson_id, completed, completed_at)
                    VALUES (?,?,TRUE,NOW()) ON CONFLICT (student_id, lesson_id) DO UPDATE SET completed=TRUE, completed_at=NOW()",
                   'ii', $uid, $lid);
        $msg = 'success:✅ تم تعليم الدرس كمكتمل';
    }
    // إرسال إجابات الاختبار
    if (isset($_POST['submit_quiz']) && $isEnrolled) {
        $quizId = (int)$_POST['quiz_id'];
        $quiz   = $db->fetchOne("SELECT * FROM quizzes WHERE quiz_id=?", 'i', $quizId);
        if ($quiz) {
            $questions = $db->fetchAll("SELECT * FROM quiz_questions WHERE quiz_id=? ORDER BY sort_order", 'i', $quizId);
            $totalScore = 0; $maxScore = 0; $answers = [];
            foreach ($questions as $q) {
                $maxScore += $q['points'];
                $answered = (int)($_POST["q_{$q['question_id']}"] ?? -1);
                $correct  = ($answered == $q['correct_answer']);
                if ($correct) $totalScore += $q['points'];
                $answers[$q['question_id']] = ['answer'=>$answered,'correct'=>$correct];
            }
            $pct    = $maxScore > 0 ? round($totalScore/$maxScore*100,2) : 0;
            $passed = $pct >= $quiz['pass_score'];
            $passedBool = $passed ? 'TRUE' : 'FALSE';
            // RETURNING attempt_id — يضمن الـ ID الصحيح في PG
            // passed يُحقن كـ literal TRUE/FALSE في SQL مباشرة (لا يُمرَّر كـ param)
            // type string: student_id(i) quiz_id(i) answers_json(s) score(i) max_score(i) percentage(d) = 'iisiid'
            $stmtAttempt = $db->query(
                "INSERT INTO quiz_attempts (student_id, quiz_id, answers_json, score, max_score, percentage, passed)
                 VALUES (?,?,?,?,?,?,{$passedBool}) RETURNING attempt_id",
                'iisiid', $uid, $quizId, json_encode($answers), $totalScore, $maxScore, $pct
            );
            // نستخرج attempt_id إذا احتجناه لاحقاً
            $attemptRow = $stmtAttempt instanceof PDOStatement ? $stmtAttempt->fetch() : null;
            if ($passed) {
                Notify::send($uid, "🏆 اجتزت الاختبار بنجاح!", "حصلت على {$pct}% في اختبار {$quiz['title']}", 'success');
            }
            $_SESSION['quiz_result'] = ['score'=>$totalScore,'max'=>$maxScore,'pct'=>$pct,'passed'=>$passed,'answers'=>$answers];
            $msg = ($passed ? 'success:🎉 أحسنت! اجتزت الاختبار بنجاح' : 'warning:💪 لم تنجح في الاختبار، حاول مرة أخرى');
        }
    }
}

[$msgType, $msgText] = $msg ? explode(':', $msg, 2) : ['',''];

// وحدات الكورس والدروس
$sections = $db->fetchAll(
    "SELECT * FROM course_sections WHERE course_id=? ORDER BY sort_order", 'i', $courseId
);
$allLessons = $db->fetchAll(
    "SELECT l.*,
     (SELECT completed FROM lesson_progress WHERE student_id=? AND lesson_id=l.lesson_id) as completed
     FROM lessons l WHERE l.course_id=? ORDER BY l.sort_order",
    'ii', $uid, $courseId
);

// تنظيم الدروس في الوحدات
$lessonsBySection = [];
$noSectionLessons = [];
foreach ($allLessons as $l) {
    if ($l['section_id']) $lessonsBySection[$l['section_id']][] = $l;
    else $noSectionLessons[] = $l;
}

// الدرس الحالي
$currentLesson = null;
if ($lessonId && $isEnrolled) {
    $currentLesson = $db->fetchOne("SELECT * FROM lessons WHERE lesson_id=? AND course_id=?", 'ii', $lessonId, $courseId);
}
if (!$currentLesson && $isEnrolled && !empty($allLessons)) {
    $currentLesson = $allLessons[0];
    $lessonId = $currentLesson['lesson_id'];
}

// إحصائيات التقدم
$completedCount = 0;
$totalLessons   = count($allLessons);
if ($isEnrolled) {
    $completedCount = $db->count(
        "SELECT COUNT(*) c FROM lesson_progress lp
         JOIN lessons l ON lp.lesson_id=l.lesson_id
         WHERE lp.student_id=? AND l.course_id=? AND lp.completed=TRUE",
        'ii', $uid, $courseId
    );
}
$progressPct = $totalLessons > 0 ? round($completedCount/$totalLessons*100) : 0;

// اختبارات الدرس الحالي
$currentQuiz = null;
$quizResult  = $_SESSION['quiz_result'] ?? null;
if ($currentLesson && $currentLesson['type'] === 'quiz') {
    $currentQuiz = $db->fetchOne("SELECT * FROM quizzes WHERE lesson_id=?", 'i', $currentLesson['lesson_id']);
    if ($currentQuiz) {
        $currentQuiz['questions'] = $db->fetchAll(
            "SELECT * FROM quiz_questions WHERE quiz_id=? ORDER BY sort_order", 'i', $currentQuiz['quiz_id']
        );
    }
}
unset($_SESSION['quiz_result']);

$typeIcons = ['video'=>'🎬','audio'=>'🎵','reading'=>'📖','file'=>'📎','quiz'=>'📝','assignment'=>'✏️','live'=>'🔴'];
$notifCount = Notify::unreadCount($uid);
render:
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<meta name="csrf-token" content="<?= Auth::csrfToken() ?>">
<title><?= htmlspecialchars($course['title']) ?> - <?= APP_NAME ?></title>
<link rel="stylesheet" href="css/style.css">
<style nonce="<?= Security::getNonce() ?>">
.course-layout { display:grid; grid-template-columns:1fr 320px; gap:0; min-height:calc(100vh - 64px); }
.lesson-main { padding:28px; overflow-y:auto; }
.curriculum-sidebar {
  border-right:1px solid var(--border);
  background:var(--lighter);
  position:sticky; top:64px;
  height:calc(100vh - 64px);
  overflow-y:auto;
  display:flex; flex-direction:column;
}
.curriculum-header { padding:16px; border-bottom:1px solid var(--border); background:white; }
.curriculum-header h3 { font-size:14px; font-weight:800; margin-bottom:8px; }

/* Progress mini */
.progress-mini { display:flex; align-items:center; gap:10px; font-size:13px; }
.progress-mini .bar { flex:1; }

@media(max-width:900px) {
  .course-layout { grid-template-columns:1fr; }
  .curriculum-sidebar { display:none; }
}
</style>
</head>
<body>

<header class="site-header">
  <a href="index.php" class="site-logo">
    <div class="logo-icon" style="width:36px;height:36px;"><div class="logo-sun" style="width:22px;height:22px;top:0;"></div><div class="logo-book"></div></div><div class="logo-text-wrap"><span class="logo-ar" style="font-size:18px;">رؤية</span><span class="logo-en" style="font-size:10px;">Roya</span></div>
  </a>
  <div style="flex:1;padding:0 16px;min-width:0;">
    <div style="font-weight:700;font-size:14px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;"><?= htmlspecialchars($course['title']) ?></div>
    <?php if ($isEnrolled): ?>
    <div class="progress-mini" style="margin-top:4px;">
      <div class="bar progress-bar" style="height:5px;"><div class="progress-fill" style="width:<?= $progressPct ?>%"></div></div>
      <span style="font-size:11px;color:var(--mid);white-space:nowrap;"><?= $progressPct ?>%</span>
    </div>
    <?php endif; ?>
  </div>
  <nav class="header-nav">
    <?php if (Gate::hasRole(ROLE_OWNER, ROLE_ADMIN, ROLE_INSTITUTION)): ?>
      <a href="admin_page.php" class="btn btn-ghost btn-sm">لوحة التحكم</a>
    <?php elseif (Gate::hasRole(ROLE_TEACHER)): ?>
      <a href="teacher_page.php" class="btn btn-ghost btn-sm">لوحتي</a>
    <?php elseif (Gate::hasRole(ROLE_STUDENT)): ?>
      <a href="student_page.php" class="btn btn-ghost btn-sm">لوحتي</a>
    <?php endif; ?>
    <a href="logout.php" class="btn btn-ghost btn-sm">خروج</a>
  </nav>
</header>

<!-- إذا لم يكن مسجّلاً: عرض تفاصيل الكورس -->
<?php if (!$isEnrolled): ?>
<div style="max-width:900px;margin:40px auto;padding:0 24px;">
  <?php if ($msgText): ?>
  <div class="alert alert-<?= htmlspecialchars($msgType, ENT_QUOTES, 'UTF-8') ?>" data-autohide="4000"><?= htmlspecialchars($msgText, ENT_QUOTES, 'UTF-8') ?></div>
  <?php endif; ?>

  <div class="card">
    <div style="height:280px;background:linear-gradient(135deg,#1e3a8a,#1a56db);display:flex;align-items:center;justify-content:center;font-size:80px;">📚</div>
    <div class="card-body">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:16px;">
        <div style="flex:1;">
          <div style="margin-bottom:8px;">
            <span class="tag"><?= htmlspecialchars($course['category']??'عام') ?></span>
            <span class="badge badge-mid" style="margin-right:6px;"><?= htmlspecialchars($course['level']) ?></span>
          </div>
          <h1 style="font-size:28px;font-weight:900;margin-bottom:12px;"><?= htmlspecialchars($course['title']) ?></h1>
          <p style="font-size:16px;color:var(--mid);line-height:1.7;margin-bottom:20px;"><?= nl2br(htmlspecialchars($course['description']??'')) ?></p>
          <div style="display:flex;gap:20px;flex-wrap:wrap;font-size:14px;color:var(--mid);">
            <span>📚 <?= $course['lesson_count'] ?> درس</span>
            <span>⏱ <?= $course['duration_hours'] ?> ساعة</span>
            <span>👥 <?= $course['enroll_count'] ?> طالب</span>
            <?php if ($course['certificate_enabled']): ?><span>🏆 شهادة إتمام</span><?php endif; ?>
          </div>
        </div>
        <div style="min-width:240px;background:var(--lighter);border-radius:var(--radius);padding:24px;text-align:center;">
          <div style="font-size:36px;font-weight:900;color:<?= $course['price']==0?'var(--success)':'var(--primary)' ?>;margin-bottom:12px;">
            <?= $course['price']==0 ? '🆓 مجاني' : number_format($course['price'],2).' '.$course['currency'] ?>
          </div>
          <?php if (Gate::hasRole(ROLE_STUDENT)): ?>
          <form method="POST">
             <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
            <button type="submit" name="enroll" class="btn btn-primary btn-full btn-lg">🎓 سجّل في الكورس</button>
          </form>
          <?php elseif (Gate::hasRole(ROLE_PARENT)): ?>
          <div class="alert alert-info" style="font-size:13px;">لا يمكن لولي الأمر التسجيل مباشرة</div>
          <?php else: ?>
          <div class="alert alert-info" style="font-size:13px;">سجّل دخولك كطالب للانضمام</div>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($course['learning_outcomes']): ?>
      <div style="margin-top:28px;">
        <h3 style="font-size:18px;font-weight:800;margin-bottom:12px;">🎯 ما ستتعلمه</h3>
        <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;">
          <?php foreach (explode("\n", $course['learning_outcomes']) as $outcome): if (!trim($outcome)) continue; ?>
          <div style="display:flex;gap:8px;font-size:14px;"><span style="color:var(--success);font-weight:800;">✓</span><?= htmlspecialchars(trim($outcome)) ?></div>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endif; ?>

      <!-- المنهج -->
      <div style="margin-top:28px;">
        <h3 style="font-size:18px;font-weight:800;margin-bottom:12px;">📋 محتوى الكورس</h3>
        <?php foreach ($sections as $sec): $secLessons = $lessonsBySection[$sec['section_id']] ?? []; ?>
        <div class="curriculum-section">
          <div class="curriculum-section-header">
            <span><?= htmlspecialchars($sec['title']) ?> <span style="font-size:12px;color:var(--mid);">(<?= count($secLessons) ?> درس)</span></span>
            <span class="arrow" style="transition:var(--transition);">▲</span>
          </div>
          <div class="curriculum-items">
            <?php foreach ($secLessons as $l): ?>
            <div class="curriculum-item <?= $l['is_preview']?'':'locked' ?>">
              <span class="item-icon"><?= $typeIcons[$l['type']] ?? '📄' ?></span>
              <span style="flex:1;"><?= htmlspecialchars($l['title']) ?></span>
              <?php if ($l['is_preview']): ?><span class="badge badge-success item-badge">معاينة</span><?php else: ?><span style="font-size:14px;">🔒</span><?php endif; ?>
              <span class="item-duration"><?= $l['duration_min'] ?>د</span>
            </div>
            <?php endforeach; ?>
          </div>
        </div>
        <?php endforeach; ?>
      </div>

      <!-- الأستاذ -->
      <div style="margin-top:28px;padding:20px;background:var(--lighter);border-radius:var(--radius);">
        <h3 style="font-size:16px;font-weight:800;margin-bottom:14px;">👨‍🏫 عن المدرّب</h3>
        <div style="display:flex;gap:14px;align-items:flex-start;">
          <div class="avatar avatar-xl"><?= mb_substr($course['instructor_name'],0,1) ?></div>
          <div>
            <div style="font-weight:800;font-size:16px;margin-bottom:4px;"><?= htmlspecialchars($course['instructor_name']) ?></div>
            <div style="font-size:14px;color:var(--mid);line-height:1.7;"><?= nl2br(htmlspecialchars($course['instructor_bio']??'أستاذ متخصص في منصة رؤية')) ?></div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<?php else: ?>
<!-- ===== وضع التعلم ===== -->
<div class="course-layout">
  <!-- المحتوى الرئيسي -->
  <div class="lesson-main">
    <?php if ($msgText): ?>
    <div class="alert alert-<?= htmlspecialchars($msgType, ENT_QUOTES, 'UTF-8') ?>" data-autohide="4000"><?= htmlspecialchars($msgText, ENT_QUOTES, 'UTF-8') ?></div>
    <?php endif; ?>

    <?php if ($currentLesson): ?>
    <!-- عنوان الدرس -->
    <div style="margin-bottom:20px;">
      <div style="font-size:12px;color:var(--mid);margin-bottom:6px;">
        <a href="course_detail.php?id=<?= $courseId ?>" style="color:var(--primary);"><?= htmlspecialchars($course['title']) ?></a> / <?= htmlspecialchars($currentLesson['title']) ?>
      </div>
      <h1 style="font-size:22px;font-weight:900;">
        <?= $typeIcons[$currentLesson['type']] ?? '📄' ?> <?= htmlspecialchars($currentLesson['title']) ?>
      </h1>
    </div>

    <?php if ($currentLesson['type'] === 'video'): ?>
    <!-- فيديو -->
    <div style="margin-bottom:24px;">
      <?php if ($currentLesson['video_url']): ?>
        <?php $ytId = null;
        if (preg_match('/(?:youtube\.com\/watch\?v=|youtu\.be\/)([^&\n?#]+)/',$currentLesson['video_url'],$m)) $ytId=$m[1]; ?>
        <?php if ($ytId): ?>
        <div class="video-player-wrap">
          <iframe src="https://www.youtube.com/embed/<?= $ytId ?>?rel=0&modestbranding=1"
            allow="accelerometer;autoplay;clipboard-write;encrypted-media;gyroscope;picture-in-picture"
            allowfullscreen style="width:100%;aspect-ratio:16/9;border:none;"></iframe>
        </div>
        <?php else: ?>
        <video controls class="video-player-wrap" style="width:100%;" src="<?= htmlspecialchars($currentLesson['video_url']) ?>"></video>
        <?php endif; ?>
      <?php else: ?>
      <div class="video-placeholder">
        <div class="play-icon">▶️</div>
        <p>لم يتم رفع الفيديو بعد</p>
      </div>
      <?php endif; ?>
    </div>

    <?php elseif ($currentLesson['type'] === 'audio'): ?>
    <!-- صوت -->
    <div style="padding:24px;background:var(--dark);border-radius:var(--radius);margin-bottom:24px;text-align:center;">
      <div style="font-size:56px;margin-bottom:16px;">🎵</div>
      <audio controls style="width:100%;max-width:500px;" src="<?= htmlspecialchars($currentLesson['audio_url']??'') ?>"></audio>
    </div>

    <?php elseif ($currentLesson['type'] === 'file'): ?>
    <!-- ملف -->
    <div class="card" style="margin-bottom:24px;">
      <div class="card-body" style="text-align:center;padding:48px;">
        <div style="font-size:64px;margin-bottom:16px;">📎</div>
        <div style="font-weight:700;font-size:18px;margin-bottom:16px;"><?= htmlspecialchars($currentLesson['file_name'] ?? 'ملف الدرس') ?></div>
        <a href="<?= htmlspecialchars($currentLesson['file_url']??'#') ?>" class="btn btn-primary btn-lg" target="_blank">⬇️ تحميل الملف</a>
      </div>
    </div>

    <?php elseif ($currentLesson['type'] === 'quiz' && $currentQuiz): ?>
    <!-- اختبار -->
    <?php if ($quizResult): ?>
    <div class="card" style="margin-bottom:24px;">
      <div class="card-body" style="text-align:center;padding:48px;">
        <div style="font-size:64px;margin-bottom:16px;"><?= $quizResult['passed']?'🏆':'😔' ?></div>
        <h2 style="font-size:28px;font-weight:900;margin-bottom:8px;"><?= $quizResult['passed']?'أحسنت! اجتزت الاختبار':'لم تنجح هذه المرة' ?></h2>
        <div style="font-size:48px;font-weight:900;color:<?= $quizResult['passed']?'var(--success)':'var(--danger)' ?>;margin:20px 0;"><?= $quizResult['pct'] ?>%</div>
        <p style="color:var(--mid);">حصلت على <?= $quizResult['score'] ?> من <?= $quizResult['max'] ?> درجة</p>
        <a href="?id=<?= $courseId ?>&lesson=<?= $lessonId ?>" class="btn btn-outline btn-lg" style="margin-top:20px;">🔄 إعادة الاختبار</a>
      </div>
    </div>
    <?php else: ?>
    <form method="POST">
             <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
              <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
      <input type="hidden" name="quiz_id" value="<?= $currentQuiz['quiz_id'] ?>">
      <div class="card" style="margin-bottom:16px;">
        <div class="card-header"><h3>📝 <?= htmlspecialchars($currentQuiz['title']) ?></h3></div>
        <div class="card-body">
          <?php if ($currentQuiz['time_limit_min']): ?>
          <div class="alert alert-info">⏱ مدة الاختبار: <?= $currentQuiz['time_limit_min'] ?> دقيقة</div>
          <?php endif; ?>
        </div>
      </div>
      <?php foreach ($currentQuiz['questions'] as $i => $q): ?>
      <div class="card" style="margin-bottom:16px;">
        <div class="card-body">
          <div style="font-weight:800;font-size:15px;margin-bottom:16px;">
            <span class="quiz-number"><?= $i+1 ?></span>
            <span style="margin-right:10px;"><?= htmlspecialchars($q['question_text']) ?></span>
          </div>
          <?php $opts = json_decode($q['options_json'],true)??[]; ?>
          <?php foreach ($opts as $j => $opt): ?>
          <label class="quiz-option">
            <input type="radio" name="q_<?= $q['question_id'] ?>" value="<?= $j ?>" style="flex-shrink:0;">
            <div class="quiz-number" style="background:var(--primary-light);color:var(--primary);"><?= chr(65+$j) ?></div>
            <?= htmlspecialchars($opt) ?>
          </label>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>
      <button type="submit" name="submit_quiz" class="btn btn-primary btn-lg btn-full">📤 إرسال الإجابات</button>
    </form>
    <?php endif; ?>
    <?php endif; ?>

    <!-- محتوى نصي -->
    <?php if ($currentLesson['content'] && !in_array($currentLesson['type'],['quiz'])): ?>
    <div class="card">
      <div class="card-header"><h3>📖 محتوى الدرس</h3></div>
      <div class="card-body" style="font-size:15px;line-height:2;color:var(--dark-2);">
        <?= nl2br(htmlspecialchars($currentLesson['content'])) ?>
      </div>
    </div>
    <?php endif; ?>

    <!-- أزرار التنقل والإكمال -->
    <?php if (Gate::hasRole(ROLE_STUDENT)): ?>
    <div style="display:flex;justify-content:space-between;align-items:center;margin-top:24px;flex-wrap:wrap;gap:12px;">
      <?php
      // الدرس السابق والتالي
      $flatLessons = array_values($allLessons);
      $currentIdx  = array_search($lessonId, array_column($flatLessons,'lesson_id'));
      $prevLesson  = $currentIdx > 0 ? $flatLessons[$currentIdx-1] : null;
      $nextLesson  = ($currentIdx !== false && $currentIdx < count($flatLessons)-1) ? $flatLessons[$currentIdx+1] : null;
      ?>
      <div>
        <?php if ($prevLesson): ?>
        <a href="?id=<?= $courseId ?>&lesson=<?= $prevLesson['lesson_id'] ?>" class="btn btn-ghost">← الدرس السابق</a>
        <?php endif; ?>
      </div>
      <div style="display:flex;gap:10px;flex-wrap:wrap;">
        <?php if (!$currentLesson['completed']): ?>
        <form method="POST" style="display:inline;">
          <input type="hidden" name="csrf_token" value="<?= Auth::generateCsrf() ?>">
          <input type="hidden" name="lesson_id" value="<?= $currentLesson['lesson_id'] ?>">
          <button type="submit" name="mark_complete" class="btn btn-success">✅ تعليم كمكتمل</button>
        </form>
        <?php else: ?>
        <span class="btn btn-ghost" style="color:var(--success);cursor:default;">✅ مكتمل</span>
        <?php endif; ?>
        <?php if ($nextLesson): ?>
        <a href="?id=<?= $courseId ?>&lesson=<?= $nextLesson['lesson_id'] ?>" class="btn btn-primary">الدرس التالي ←</a>
        <?php elseif ($progressPct === 100): ?>
        <span class="btn btn-accent">🏆 أتممت الكورس!</span>
        <?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
  </div>

  <!-- قائمة المنهج -->
  <div class="curriculum-sidebar">
    <div class="curriculum-header">
      <h3>📋 محتوى الكورس</h3>
      <?php if ($isEnrolled && Gate::hasRole(ROLE_STUDENT)): ?>
      <div class="progress-mini">
        <span style="color:var(--mid);"><?= $completedCount ?>/<?= $totalLessons ?></span>
        <div class="bar progress-bar"><div class="progress-fill" style="width:<?= $progressPct ?>%"></div></div>
        <span style="font-weight:800;color:var(--primary);"><?= $progressPct ?>%</span>
      </div>
      <?php endif; ?>
    </div>

    <div style="flex:1;overflow-y:auto;">
      <?php foreach ($sections as $sec):
        $secLessons = $lessonsBySection[$sec['section_id']] ?? [];
        if (empty($secLessons)) continue;
      ?>
      <div class="curriculum-section" style="border:none;border-bottom:1px solid var(--border);border-radius:0;">
        <div class="curriculum-section-header" style="background:white;font-size:13px;">
          <span>📁 <?= htmlspecialchars($sec['title']) ?></span>
          <span class="arrow">▲</span>
        </div>
        <div class="curriculum-items">
          <?php foreach ($secLessons as $l): ?>
          <a href="?id=<?= $courseId ?>&lesson=<?= $l['lesson_id'] ?>"
             class="curriculum-item <?= $l['lesson_id']==$lessonId?'active':'' ?> <?= $l['completed']?'completed':'' ?>"
             style="text-decoration:none;color:inherit;">
            <span class="item-icon"><?= $l['completed'] ? '✅' : ($typeIcons[$l['type']]??'📄') ?></span>
            <span style="flex:1;font-size:13px;"><?= htmlspecialchars($l['title']) ?></span>
            <span class="item-duration" style="font-size:11px;"><?= $l['duration_min'] ?>د</span>
          </a>
          <?php endforeach; ?>
        </div>
      </div>
      <?php endforeach; ?>

      <?php if (!empty($noSectionLessons)): ?>
      <?php foreach ($noSectionLessons as $l): ?>
      <a href="?id=<?= $courseId ?>&lesson=<?= $l['lesson_id'] ?>"
         class="curriculum-item <?= $l['lesson_id']==$lessonId?'active':'' ?> <?= $l['completed']?'completed':'' ?>"
         style="text-decoration:none;color:inherit;border-bottom:1px solid var(--border);">
        <span class="item-icon"><?= $l['completed'] ? '✅' : ($typeIcons[$l['type']]??'📄') ?></span>
        <span style="flex:1;font-size:13px;"><?= htmlspecialchars($l['title']) ?></span>
        <span class="item-duration" style="font-size:11px;"><?= $l['duration_min'] ?>د</span>
      </a>
      <?php endforeach; ?>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php endif; ?>

<script src="js/app.js"></script>
<script nonce="<?= Security::getNonce() ?>">
// تعليم الخيار المحدد
document.querySelectorAll('.quiz-option').forEach(opt => {
  opt.addEventListener('click', function() {
    const name = this.querySelector('input').name;
    document.querySelectorAll(`input[name="${name}"]`).forEach(inp => {
      inp.closest('.quiz-option').classList.remove('selected');
    });
    this.classList.add('selected');
    this.querySelector('input').checked = true;
  });
});
</script>
</body>
</html>
