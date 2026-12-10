<?php
// =====================================================
// config/container.php — DI Container Bindings
// يُحمَّل في bootstrap.php مرة واحدة
// =====================================================

use Ruya\Container\Container;
use Ruya\App\Contracts\{
    NotificationRepositoryInterface,
    AuditRepositoryInterface,
    BackupRepositoryInterface,
    RbacRepositoryInterface
};
use Ruya\App\Repositories\{
    NotificationRepository,
    AuditRepository,
    BackupRepository,
    RbacRepository
};
use Ruya\App\Services\{
    NotificationService,
    AuditService,
    BackupService,
    RestoreService,
    RbacService
};

$container = Container::getInstance();

// ── Repositories (singletons — نفس الـ instance في كل الـ request) ──
$container->singleton(NotificationRepositoryInterface::class, NotificationRepository::class);
$container->singleton(AuditRepositoryInterface::class,        AuditRepository::class);
$container->singleton(BackupRepositoryInterface::class,       BackupRepository::class);
$container->singleton(RbacRepositoryInterface::class,         RbacRepository::class);

// Aliases (للكود القديم الذي يستخدم class name مباشرة)
$container->singleton(NotificationRepository::class, NotificationRepository::class);
$container->singleton(AuditRepository::class,        AuditRepository::class);
$container->singleton(BackupRepository::class,       BackupRepository::class);
$container->singleton(RbacRepository::class,         RbacRepository::class);

// ── Services (singletons) ────────────────────────────
$container->singleton(NotificationService::class);
$container->singleton(RbacService::class);
$container->singleton(BackupService::class);
$container->singleton(RestoreService::class);

// AuditService — static methods، لا يحتاج singleton في الـ Container
// لكن نُسجّله للتوافق
$container->singleton(AuditService::class);

return $container;
