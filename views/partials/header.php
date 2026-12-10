<?php
// =====================================================
// views/partials/header.php — Shared site header
//
// المتغيرات المطلوبة:
//   $pageLabel  — تسمية الصفحة في الـ header (string)
//   $uid        — user_id للمستخدم الحالي
//   $notifCount — عدد الإشعارات غير المقروءة
// =====================================================
$_notifIcons = ['grade'=>'📊','assignment'=>'📝','success'=>'✅','warning'=>'⚠️','system'=>'📢'];
?>
<header class="site-header">
  <a href="<?= rtrim(APP_URL,'/') ?>/" class="site-logo">
    <div class="logo-icon"><div class="logo-sun"></div><div class="logo-book"></div></div>
    <div class="logo-text-wrap"><span class="logo-ar">رؤية</span><span class="logo-en">Roya</span></div>
  </a>
  <div style="flex:1;padding:0 16px;font-weight:700;color:var(--dark);">
    <?= htmlspecialchars($pageLabel ?? '') ?>
  </div>
  <nav class="header-nav">
    <div style="position:relative;">
      <button class="notif-btn" id="notif-btn" aria-label="الإشعارات">🔔
        <?php if ($notifCount > 0): ?>
        <span class="notif-badge"><?= min($notifCount, 99) ?></span>
        <?php endif; ?>
      </button>
      <div class="notif-panel" id="notif-panel" role="dialog" aria-label="الإشعارات">
        <div class="card-header"><h3>🔔 الإشعارات</h3></div>
        <?php
        $recentNotifs = \Ruya\Core\Notify::getRecent($uid, 6);
        foreach ($recentNotifs as $_n): ?>
        <div class="notif-item <?= !$_n['is_read'] ? 'unread' : '' ?>">
          <span class="notif-item-icon">
            <?= $_notifIcons[$_n['type']] ?? 'ℹ️' ?>
          </span>
          <div>
            <div class="notif-item-title"><?= htmlspecialchars($_n['title']) ?></div>
            <div class="notif-item-time"><?= date('d/m H:i', strtotime($_n['created_at'])) ?></div>
          </div>
        </div>
        <?php endforeach; ?>
        <?php if (empty($recentNotifs)): ?>
        <div class="empty-state" style="padding:24px;">
          <div class="icon">📭</div><p>لا إشعارات</p>
        </div>
        <?php endif; ?>
      </div>
    </div>
    <div class="avatar" style="font-size:14px;" aria-hidden="true">
      <?= htmlspecialchars(mb_substr($_SESSION['username'] ?? '?', 0, 1), ENT_QUOTES, 'UTF-8') ?>
    </div>
    <span style="font-size:13px;color:var(--mid);">
      👋 <?= htmlspecialchars($_SESSION['username'] ?? '') ?>
    </span>
    <a href="<?= rtrim(APP_URL,'/') ?>/logout.php" class="btn btn-ghost btn-sm">خروج</a>
  </nav>
</header>
