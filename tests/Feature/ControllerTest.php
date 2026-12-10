<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;

/**
 * Controller existence + interface tests (no DB)
 */
class ControllerTest extends TestCase
{
    // ── All controllers loadable ───────────────────
    public function test_all_controllers_are_loadable(): void
    {
        $controllers = [
            RUYA_ROOT . '/app/Controllers/BaseController.php',
            RUYA_ROOT . '/app/Controllers/AdminController.php',
            RUYA_ROOT . '/app/Controllers/TeacherController.php',
            RUYA_ROOT . '/app/Controllers/StudentController.php',
            RUYA_ROOT . '/app/Controllers/ParentController.php',
            RUYA_ROOT . '/app/Controllers/InstitutionController.php',
        ];
        foreach ($controllers as $path) {
            $this->assertFileExists($path, "Controller missing: {$path}");
        }
    }

    // ── BaseController helpers ─────────────────────
    public function test_base_controller_ok_returns_correct_structure(): void
    {
        // Instantiate inline to test helper methods
        $base = new class extends \BaseController {
            public function callOk(string $msg): array { return $this->ok($msg); }
            public function callErr(string $msg): array { return $this->err($msg); }
        };

        $ok  = $base->callOk('تم بنجاح');
        $err = $base->callErr('حدث خطأ');

        $this->assertSame('success', $ok['type']);
        $this->assertSame('تم بنجاح', $ok['text']);
        $this->assertSame('error', $err['type']);
        $this->assertSame('حدث خطأ', $err['text']);
    }

    public function test_base_controller_post_int_returns_int(): void
    {
        $_POST['qty'] = '5';
        $base = new class extends \BaseController {
            public function getQty(): int { return $this->postInt('qty'); }
        };
        $this->assertSame(5, $base->getQty());
    }

    public function test_base_controller_is_post(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $base = new class extends \BaseController {
            public function checkPost(): bool { return $this->isPost(); }
        };
        $this->assertFalse($base->checkPost());

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->assertTrue($base->checkPost());
    }

    // ── ParentController interface ─────────────────
    public function test_parent_controller_has_required_methods(): void
    {
        $methods = ['handle', 'getChildren', 'getChildData', 'getChildCourses',
                    'getChildGrades', 'getChildAttendance', 'verifyChild'];
        foreach ($methods as $m) {
            $this->assertTrue(method_exists(\ParentController::class, $m), "Missing: {$m}");
        }
    }

    // ── InstitutionController interface ───────────
    public function test_institution_controller_has_required_methods(): void
    {
        $methods = ['handle', 'getInstitution', 'getInstId', 'getStats', 'getTabData', 'getOverviewData'];
        foreach ($methods as $m) {
            $this->assertTrue(method_exists(\InstitutionController::class, $m), "Missing: {$m}");
        }
    }

    // ── StudentController interface ────────────────
    public function test_student_controller_has_required_methods(): void
    {
        $methods = ['handle', 'getMyCourses', 'getAvailableCourses', 'getStats',
                    'getTabData', 'getMyInstitutions', 'getCertificates'];
        foreach ($methods as $m) {
            $this->assertTrue(method_exists(\StudentController::class, $m), "Missing: {$m}");
        }
    }

    // ── AdminController interface ──────────────────
    public function test_admin_controller_has_required_methods(): void
    {
        $methods = ['handle', 'getStats', 'getAllUsers', 'getAllCourses', 'getTabData'];
        foreach ($methods as $m) {
            $this->assertTrue(method_exists(\AdminController::class, $m), "Missing: {$m}");
        }
    }

    // ── TeacherController interface ────────────────
    public function test_teacher_controller_has_required_methods(): void
    {
        $methods = ['handle', 'getMyCourses', 'getMyStudents', 'getStats', 'getNotes'];
        foreach ($methods as $m) {
            $this->assertTrue(method_exists(\TeacherController::class, $m), "Missing: {$m}");
        }
    }

    // ── No DB calls in view files ──────────────────
    public function test_view_files_have_no_direct_db_calls(): void
    {
        $views = [
            'admin_page.php', 'teacher_page.php', 'student_page.php',
            'parent_page.php', 'institution_page.php',
        ];
        foreach ($views as $view) {
            $path = RUYA_ROOT . '/' . $view;
            if (!file_exists($path)) continue;
            $content = file_get_contents($path);
            $this->assertStringNotContainsString(
                '$db->fetchAll(',
                $content,
                "View {$view} contains direct DB call"
            );
            $this->assertStringNotContainsString(
                '$db->fetchOne(',
                $content,
                "View {$view} contains direct DB call"
            );
        }
    }
}
