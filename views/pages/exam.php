<?php
// =====================================================
// exam.php — صفحة أداء الامتحان للطالب
// =====================================================
require_once 'bootstrap.php';
require_once 'app/Models/BaseModel.php';
require_once 'app/Models/ExamModel.php';
require_once 'app/Controllers/BaseController.php';
require_once 'app/Controllers/ExamController.php';

Middleware::forAuthenticated();

$db         = Database::getInstance();
$uid        = (int)$_SESSION['user_id'];
$controller = new ExamController();

$quizId = Security::sanitizeInt($_GET['quiz_id'] ?? 0);
$view   = Security::sanitizeString($_GET['view'] ?? 'take', 20); // take | result | report

$result  = $controller->handle();
$msgType = $result['type'];
$msgText = $result['text'];

// --- جلب بيانات الامتحان ---
$quiz = $controller->getQuizWithQuestions($quizId);
if (!$quiz) {
    header('Location: index.php');
    exit;
}

// --- منع الطالب من الدخول إذا استنفد المحاولات ---
$attemptsUsed = 0;
$canTake      = true;
if (Gate::hasRole(ROLE_STUDENT)) {
    $attemptsUsed = count($controller->getStudentAttempts($quizId));
    $canTake      = ($quiz['max_attempts'] === 0 || $attemptsUsed < $quiz['max_attempts'])
                  && $quiz['is_published'];
}

// --- صفحة النتيجة ---
$attemptResult = null;
if ($view === 'result' && isset($_GET['attempt_id'])) {
    $attemptResult = $controller->getAttemptResult((int)$_GET['attempt_id']);
}

// --- تقرير المعلم ---
$report = null;
if ($view === 'report' && Gate::hasRole(ROLE_TEACHER, ROLE_ADMIN, ROLE_OWNER)) {
    $report = $controller->getReport($quizId);
}

$csrfToken  = Auth::generateCsrf();
$notifCount = Notify::unreadCount($uid);
?>
<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1.0">
<meta name="csrf-token" content="<?= Auth::csrfToken() ?>">
<title><?= htmlspecialchars($quiz['title']) ?> | رؤية</title>
<link rel="stylesheet" href="css/style.css">
<style nonce="<?= Security::getNonce() ?>">
.exam-wrap    { max-width: 800px; margin: 40px auto; padding: 0 16px; }
.exam-header  { background: var(--primary-dark,#1e40af); color:#fff; border-radius:12px; padding:28px 32px; margin-bottom:24px; }
.exam-header h1 { font-size:22px; margin:0 0 8px; }
.exam-meta    { display:flex; gap:20px; flex-wrap:wrap; font-size:13px; opacity:.85; }
.timer-box    { background:#fff; color:var(--primary); font-size:28px; font-weight:900;
                border-radius:10px; padding:10px 20px; text-align:center; min-width:100px; }
.timer-box.danger { color:#ef4444; animation: pulse 1s infinite; }
@keyframes pulse { 0%,100%{opacity:1} 50%{opacity:.6} }
.question-card { background:#fff; border-radius:12px; border:1.5px solid var(--border);
                 padding:24px; margin-bottom:16px; }
.question-num  { font-size:12px; color:var(--mid); margin-bottom:8px; }
.question-text { font-size:16px; font-weight:600; margin-bottom:16px; line-height:1.6; }
.option-label  { display:flex; align-items:center; gap:10px; padding:12px 16px;
                 border:1.5px solid var(--border); border-radius:8px; margin-bottom:8px;
                 cursor:pointer; transition:all .15s; }
.option-label:hover        { border-color:var(--primary); background:var(--light); }
.option-label input:checked + span { color:var(--primary); font-weight:700; }
.option-label:has(input:checked)   { border-color:var(--primary); background:#eff6ff; }
.option-correct { border-color:#22c55e!important; background:#f0fdf4!important; }
.option-wrong   { border-color:#ef4444!important; background:#fef2f2!important; }
.explanation    { background:#fffbeb; border:1px solid #fcd34d; border-radius:8px;
                  padding:12px 16px; font-size:13px; margin-top:12px; }
.progress-header{ display:flex; align-items:center; justify-content:space-between; margin-bottom:12px; }
.exam-progress  { background:var(--border); border-radius:99px; height:6px; }
.exam-progress-fill { background:var(--primary); border-radius:99px; height:6px; transition:width .3s; }
.stat-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:12px; margin:16px 0; }
.stat-box  { background:var(--light); border-radius:10px; padding:14px; text-align:center; }
.stat-box .val { font-size:24px; font-weight:800; color:var(--primary); }
.stat-box .lbl { font-size:12px; color:var(--mid); }
.result-badge  { font-size:64px; text-align:center; margin:16px 0; }
</style>
</head>
<body style="background:var(--light,#f0f4ff);">

<header class="site-header" style="position:sticky;top:0;z-index:100;">
  <a href="index.php" class="logo"><span class="logo-ar">رؤية</span></a>
  <nav class="header-nav">
    <?php if (Gate::hasRole(ROLE_STUDENT)): ?>
      <a href="student_page.php" class="btn btn-ghost btn-sm">← لوحتي</a>
    <?php elseif (Gate::hasRole(ROLE_TEACHER)): ?>
      <a href="teacher_page.php?tab=exams" class="btn btn-ghost btn-sm">← لوحتي</a>
    <?php endif; ?>
    <a href="logout.php" class="btn btn-ghost btn-sm">خروج</a>
  </nav>
</header>

<div class="exam-wrap">

<?php if ($msgType): ?>
<div class="alert alert-<?= $msgType === 'success' ? 'success' : 'danger' ?>" style="margin-bottom:16px;">
  <?= htmlspecialchars($msgText) ?>
</div>
<?php endif; ?>

<!-- =================== RESULT VIEW =================== -->
<?php if ($view === 'result' && $attemptResult): ?>
<div class="exam-header">
  <h1>📋 نتيجة: <?= htmlspecialchars($quiz['title']) ?></h1>
</div>

<div class="card" style="text-align:center;padding:32px;">
  <div class="result-badge"><?= $attemptResult['passed'] ? '🎉' : '😔' ?></div>
  <h2 style="font-size:20px;margin-bottom:8px;">
    <?= $attemptResult['passed'] ? 'مبروك! لقد اجتزت الامتحان' : 'لم تجتز الامتحان هذه المرة' ?>
  </h2>
  <p style="font-size:32px;font-weight:900;color:<?= $attemptResult['passed'] ? '#22c55e' : '#ef4444' ?>;">
    <?= $attemptResult['percentage'] ?>%
  </p>
  <p style="color:var(--mid);margin-bottom:20px;">
    <?= $attemptResult['score'] ?> / <?= $attemptResult['max_score'] ?> نقطة
    | الوقت: <?= $attemptResult['time_taken_min'] ?> دقيقة
  </p>
  <div class="stat-grid">
    <div class="stat-box"><div class="val"><?= $quiz['question_count'] ?></div><div class="lbl">عدد الأسئلة</div></div>
    <div class="stat-box"><div class="val"><?= $quiz['pass_score'] ?>%</div><div class="lbl">درجة النجاح</div></div>
    <div class="stat-box"><div class="val"><?= $attemptsUsed ?></div><div class="lbl">المحاولات المستخدمة</div></div>
  </div>

  <?php if ($attemptResult['allow_review'] && $attemptResult['show_answers']): ?>
  <hr style="margin:20px 0;">
  <h3 style="margin-bottom:16px;text-align:right;">مراجعة الإجابات</h3>
  <?php foreach ($attemptResult['questions'] as $i => $q):
    $detail  = current(array_filter($attemptResult['details'], fn($d) => $d['question_id'] == $q['question_id']));
    $options = json_decode($q['options_json'] ?? '[]', true);
    $stAns   = $detail['student_answer'] ?? null;
    $correct = (string)$q['correct_answer'];
  ?>
  <div class="question-card" style="text-align:right;">
    <div class="question-num">سؤال <?= $i+1 ?> · <?= $q['points'] ?> نقطة</div>
    <div class="question-text"><?= htmlspecialchars($q['question_text']) ?></div>
    <?php foreach ($options as $idx => $opt): ?>
    <div class="option-label <?= (string)$idx===$correct ? 'option-correct' : (((string)$idx===$stAns && $stAns!==$correct)?'option-wrong':'') ?>">
      <span><?= ['أ','ب','ج','د'][$idx]??$idx ?>.</span>
      <span><?= htmlspecialchars($opt) ?></span>
      <?php if ((string)$idx===$correct): ?><span style="margin-right:auto;color:#22c55e;">✔</span><?php endif; ?>
      <?php if ((string)$idx===$stAns && $stAns!==$correct): ?><span style="margin-right:auto;color:#ef4444;">✘</span><?php endif; ?>
    </div>
    <?php endforeach; ?>
    <?php if ($q['explanation']): ?>
    <div class="explanation">💡 <?= htmlspecialchars($q['explanation']) ?></div>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>
  <?php endif; ?>

  <div style="margin-top:20px;display:flex;gap:10px;justify-content:center;flex-wrap:wrap;">
    <?php if ($canTake && !$attemptResult['passed']): ?>
    <a href="exam.php?quiz_id=<?= $quizId ?>" class="btn btn-primary">🔄 إعادة المحاولة</a>
    <?php endif; ?>
    <a href="student_page.php" class="btn btn-ghost">← العودة للوحة</a>
  </div>
</div>

<!-- =================== REPORT VIEW (Teacher) =================== -->
<?php elseif ($view === 'report' && $report): ?>
<div class="exam-header">
  <h1>📊 تقرير: <?= htmlspecialchars($quiz['title']) ?></h1>
  <div class="exam-meta">
    <span>📅 <?= date('Y-m-d H:i') ?></span>
    <span>❓ <?= $quiz['question_count'] ?> سؤال</span>
  </div>
</div>
<div class="stat-grid">
  <div class="stat-box"><div class="val"><?= $report['total_attempts'] ?></div><div class="lbl">إجمالي المحاولات</div></div>
  <div class="stat-box"><div class="val" style="color:#22c55e;"><?= $report['passed'] ?></div><div class="lbl">نجح</div></div>
  <div class="stat-box"><div class="val" style="color:#ef4444;"><?= $report['failed'] ?></div><div class="lbl">رسب</div></div>
  <div class="stat-box"><div class="val"><?= $report['pass_rate'] ?>%</div><div class="lbl">نسبة النجاح</div></div>
  <div class="stat-box"><div class="val"><?= $report['avg_score'] ?>%</div><div class="lbl">المتوسط</div></div>
</div>
<div class="card">
  <div class="card-header"><h3>📋 الأسئلة الأصعب</h3></div>
  <div class="card-body">
    <div class="table-responsive">
    <table class="table">
      <thead><tr><th>السؤال</th><th>نسبة الإجابة الصحيحة</th></tr></thead>
      <tbody>
      <?php foreach ($report['question_stats'] as $qs): ?>
      <tr>
        <td><?= htmlspecialchars(mb_substr($qs['question_text'],0,80)) ?></td>
        <td>
          <div style="display:flex;align-items:center;gap:8px;">
            <div style="flex:1;background:var(--border);border-radius:99px;height:8px;">
              <div style="width:<?= $qs['success_rate'] ?>%;background:<?= $qs['success_rate']>=60?'#22c55e':'#ef4444' ?>;border-radius:99px;height:8px;"></div>
            </div>
            <span style="font-weight:700;min-width:40px;"><?= $qs['success_rate'] ?>%</span>
          </div>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
</div>

<!-- =================== TAKE EXAM VIEW =================== -->
<?php elseif ($view === 'take'): ?>

<div class="exam-header" style="display:flex;justify-content:space-between;align-items:flex-start;flex-wrap:wrap;gap:16px;">
  <div>
    <h1><?= htmlspecialchars($quiz['title']) ?></h1>
    <div class="exam-meta">
      <span>❓ <?= $quiz['question_count'] ?> سؤال</span>
      <?php if ($quiz['time_limit_min']>0): ?><span>⏱ <?= $quiz['time_limit_min'] ?> دقيقة</span><?php endif; ?>
      <span>📊 درجة النجاح: <?= $quiz['pass_score'] ?>%</span>
      <span>🔄 المحاولات: <?= $attemptsUsed ?>/<?= $quiz['max_attempts']?:' ∞' ?></span>
    </div>
    <?php if ($quiz['instructions']): ?>
    <p style="margin-top:10px;opacity:.9;font-size:14px;"><?= htmlspecialchars($quiz['instructions']) ?></p>
    <?php endif; ?>
  </div>
  <?php if ($quiz['time_limit_min']>0): ?>
  <div class="timer-box" id="exam-timer">
    <?= $quiz['time_limit_min'] ?>:00
  </div>
  <?php endif; ?>
</div>

<?php if (!$canTake): ?>
<div class="alert alert-warning">
  <?= !$quiz['is_published'] ? '⚠️ هذا الامتحان غير منشور حالياً' : '⚠️ لقد استنفدت جميع محاولاتك لهذا الامتحان' ?>
</div>
<?php else: ?>

<div class="progress-header">
  <span style="font-size:13px;color:var(--mid);">التقدم</span>
  <span id="answered-count" style="font-size:13px;color:var(--mid);">0 / <?= $quiz['question_count'] ?></span>
</div>
<div class="exam-progress" style="margin-bottom:20px;">
  <div class="exam-progress-fill" id="exam-progress-bar" style="width:0%;"></div>
</div>

<form method="POST" id="exam-form" data-loading>
  <input type="hidden" name="csrf_token" value="<?= $csrfToken ?>">
  <input type="hidden" name="quiz_id" value="<?= $quizId ?>">
  <input type="hidden" name="started_at" value="<?= date('Y-m-d H:i:s') ?>" id="started-at">
  <input type="hidden" name="submit_exam" value="1">

  <?php foreach ($quiz['questions'] as $i => $q):
    $options = json_decode($q['options_json'] ?? '[]', true);
  ?>
  <div class="question-card" id="q-<?= $q['question_id'] ?>">
    <div class="question-num">سؤال <?= $i+1 ?> من <?= $quiz['question_count'] ?> · <?= $q['points'] ?> نقطة</div>
    <div class="question-text"><?= htmlspecialchars($q['question_text']) ?></div>

    <?php if ($q['question_type'] === 'mcq' || $q['question_type'] === 'true_false'): ?>
    <?php foreach ($options as $idx => $opt): ?>
    <label class="option-label" data-qid="<?= $q['question_id'] ?>">
      <input type="radio" name="answers[<?= $q['question_id'] ?>]" value="<?= $idx ?>"
             onchange="updateProgress()" style="accent-color:var(--primary);">
      <span><?= ['أ','ب','ج','د'][$idx]??($idx+1) ?>. <?= htmlspecialchars($opt) ?></span>
    </label>
    <?php endforeach; ?>
    <?php else: ?>
    <textarea name="answers[<?= $q['question_id'] ?>]"
              class="form-control" rows="3"
              placeholder="اكتب إجابتك هنا..."
              onchange="updateProgress()" style="margin-top:8px;"></textarea>
    <?php endif; ?>
  </div>
  <?php endforeach; ?>

  <div style="display:flex;justify-content:flex-end;gap:10px;margin-top:8px;">
    <button type="button" class="btn btn-ghost" onclick="if(confirm('هل تريد مغادرة الامتحان؟')) window.history.back();">إلغاء</button>
    <button type="submit" id="submit-btn" class="btn btn-primary" onclick="return confirmSubmit()">
      ✅ تسليم الامتحان
    </button>
  </div>
</form>
<?php endif; ?>
<?php endif; ?>

</div>

<script src="js/app.js"></script>
<script nonce="<?= Security::getNonce() ?>">
// ===== Timer =====
<?php if ($quiz['time_limit_min'] > 0 && $canTake && $view === 'take'): ?>
(function() {
  const el      = document.getElementById('exam-timer');
  const form    = document.getElementById('exam-form');
  if (!el || !form) return;
  let secs      = <?= $quiz['time_limit_min'] * 60 ?>;

  const interval = setInterval(() => {
    secs--;
    const m = String(Math.floor(secs/60)).padStart(2,'0');
    const s = String(secs%60).padStart(2,'0');
    el.textContent = m + ':' + s;

    if (secs <= 60)  el.classList.add('danger');
    if (secs <= 0) {
      clearInterval(interval);
      el.textContent = '00:00';
      showToast('⏰ انتهى الوقت — يتم التسليم تلقائياً', 'warning', 5000);
      // إضافة hidden input لـ auto_submit
      const h = document.createElement('input');
      h.type = 'hidden'; h.name = 'is_auto_submit'; h.value = '1';
      form.appendChild(h);
      setTimeout(() => form.submit(), 1500);
    }
  }, 1000);
})();
<?php endif; ?>

// ===== Progress tracker =====
const totalQ = <?= $quiz['question_count'] ?>;
function updateProgress() {
  const answered = document.querySelectorAll(
    '#exam-form input[type="radio"]:checked, #exam-form textarea:not([value=""])'
  ).length;
  document.getElementById('answered-count').textContent = answered + ' / ' + totalQ;
  const pct = totalQ > 0 ? (answered/totalQ*100) : 0;
  const bar = document.getElementById('exam-progress-bar');
  if (bar) bar.style.width = pct + '%';
}

function confirmSubmit() {
  const answered = document.querySelectorAll('#exam-form input[type="radio"]:checked').length;
  const unanswered = totalQ - answered;
  if (unanswered > 0) {
    return confirm(`لديك ${unanswered} سؤال لم تُجب عليه. هل تريد التسليم الآن؟`);
  }
  return confirm('هل أنت متأكد من تسليم الامتحان؟');
}
</script>
</body>
</html>
