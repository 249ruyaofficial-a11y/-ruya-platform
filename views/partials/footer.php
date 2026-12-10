<?php
// =====================================================
// views/partials/footer.php — Shared footer & scripts
//
// المتغيرات الاختيارية:
//   $extraJs — ملف JS إضافي للصفحة (string)
// =====================================================
?>
<script src="<?= rtrim(APP_URL,'/') ?>/js/app.js"></script>
<?php if (!empty($extraJs)): ?>
<script src="<?= rtrim(APP_URL,'/') ?>/js/pages/<?= htmlspecialchars($extraJs) ?>"
        nonce="<?= \Ruya\Core\Security::getNonce() ?>"></script>
<?php endif; ?>
<?php if (!empty($inlineJs)): ?>
<script nonce="<?= \Ruya\Core\Security::getNonce() ?>">
<?= $inlineJs ?>
</script>
<?php endif; ?>
</body>
</html>
