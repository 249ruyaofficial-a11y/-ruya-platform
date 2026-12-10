<?php
// =====================================================
// views/partials/flash.php — Flash message display
//
// المتغيرات المطلوبة:
//   $msgType — 'success' | 'error' | '' 
//   $msgText — نص الرسالة
// =====================================================
if (!empty($msgText)): ?>
<div class="alert alert-<?= $msgType === 'success' ? 'success' : 'error' ?>"
     role="alert"
     style="margin:12px 16px 0;">
  <?= htmlspecialchars($msgText) ?>
</div>
<?php endif; ?>
