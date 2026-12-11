<?php
namespace Ruya\Tests\Unit;

use Ruya\Tenant\TenantContext;
use Ruya\Core\AuthDatabase;
use Ruya\Tests\Support\TestCase;

/**
 * These are PostgreSQL integration tests (not SQL-source assertions).
 * CI provisions two isolated institutions and runs this suite as ruya_app.
 */
class TenantRlsIntegrationTest extends TestCase
{
    private \Database $db;

    protected function setUp(): void
    {
        parent::setUp();
        TenantContext::reset();
        $_SESSION = [];
        $this->db = \Database::getInstance();
    }

    protected function tearDown(): void
    {
        if ($this->db->getConnection()->inTransaction()) {
            $this->db->rollback();
        }
        TenantContext::reset();
        $_SESSION = [];
        parent::tearDown();
    }

    public function test_courses_are_isolated_between_two_institutions(): void
    {
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT title FROM courses WHERE course_id IN (?, ?) ORDER BY course_id',
                'ii', 920001, 920002
            )
        );
        $tenantB = TenantContext::as(910002, fn() =>
            $this->db->fetchAll(
                'SELECT title FROM courses WHERE course_id IN (?, ?) ORDER BY course_id',
                'ii', 920001, 920002
            )
        );

        $this->assertSame(['Tenant A course'], array_column($tenantA, 'title'));
        $this->assertSame(['Tenant B course'], array_column($tenantB, 'title'));
    }

    public function test_institutions_table_is_scoped_by_institution_primary_key(): void
    {
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT institution_id FROM institutions WHERE institution_id IN (?, ?) ORDER BY institution_id',
                'ii', 910001, 910002
            )
        );

        $this->assertSame([910001], array_map(
            'intval',
            array_column($tenantA, 'institution_id')
        ));
    }

    public function test_users_are_visible_only_to_their_tenant_via_app_role(): void
    {
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT user_id FROM users WHERE user_id IN (?, ?) ORDER BY user_id',
                'ii', 910003, 910004
            )
        );

        $this->assertSame([910003], array_map('intval', array_column($tenantA, 'user_id')));

        $authLookup = AuthDatabase::fetchOne(
            'SELECT COUNT(*) AS total FROM users WHERE user_id IN (?, ?)',
            'ii', 910003, 910004
        );
        $this->assertSame(2, (int)$authLookup['total']);
    }

    public function test_authentication_role_has_no_privilege_on_tenant_business_tables(): void
    {
        $privilege = AuthDatabase::fetchOne(
            "SELECT has_table_privilege(current_user, 'public.courses', 'SELECT') AS can_read"
        );

        $this->assertFalse(filter_var($privilege['can_read'], FILTER_VALIDATE_BOOLEAN));
    }

    public function test_identity_role_creates_user_and_first_membership_atomically(): void
    {
        $userId = TenantContext::as(910001, fn() => AuthDatabase::createUser([
            'username' => 'rls-created-user',
            'email' => 'rls-created-user@example.test',
            'password' => password_hash('RlsTestPass123!', PASSWORD_DEFAULT),
            'role_id' => 6,
        ], 910001, 'student'));

        $visible = TenantContext::as(910001, fn() =>
            $this->db->fetchOne('SELECT user_id FROM users WHERE user_id=?', 'i', $userId)
        );
        $this->assertSame($userId, (int)$visible['user_id']);
    }

    public function test_cross_tenant_insert_is_rejected_by_postgresql(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                'INSERT INTO courses (institution_id, instructor_id, title) VALUES (?, ?, ?)',
                'iis', 910002, 1, 'forbidden cross-tenant course'
            )
        );

        $this->assertFalse($result, 'RLS WITH CHECK must reject a cross-tenant insert');
    }

    public function test_explicit_system_bypass_can_read_across_tenants(): void
    {
        $rows = TenantContext::withoutScope(fn() =>
            $this->db->fetchAll(
                'SELECT title FROM courses WHERE course_id IN (?, ?) ORDER BY course_id',
                'ii', 920001, 920002
            )
        );

        $this->assertSame(
            ['Tenant A course', 'Tenant B course'],
            array_column($rows, 'title')
        );
    }

    public function test_cached_query_results_never_cross_tenant_context(): void
    {
        $sql = "SELECT c.title, series.n
                FROM public.courses c
                CROSS JOIN generate_series(1, 6) AS series(n)
                WHERE c.course_id IN (?, ?)
                ORDER BY c.course_id, series.n /* tenant cache isolation */";

        $this->db->clearCache();
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->cachedFetchAll(60, $sql, 'ii', 920001, 920002)
        );
        $tenantB = TenantContext::as(910002, fn() =>
            $this->db->cachedFetchAll(60, $sql, 'ii', 920001, 920002)
        );

        $this->assertSame(array_fill(0, 6, 'Tenant A course'), array_column($tenantA, 'title'));
        $this->assertSame(array_fill(0, 6, 'Tenant B course'), array_column($tenantB, 'title'));
    }

    public function test_cached_pre_tenant_memberships_are_separated_by_user(): void
    {
        $sql = "SELECT iu.institution_id, series.n
                FROM public.institution_users iu
                CROSS JOIN generate_series(1, 6) AS series(n)
                WHERE iu.role_in_inst = 'student'
                ORDER BY iu.institution_id, series.n /* user cache isolation */";

        $this->db->clearCache();
        $_SESSION['user_id'] = 910003;
        $userA = $this->db->cachedFetchAll(60, $sql);
        $_SESSION['user_id'] = 910004;
        $userB = $this->db->cachedFetchAll(60, $sql);

        $this->assertSame(array_fill(0, 6, 910001), array_map('intval', array_column($userA, 'institution_id')));
        $this->assertSame(array_fill(0, 6, 910002), array_map('intval', array_column($userB, 'institution_id')));
    }

    public function test_missing_tenant_context_fails_closed_for_private_courses(): void
    {
        TenantContext::reset();
        $_SESSION = [];

        $rows = $this->db->fetchAll(
            'SELECT course_id FROM courses WHERE institution_id IS NOT NULL AND course_id IN (?, ?)',
            'ii', 920001, 920002
        );

        $this->assertSame([], $rows);
    }

    public function test_authenticated_user_can_resolve_own_memberships_before_tenant_selection(): void
    {
        $_SESSION['user_id'] = 1;

        $rows = $this->db->fetchAll(
            'SELECT institution_id FROM institution_users WHERE user_id=? ORDER BY institution_id',
            'i', 1
        );

        $this->assertSame([910001, 910002], array_map(
            'intval',
            array_column($rows, 'institution_id')
        ));
    }

    public function test_transaction_cannot_switch_tenant_context_midway(): void
    {
        TenantContext::as(910001, function (): void {
            $this->db->beginTransaction();
            try {
                TenantContext::as(910002, function (): void {
                    $this->expectException(\LogicException::class);
                    $this->db->fetchOne('SELECT course_id FROM courses WHERE course_id=?', 'i', 920002);
                });
            } finally {
                if ($this->db->getConnection()->inTransaction()) {
                    $this->db->rollback();
                }
            }
        });
    }

    public function test_course_child_rows_inherit_parent_course_tenant(): void
    {
        $tenantA = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT title FROM course_sections WHERE section_id IN (?, ?) ORDER BY section_id',
                'ii', 930001, 930002
            )
        );

        $this->assertSame(['Tenant A section'], array_column($tenantA, 'title'));
    }

    public function test_quiz_answer_details_and_reports_are_isolated_between_tenants(): void
    {
        $tenantA = TenantContext::as(910001, fn() => [
            'details' => $this->db->fetchAll(
                'SELECT detail_id FROM quiz_answer_details WHERE detail_id IN (?, ?) ORDER BY detail_id',
                'ii', 980001, 980002
            ),
            'reports' => $this->db->fetchAll(
                'SELECT report_id FROM quiz_reports WHERE report_id IN (?, ?) ORDER BY report_id',
                'ii', 990001, 990002
            ),
        ]);
        $tenantB = TenantContext::as(910002, fn() => [
            'details' => $this->db->fetchAll(
                'SELECT detail_id FROM quiz_answer_details WHERE detail_id IN (?, ?) ORDER BY detail_id',
                'ii', 980001, 980002
            ),
            'reports' => $this->db->fetchAll(
                'SELECT report_id FROM quiz_reports WHERE report_id IN (?, ?) ORDER BY report_id',
                'ii', 990001, 990002
            ),
        ]);

        $this->assertSame([980001], array_map('intval', array_column($tenantA['details'], 'detail_id')));
        $this->assertSame([990001], array_map('intval', array_column($tenantA['reports'], 'report_id')));
        $this->assertSame([980002], array_map('intval', array_column($tenantB['details'], 'detail_id')));
        $this->assertSame([990002], array_map('intval', array_column($tenantB['reports'], 'report_id')));
    }

    public function test_answer_detail_cannot_pair_attempt_with_another_quiz_question(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                'INSERT INTO quiz_answer_details (attempt_id, question_id, student_answer) VALUES (?, ?, ?)',
                'iis', 970001, 960002, 'cross-quiz answer'
            )
        );

        $this->assertFalse($result, 'Composite quiz foreign keys must reject cross-quiz answer references');
    }

    public function test_lesson_cannot_attach_to_a_section_from_another_course(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                'INSERT INTO lessons (course_id, section_id, title) VALUES (?, ?, ?)',
                'iis', 920001, 930002, 'cross-course section reference'
            )
        );

        $this->assertFalse($result, 'A section must belong to the same course as its lesson');
    }

    public function test_enrollment_cannot_claim_another_students_institution(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                'INSERT INTO enrollments (student_id, course_id, institution_id) VALUES (?, ?, ?)',
                'iii', 910004, 920001, 910001
            )
        );

        $this->assertFalse($result, 'Enrollment institution must match an existing student membership');
    }

    public function test_course_instructor_must_belong_to_the_course_institution(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                "INSERT INTO courses (institution_id, instructor_id, title, access_type)
                 VALUES (?, ?, ?, 'institution')",
                'iis', 910001, 910004, 'cross-tenant instructor'
            )
        );

        $this->assertFalse($result, 'Course instructors must be members of the owning institution');
    }

    public function test_institution_staff_must_be_a_member_of_the_same_institution(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                'INSERT INTO institution_staff (institution_id, user_id, position) VALUES (?, ?, ?)',
                'iis', 910001, 910004, 'cross-tenant staff'
            )
        );

        $this->assertFalse($result, 'Institution staff cannot reference a user from another institution');
    }

    public function test_assignment_teacher_must_belong_to_the_course_institution(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                'INSERT INTO assignments (course_id, teacher_id, title) VALUES (?, ?, ?)',
                'iis', 920001, 910004, 'cross-tenant assignment teacher'
            )
        );

        $this->assertFalse($result, 'Assignment teacher must share the course institution');
    }

    public function test_attendance_teacher_must_belong_to_the_course_institution(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                'INSERT INTO attendance (student_id, course_id, teacher_id, date, status)
                 VALUES (?, ?, ?, CURRENT_DATE + 2, ?)',
                'iiis', 910003, 920001, 910004, 'present'
            )
        );

        $this->assertFalse($result, 'Attendance teacher must share the course institution');
    }

    public function test_quiz_attempt_student_must_belong_to_the_quiz_institution(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                "INSERT INTO quiz_attempts
                    (student_id, quiz_id, answers_json, score, max_score, percentage, passed)
                 VALUES (?, ?, '{}'::jsonb, 0, 10, 0, FALSE)",
                'ii', 910004, 950001
            )
        );

        $this->assertFalse($result, 'Quiz attempts cannot be attributed to a student from another institution');
    }

    public function test_institution_delete_cannot_turn_its_courses_into_global_courses(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query('DELETE FROM institutions WHERE institution_id=?', 'i', 910001)
        );

        $this->assertFalse($result, 'Institution deletion must be restricted while institution-owned courses exist');

        $course = TenantContext::as(910001, fn() =>
            $this->db->fetchOne('SELECT institution_id FROM courses WHERE course_id=?', 'i', 920001)
        );
        $this->assertSame(910001, (int)$course['institution_id']);
    }

    public function test_reporting_views_apply_tenant_filter_and_hide_private_cache_tables(): void
    {
        $tenantA = TenantContext::as(910001, fn() => [
            'institutions' => $this->db->fetchAll(
                'SELECT institution_id FROM mv_institution_stats WHERE institution_id IN (?, ?) ORDER BY institution_id',
                'ii', 910001, 910002
            ),
            'progress' => $this->db->fetchAll(
                'SELECT student_id FROM mv_student_progress WHERE student_id IN (?, ?) ORDER BY student_id',
                'ii', 910003, 910004
            ),
            'attendance' => $this->db->fetchAll(
                'SELECT student_id FROM mv_attendance_summary WHERE student_id IN (?, ?) ORDER BY student_id',
                'ii', 910003, 910004
            ),
            'quiz_performance' => $this->db->fetchAll(
                'SELECT quiz_id FROM mv_quiz_performance WHERE quiz_id IN (?, ?) ORDER BY quiz_id',
                'ii', 950001, 950002
            ),
        ]);

        $this->assertSame([910001], array_map('intval', array_column($tenantA['institutions'], 'institution_id')));
        $this->assertSame([910003], array_map('intval', array_column($tenantA['progress'], 'student_id')));
        $this->assertSame([910003], array_map('intval', array_column($tenantA['attendance'], 'student_id')));
        $this->assertSame([950001], array_map('intval', array_column($tenantA['quiz_performance'], 'quiz_id')));

        $cachePrivilege = $this->db->fetchOne(
            "SELECT has_table_privilege(current_user, 'public.mv_institution_stats_cache', 'SELECT') AS can_read"
        );
        $this->assertFalse(filter_var($cachePrivilege['can_read'], FILTER_VALIDATE_BOOLEAN));
    }

    public function test_regular_student_view_uses_callers_user_rls_policy(): void
    {
        $rows = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT student_id FROM v_students WHERE student_id IN (?, ?) ORDER BY student_id',
                'ii', 910003, 910004
            )
        );

        $this->assertSame([910003], array_map('intval', array_column($rows, 'student_id')));
    }


    public function test_mfa_secrets_are_scoped_to_session_user_and_auth_role_context(): void
    {
        $_SESSION['user_id'] = 910003;
        $visible = TenantContext::as(910001, fn() =>
            $this->db->fetchAll(
                'SELECT user_id FROM user_mfa_secrets WHERE user_id IN (?, ?) ORDER BY user_id',
                'ii', 910003, 910004
            )
        );

        $this->assertSame([910003], array_map('intval', array_column($visible, 'user_id')));
        $this->assertSame('JBSWY3DPEHPK3PXP', AuthDatabase::fetchMfaSecret(910003));
        $this->assertSame('KRSXG5DSNFXGOIDB', AuthDatabase::fetchMfaSecret(910004));
    }

    public function test_mfa_pending_tokens_are_not_directly_accessible_to_app_or_auth_roles(): void
    {
        $privileges = $this->db->fetchOne(
            "SELECT
                has_table_privilege('ruya_app', 'public.mfa_pending_sessions', 'SELECT') AS app_can_read,
                has_table_privilege('ruya_app', 'public.mfa_pending_sessions', 'INSERT') AS app_can_insert,
                has_table_privilege('ruya_auth', 'public.mfa_pending_sessions', 'SELECT') AS auth_can_read,
                has_table_privilege('ruya_auth', 'public.mfa_pending_sessions', 'INSERT') AS auth_can_insert,
                has_sequence_privilege('ruya_auth', 'public.password_resets_id_seq', 'USAGE') AS auth_can_use_reset_sequence"
        );

        $this->assertFalse(filter_var($privileges['app_can_read'], FILTER_VALIDATE_BOOLEAN));
        $this->assertFalse(filter_var($privileges['app_can_insert'], FILTER_VALIDATE_BOOLEAN));
        $this->assertFalse(filter_var($privileges['auth_can_read'], FILTER_VALIDATE_BOOLEAN));
        $this->assertFalse(filter_var($privileges['auth_can_insert'], FILTER_VALIDATE_BOOLEAN));
        $this->assertTrue(filter_var($privileges['auth_can_use_reset_sequence'], FILTER_VALIDATE_BOOLEAN));

        $_SESSION['user_id'] = 910003;
        $updated = TenantContext::as(910001, fn() =>
            $this->db->query(
                'UPDATE users SET mfa_enabled = TRUE WHERE user_id = ?',
                'i',
                910003
            )
        );
        $this->assertNotFalse($updated);

        $token = bin2hex(random_bytes(32));
        AuthDatabase::createMfaPendingSession(910003, $token, '127.0.0.1');
        $this->assertSame(910003, AuthDatabase::consumeMfaPendingSession($token));
        $this->assertNull(AuthDatabase::consumeMfaPendingSession($token));
    }

    public function test_mfa_backup_code_is_consumed_once_by_auth_role(): void
    {
        $hash = str_repeat('a', 64);
        $this->assertTrue(AuthDatabase::consumeMfaBackupCode(910003, $hash));
        $this->assertFalse(AuthDatabase::consumeMfaBackupCode(910003, $hash));
    }

    public function test_password_reset_storage_and_lookup_use_auth_role_only(): void
    {
        $tokenHash = hash('sha256', 'tenant-a-password-reset-test');
        AuthDatabase::storePasswordReset(910003, $tokenHash, date('Y-m-d H:i:sP', time() + 300));
        $reset = AuthDatabase::findPasswordReset($tokenHash);

        $this->assertNotNull($reset);
        $this->assertSame(910003, (int)$reset['user_id']);
        $this->assertSame('rls-tenant-a@example.test', $reset['email']);

        $privilege = $this->db->fetchOne(
            "SELECT has_table_privilege('ruya_app', 'public.password_resets', 'SELECT') AS app_can_read"
        );
        $this->assertFalse(filter_var($privilege['app_can_read'], FILTER_VALIDATE_BOOLEAN));
    }

    public function test_grade_teacher_must_belong_to_the_course_institution(): void
    {
        $result = TenantContext::as(910001, fn() =>
            $this->db->query(
                "INSERT INTO grades (student_id, course_id, teacher_id, institution_id, grade_type, score, max_score)
                 VALUES (?, ?, ?, ?, 'exam', ?, ?)",
                'iiiidd', 910003, 920001, 910004, 910001, 90.0, 100.0
            )
        );

        $this->assertFalse($result, 'A grade cannot be attributed to a teacher from a different institution');
    }

    public function test_queue_statistics_view_respects_tenant_rls(): void
    {
        $beforeA = TenantContext::as(910001, fn() =>
            $this->db->fetchOne("SELECT COALESCE((SELECT pending FROM v_queue_stats WHERE queue='low'), 0) AS pending")
        );
        $beforeB = TenantContext::as(910002, fn() =>
            $this->db->fetchOne("SELECT COALESCE((SELECT pending FROM v_queue_stats WHERE queue='low'), 0) AS pending")
        );

        $insertA = TenantContext::as(910001, fn() =>
            $this->db->query(
                "INSERT INTO job_queue (job_class, payload, status, queue, institution_id)
                 VALUES (?, '{}'::jsonb, 'pending', 'low', ?)",
                'si', 'Ruya\\\\Tests\\\\TenantAJob', 910001
            )
        );
        $insertB = TenantContext::as(910002, fn() =>
            $this->db->query(
                "INSERT INTO job_queue (job_class, payload, status, queue, institution_id)
                 VALUES (?, '{}'::jsonb, 'pending', 'low', ?)",
                'si', 'Ruya\\\\Tests\\\\TenantBJob', 910002
            )
        );

        $this->assertNotFalse($insertA);
        $this->assertNotFalse($insertB);

        $afterA = TenantContext::as(910001, fn() =>
            $this->db->fetchOne("SELECT COALESCE((SELECT pending FROM v_queue_stats WHERE queue='low'), 0) AS pending")
        );
        $afterB = TenantContext::as(910002, fn() =>
            $this->db->fetchOne("SELECT COALESCE((SELECT pending FROM v_queue_stats WHERE queue='low'), 0) AS pending")
        );

        $this->assertSame(1, (int)$afterA['pending'] - (int)$beforeA['pending']);
        $this->assertSame(1, (int)$afterB['pending'] - (int)$beforeB['pending']);
    }

}
