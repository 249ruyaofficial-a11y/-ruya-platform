<?php
namespace Ruya\Tests\Feature;

use Ruya\Tests\Support\TestCase;

/**
 * RoutesTest — يتحقق أن كل صفحة لها Controller جاهز
 * وأن الـ Strangler Fig مكتمل بشكل صحيح.
 */
class RoutesTest extends TestCase
{
    // ── Controllers existence ──────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('controllerProvider')]
    public function test_controller_file_exists(string $path): void
    {
        $this->assertFileExists(RUYA_ROOT . $path,
            "Controller مفقود: $path");
    }

    public static function controllerProvider(): array
    {
        return [
            ['/app/Controllers/AdminController.php'],
            ['/app/Controllers/StudentController.php'],
            ['/app/Controllers/TeacherController.php'],
            ['/app/Controllers/ParentController.php'],
            ['/app/Controllers/InstitutionController.php'],
        ];
    }

    // ── index() method existence ───────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('indexMethodProvider')]
    public function test_controller_has_index_method(string $class): void
    {
        $this->assertTrue(
            method_exists($class, 'index'),
            "$class يجب أن يمتلك index() method (Strangler Fig)"
        );
    }

    public static function indexMethodProvider(): array
    {
        return [
            [\AdminController::class],
            [\StudentController::class],
            [\TeacherController::class],
            [\ParentController::class],
            [\InstitutionController::class],
        ];
    }

    // ── View files exist ───────────────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('viewFileProvider')]
    public function test_view_file_exists(string $path): void
    {
        $this->assertFileExists(RUYA_ROOT . $path,
            "View file مفقودة: $path");
    }

    public static function viewFileProvider(): array
    {
        return [
            ['/views/partials/head.php'],
            ['/views/partials/header.php'],
            ['/views/partials/flash.php'],
            ['/views/partials/footer.php'],
            ['/admin_page.php'],
            ['/student_page.php'],
            ['/teacher_page.php'],
            ['/parent_page.php'],
            ['/institution_page.php'],
        ];
    }

    // ── View files are view-only ───────────────────

    #[\PHPUnit\Framework\Attributes\DataProvider('pageFileProvider')]
    public function test_page_file_has_no_direct_db_queries(string $path): void
    {
        $content = file_get_contents(RUYA_ROOT . $path);

        // الـ view يجب ألا يحتوي على DB queries مباشرة
        $this->assertStringNotContainsString(
            '->query(', $content,
            "$path يجب ألا يحتوي على DB queries مباشرة (Strangler Fig)"
        );
        $this->assertStringNotContainsString(
            '->fetchOne(', $content,
            "$path يجب ألا يحتوي على fetchOne() مباشرة"
        );
        $this->assertStringNotContainsString(
            '->fetchAll(', $content,
            "$path يجب ألا يحتوي على fetchAll() مباشرة"
        );
    }

    public static function pageFileProvider(): array
    {
        return [
            ['/admin_page.php'],
            ['/student_page.php'],
            ['/parent_page.php'],
            ['/institution_page.php'],
            ['/teacher_page.php'],
        ];
    }

    // ── Routes file structure ──────────────────────

    public function test_routes_file_exists(): void
    {
        $this->assertFileExists(RUYA_ROOT . '/src/Router/routes.php');
    }

    public function test_routes_use_controller_dispatch_not_require(): void
    {
        $routes = file_get_contents(RUYA_ROOT . '/src/Router/routes.php');

        // الصفحات الرئيسية يجب أن تستخدم [Controller::class, 'index']
        $this->assertStringContainsString('AdminController::class', $routes,
            'admin route يجب أن يستخدم Controller dispatch');
        $this->assertStringContainsString('StudentController::class', $routes);
        $this->assertStringContainsString('TeacherController::class', $routes);
        $this->assertStringContainsString('ParentController::class', $routes);
        $this->assertStringContainsString('InstitutionController::class', $routes);
    }
}
