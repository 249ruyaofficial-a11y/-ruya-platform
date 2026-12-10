<?php
// =====================================================
// core/aliases.php — Backward Compatibility Aliases
//
// يسمح للكود القديم باستخدام أسماء الـ classes
// بدون namespace حتى يتم تحديثه تدريجياً.
//
// يُحمَّل في bootstrap.php بعد autoload مباشرة.
// احذف هذا الملف بعد تحديث كل استخدامات الـ classes
// في الكود القديم إلى Ruya\Core\ClassName.
// =====================================================

$coreAliases = [
    'Database'       => \Ruya\Core\Database::class,
    'Auth'           => \Ruya\Core\Auth::class,
    'Gate'           => \Ruya\Core\Gate::class,
    'Logger'         => \Ruya\Core\Logger::class,
    'RateLimiter'    => \Ruya\Core\RateLimiter::class,
    'Security'       => \Ruya\Core\Security::class,
    'SecurityLogger' => \Ruya\Core\SecurityLogger::class,
    'Tenant'         => \Ruya\Core\Tenant::class,
    'Validator'      => \Ruya\Core\Validator::class,
    'Middleware'     => \Ruya\Core\Middleware::class,
    'Permissions'    => \Ruya\Core\Permissions::class,
    'Notify'         => \Ruya\Core\Notify::class,
    'ApiToken'       => \Ruya\Core\ApiToken::class,
];

foreach ($coreAliases as $alias => $fqcn) {
    if (!class_exists($alias, false) && class_exists($fqcn, true)) {
        class_alias($fqcn, $alias);
    }
}

// FeatureFlag — أُضيف في هذه المرحلة
if (!class_exists('FeatureFlag', false) && class_exists(\Ruya\Core\FeatureFlag::class, true)) {
    class_alias(\Ruya\Core\FeatureFlag::class, 'FeatureFlag');
}
