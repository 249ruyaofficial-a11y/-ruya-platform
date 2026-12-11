<?php
namespace Ruya\Tests\Unit;

use Ruya\Tests\Support\TestCase;

/**
 * TenantContextEstablishmentTest — يحرس ضد رجوع ثغرة institution_id
 * المفقودة على كل مسارات إنشاء الجلسة، وضد رجوع الأخطاء الفادحة في
 * Gate.php/Validator.php، وضد رجوع حقن institution_id من العميل.
 *
 * اختبارات على نص المصدر — لا يوجد DB في بيئة الاختبار الحالية.
 */
class TenantContextEstablishmentTest extends TestCase
{
    public function test_normal_login_resolves_institution_id_from_institution_users(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/core/Auth.php');
        $this->assertStringContainsString(
            "SELECT institution_id FROM institution_users WHERE user_id=?", $src
        );
    }

    public function test_api_token_verification_resolves_institution_id(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/core/ApiToken.php');
        $this->assertStringContainsString('SELECT institution_id FROM institution_users', $src);
        $this->assertStringContainsString('$row[\'institution_id\'] = $membership[\'institution_id\'] ?? null;', $src);
    }

    public function test_api_token_verification_checks_soft_delete(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/core/ApiToken.php');
        $this->assertStringContainsString('u.deleted_at', $src);
    }

    public function test_mfa_verification_resolves_institution_id(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/api/v1/mfa/index.php');
        $this->assertStringContainsString('institution_users', $src);
        $this->assertStringContainsString("\$_SESSION['institution_id']", $src);
    }

    public function test_gate_authorize_api_tenant_declared_exactly_once(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/core/Gate.php');
        $this->assertSame(1, substr_count($src, 'function authorizeApiTenant'));
    }

    public function test_validator_required_declared_exactly_once_per_form(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/core/Validator.php');
        $this->assertSame(1, substr_count($src, 'function isPresent'));
        $this->assertSame(1, substr_count($src, 'function required(string $field'));
    }

    public function test_parent_controller_derives_institution_id_server_side(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/app/Controllers/ParentController.php');
        $this->assertStringNotContainsString("\$_POST['institution_id']", $src);
        $this->assertStringContainsString('resolveStudentInstitutionId', $src);
    }

    public function test_admin_controller_announcement_broadcast_is_institution_scoped(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/app/Controllers/AdminController.php');
        $this->assertMatchesRegularExpression(
            '/Notify::broadcast\([^)]*TenantContext::id\(\)/', $src
        );
    }

    public function test_admin_controller_tenant_checks_use_centralized_tenant_context(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/app/Controllers/AdminController.php');
        $fns = ['approveReceipt', 'rejectReceipt', 'toggleCourse', 'deleteAnnouncement', 'replyRequest'];
        foreach ($fns as $fn) {
            $start = strpos($src, "function {$fn}(");
            $this->assertNotFalse($start, "Could not locate {$fn}()");
            $body = substr($src, $start, 900);
            $this->assertStringContainsString('TenantContext::id()', $body, "{$fn}() must use TenantContext");
        }
    }

    public function test_notifications_broadcast_uses_centralized_tenant_context(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/api/v1/notifications/index.php');
        $this->assertStringContainsString('TenantContext::id()', $src);
        $this->assertStringNotContainsString("!Gate::hasRole(ROLE_OWNER))", $src);
    }


    public function test_users_api_requires_tenant_membership_before_mutation(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/api/v1/users/index.php');
        $this->assertStringContainsString('TenantContext::require()', $src);
        $this->assertStringContainsString('institution_users WHERE user_id=? AND institution_id=?', $src);
    }

    public function test_courses_api_uses_centralized_tenant_scope(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/api/v1/courses/index.php');
        $this->assertStringContainsString('TenantContext::addScope($where, $params, $types, \'c.institution_id\')', $src);
    }

    public function test_queue_worker_restores_tenant_context_and_allowlists_jobs(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/src/Queue/JobQueue.php');
        $this->assertStringContainsString('ALLOWED_JOB_CLASSES', $src);
        $this->assertStringContainsString('TenantContext::as($tenantId', $src);
        $this->assertStringContainsString('TenantContext::withoutScope', $src);
        $this->assertStringContainsString('Queued job has no valid tenant scope', $src);
    }

    public function test_production_uploads_require_fail_closed_antivirus(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/config/app.php');
        $this->assertStringContainsString('CLAMAV_ENABLED=false', $src);
        $this->assertStringContainsString('CLAMAV_FAIL_CLOSED=false', $src);
    }

    public function test_student_controller_does_not_trust_client_institution_id(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/app/Controllers/StudentController.php');
        $this->assertStringNotContainsString("postInt('institution_id')", $src);
    }

    public function test_files_serve_uses_audit_owner_and_tenant_for_private_paths(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/api/v1/files/serve.php');
        $this->assertStringContainsString('upload_audit_log', $src);
        $this->assertStringContainsString('$isInstitutionAdmin = $roleId === ROLE_INSTITUTION', $src);
        $this->assertStringContainsString('TenantContext::require()', $src);
        $this->assertStringContainsString('PRIVATE_FILE_OWNER_MISMATCH', $src);
    }

    public function test_tenant_middleware_does_not_fail_open_without_context(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/src/Http/TenantMiddleware.php');
        $this->assertStringContainsString('TenantContext::require()', $src);
        $this->assertStringNotContainsString('if (!$sessionInstId) return', $src);
    }

    public function test_user_model_scopes_reads_and_mutations_through_membership(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/app/Models/UserModel.php');
        $this->assertStringContainsString('institution_users', $src);
        $this->assertStringContainsString('public function delete(int $id): bool', $src);
        $this->assertStringContainsString('public function update(int $id, array $data): bool', $src);
    }

    public function test_course_service_enforces_enrollment_institution_match(): void
    {
        $src = file_get_contents(RUYA_ROOT . '/app/Services/CourseService.php');
        $this->assertStringContainsString('Cross-institution enrollment attempt', $src);
    }
    public function test_student_and_parent_read_paths_are_tenant_scoped(): void
    {
        $student = file_get_contents(RUYA_ROOT . '/app/Controllers/StudentController.php');
        $parent = file_get_contents(RUYA_ROOT . '/app/Controllers/ParentController.php');
        $this->assertStringContainsString('TenantContext::require()', $student);
        $this->assertStringContainsString('assertChild', $parent);
        $this->assertStringContainsString("institution_id=? AND piu.role_in_inst='parent'", $parent);
        $this->assertStringContainsString("siu.institution_id=piu.institution_id AND siu.role_in_inst='student'", $parent);
    }

    public function test_teacher_notes_have_a_tenant_column_and_tenant_scoped_reads(): void
    {
        $migration = file_get_contents(RUYA_ROOT . '/migrations/034_teacher_notes_tenant_scope.sql');
        $teacher = file_get_contents(RUYA_ROOT . '/app/Controllers/TeacherController.php');
        $this->assertStringContainsString('ADD COLUMN IF NOT EXISTS institution_id', $migration);
        $this->assertStringContainsString('tn.institution_id=?', $teacher);
        $this->assertStringContainsString('institution_id, note, is_private', $teacher);
    }

    public function test_postgres_connections_verify_tls_and_bind_null_values_as_null(): void
    {
        $config = file_get_contents(RUYA_ROOT . '/config/app.php');
        $database = file_get_contents(RUYA_ROOT . '/core/Database.php');
        $this->assertStringContainsString("DB_SSLMODE !== 'verify-full'", $config);
        $this->assertStringContainsString('sslrootcert=', $database);
        $this->assertStringContainsString('PDO::PARAM_NULL', $database);
    }

    public function test_usage_job_is_explicitly_allowlisted(): void
    {
        $queue = file_get_contents(RUYA_ROOT . '/src/Queue/JobQueue.php');
        $this->assertStringContainsString('RecordUsageJob::class', $queue);
        $this->assertFileExists(RUYA_ROOT . '/src/Queue/Jobs/RecordUsageJob.php');
    }

}
