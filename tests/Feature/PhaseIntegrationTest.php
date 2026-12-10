<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;

/**
 * PhaseIntegrationTest — يتحقق أن كل phases مكتملة بشكل صحيح
 */
class PhaseIntegrationTest extends TestCase
{
    // ── Phase 1: RBAC ─────────────────────────────────

    public function test_phase1_rbac_migration_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/migrations/024_rbac_dynamic.sql');
    }

    public function test_phase1_rbac_classes_exist(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/app/Repositories/RbacRepository.php');
        $this->assertFileExists(RUYA_ROOT . '/app/Services/RbacService.php');
        $this->assertFileExists(RUYA_ROOT . '/app/Contracts/RbacRepositoryInterface.php');
        $this->assertFileExists(RUYA_ROOT . '/api/v1/rbac/index.php');
    }

    public function test_phase1_rbac_service_uses_interface(): void
    {
        $content = file_get_contents(RUYA_ROOT . '/app/Services/RbacService.php');
        $this->assertStringContainsString('RbacRepositoryInterface', $content,
            'RbacService يجب أن يستخدم Interface بدل concrete class');
    }

    public function test_phase1_permissions_class_has_db_fallback(): void
    {
        $content = file_get_contents(RUYA_ROOT . '/core/Permissions.php');
        $this->assertStringContainsString('dbAvailable', $content);
        $this->assertStringContainsString('fallback', $content);
    }

    // ── Phase 2: Audit Trail ──────────────────────────

    public function test_phase2_audit_migration_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/migrations/025_audit_trail.sql');
    }

    public function test_phase2_audit_wired_to_auth(): void
    {
        $auth = file_get_contents(RUYA_ROOT . '/core/Auth.php');
        $this->assertStringContainsString('AuditService', $auth,
            'Auth.php يجب أن يستدعي AuditService عند login/logout');
    }

    public function test_phase2_audit_endpoint_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/api/v1/audit-logs/index.php');
    }

    // ── Phase 3: Notifications ────────────────────────

    public function test_phase3_notification_migration_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/migrations/026_notification_center.sql');
    }

    public function test_phase3_notification_service_has_all_types(): void
    {
        $content = file_get_contents(RUYA_ROOT . '/app/Services/NotificationService.php');
        foreach (['gradePosted', 'absenceRecorded', 'examScheduled', 'paymentStatus', 'systemAnnouncement'] as $method) {
            $this->assertStringContainsString($method, $content,
                "NotificationService يجب أن يحتوي على {$method}()");
        }
    }

    public function test_phase3_notify_facade_has_new_methods(): void
    {
        $content = file_get_contents(RUYA_ROOT . '/core/Notify.php');
        $this->assertStringContainsString('absenceRecorded', $content);
        $this->assertStringContainsString('archiveAllRead', $content);
    }

    // ── Phase 4: Backup ───────────────────────────────

    public function test_phase4_backup_migration_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/migrations/027_backup_system.sql');
    }

    public function test_phase4_backup_cli_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/cli/backup.php');
    }

    public function test_phase4_backup_service_has_all_methods(): void
    {
        $content = file_get_contents(RUYA_ROOT . '/app/Services/BackupService.php');
        foreach (['backupDatabase', 'backupUploads', 'backupFull', 'verifyBackup', 'getStatus', 'cleanExpired'] as $m) {
            $this->assertStringContainsString($m, $content, "BackupService::$m() مفقود");
        }
    }

    public function test_phase4_restore_service_has_dry_run(): void
    {
        $content = file_get_contents(RUYA_ROOT . '/app/Services/RestoreService.php');
        $this->assertStringContainsString('dryRun', $content,
            'RestoreService يجب أن يدعم dry-run mode');
    }

    // ── Phase 6: DI Container ─────────────────────────

    public function test_phase6_container_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/src/Container/Container.php');
        $this->assertFileExists(RUYA_ROOT . '/config/container.php');
    }

    public function test_phase6_contracts_defined(): void
    {
        foreach (['Notification','Audit','Backup','Rbac'] as $name) {
            $this->assertFileExists(
                RUYA_ROOT . "/app/Contracts/{$name}RepositoryInterface.php",
                "{$name}RepositoryInterface.php مفقود"
            );
        }
    }

    public function test_phase6_services_use_constructor_injection(): void
    {
        $services = ['NotificationService','RbacService','BackupService','RestoreService'];
        foreach ($services as $svc) {
            $path    = RUYA_ROOT . "/app/Services/{$svc}.php";
            $content = file_get_contents($path);
            $this->assertStringContainsString('Interface $', $content,
                "{$svc} يجب أن يقبل Interface في الـ constructor");
        }
    }

    public function test_phase6_repositories_implement_contracts(): void
    {
        foreach (['Notification','Audit','Backup','Rbac'] as $name) {
            $path    = RUYA_ROOT . "/app/Repositories/{$name}Repository.php";
            $content = file_get_contents($path);
            $this->assertStringContainsString('implements', $content,
                "{$name}Repository يجب أن يُنفّذ Contract");
        }
    }

    // ── Phase 7: Monitoring ───────────────────────────

    public function test_phase7_sentry_service_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/src/Monitoring/SentryService.php');
    }

    public function test_phase7_metrics_endpoint_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/api/v1/metrics.php');
    }

    public function test_phase7_prometheus_config_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/docker/prometheus.yml');
    }

    public function test_phase7_grafana_dashboard_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/docker/grafana/dashboards/ruya.json');
    }

    public function test_phase7_metrics_includes_backup_metrics(): void
    {
        $content = file_get_contents(RUYA_ROOT . '/api/v1/metrics.php');
        $this->assertStringContainsString('backup_failed_24h', $content);
        $this->assertStringContainsString('audit_critical_1h', $content);
    }
}
