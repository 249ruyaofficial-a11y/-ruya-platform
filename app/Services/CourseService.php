<?php
// =====================================================
// app/Services/CourseService.php
//
// Service Layer بين TeacherController / StudentController
// والـ CourseModel.
//
// المسؤوليات:
//   - تطبيق Business Logic (التحقق، القواعد)
//   - إطلاق الأحداث عبر EventDispatcher
//   - إبقاء الـ Controllers خفيفة (thin controllers)
//
// الاستخدام:
//   $service = new CourseService(new CourseModel(), Database::getInstance());
//   $result  = $service->createCourse($instructorId, $data);
// =====================================================
namespace Ruya\App\Services;

use Ruya\Core\Database;
use Ruya\Core\EventDispatcher;
use Ruya\Core\Logger;
use Ruya\Core\Auth;
use Ruya\Tenant\TenantContext;
use CourseModel; // alias من aliases.php

class CourseService
{
    public function __construct(
        private CourseModel $courses,
        private Database    $db,
    ) {}

    // ─── Create Course ────────────────────────────────

    /**
     * @param int   $instructorId  user_id للمعلم الحالي
     * @param array $data  {title, description, category, level, price,
     *                      duration_hours, certificate_enabled, institution_id}
     * @return array{success:bool, message:string, course_id:int|null}
     */
    public function createCourse(int $instructorId, array $data): array
    {
        // ── Validation ───────────────────────────────
        $title = trim($data['title'] ?? '');
        if (!$title) {
            return $this->fail('عنوان الكورس مطلوب');
        }
        if (mb_strlen($title) > 200) {
            return $this->fail('عنوان الكورس طويل جداً (الحد 200 حرف)');
        }

        $desc   = trim($data['description'] ?? '');
        $cat    = trim($data['category']    ?? '');
        $level  = in_array($data['level'] ?? '', ['مبتدئ', 'متوسط', 'متقدم'])
            ? $data['level'] : 'مبتدئ';
        $price  = max(0, (float)($data['price']          ?? 0));
        $hours  = max(0, (float)($data['duration_hours'] ?? 0));
        $cert   = (int)(bool)($data['certificate_enabled'] ?? false);
        $instId = ($data['institution_id'] ?? null) ? (int)$data['institution_id'] : null;

        // ── Persist ──────────────────────────────────
        $courseId = $this->courses->create([
            'instructor_id'       => $instructorId,
            'institution_id'      => $instId,
            'title'               => $title,
            'description'         => $desc,
            'category'            => $cat,
            'level'               => $level,
            'price'               => $price,
            'duration_hours'      => $hours,
            'certificate_enabled' => $cert,
            'is_published'        => 0,
        ]);

        if (!$courseId) {
            return $this->fail('فشل حفظ الكورس في قاعدة البيانات');
        }

        // ── Audit (legacy - يظل كـ fallback) ────────
        Auth::logActivity('add_course', 'course', $courseId);

        // ── Event ────────────────────────────────────
        EventDispatcher::dispatch('course.created', [
            'course_id'      => $courseId,
            'instructor_id'  => $instructorId,
            'title'          => $title,
            'institution_id' => $instId,
        ]);

        return $this->ok('✅ تم إضافة الكورس بنجاح', $courseId);
    }

    // ─── Add Lesson ───────────────────────────────────

    /**
     * @param int   $instructorId  للتحقق من الملكية
     * @param array $data  {course_id, lesson_title, lesson_type, video_url,
     *                      content, duration_min, is_preview}
     */
    public function addLesson(int $instructorId, array $data): array
    {
        $cid   = (int)($data['course_id']    ?? 0);
        $title = trim($data['lesson_title'] ?? '');
        $type  = in_array($data['lesson_type'] ?? '', ['video','audio','reading','file','quiz','assignment','live'])
            ? $data['lesson_type'] : 'video';

        if (!$cid)   return $this->fail('معرّف الكورس مطلوب');
        if (!$title) return $this->fail('عنوان الدرس مطلوب');
        if (mb_strlen($title) > 200) return $this->fail('عنوان الدرس طويل جداً');

        if (!$this->courses->isOwnedBy($cid, $instructorId)) {
            return $this->fail('ليس لديك صلاحية على هذا الكورس');
        }

        $lessonId = $this->db->insert(
            "INSERT INTO lessons (course_id, title, type, video_url, content, duration_min, is_preview)
             VALUES (?,?,?,?,?,?,?)",
            'issssii',
            $cid,
            $title,
            $type,
            substr(trim($data['video_url'] ?? ''), 0, 500),
            $data['content'] ?? '',
            max(0, (int)($data['duration_min'] ?? 0)),
            (int)(bool)($data['is_preview']   ?? false),
        );

        // إبطال cache تفاصيل الكورس
        $this->courses->invalidateCache($cid);

        EventDispatcher::dispatch('lesson.created', [
            'lesson_id'     => $lessonId,
            'course_id'     => $cid,
            'instructor_id' => $instructorId,
            'title'         => $title,
            'type'          => $type,
        ]);

        return $this->ok('✅ تم إضافة الدرس');
    }

    // ─── Toggle Publish ───────────────────────────────

    public function togglePublish(int $instructorId, int $courseId, bool $publish): array
    {
        if (!$this->courses->isOwnedBy($courseId, $instructorId)) {
            return $this->fail('ليس لديك صلاحية على هذا الكورس');
        }

        // التحقق: لا يمكن نشر كورس بدون دروس
        if ($publish) {
            $lessonCount = $this->db->count(
                'SELECT COUNT(*) c FROM lessons WHERE course_id=? AND deleted_at IS NULL',
                'i', $courseId
            );
            if ($lessonCount === 0) {
                return $this->fail('لا يمكن نشر كورس بدون دروس — أضف درساً أولاً');
            }
        }

        $this->db->query(
            'UPDATE courses SET is_published=? WHERE course_id=? AND instructor_id=? AND institution_id=?',
            'iiii', (int)$publish, $courseId, $instructorId, TenantContext::require()
        );

        $this->courses->invalidateCache($courseId);

        EventDispatcher::dispatch($publish ? 'course.published' : 'course.unpublished', [
            'course_id'     => $courseId,
            'instructor_id' => $instructorId,
        ]);

        return $this->ok($publish ? '✅ تم نشر الكورس' : '⚙️ تم تحويله لمسودة');
    }

    // ─── Enroll Student ───────────────────────────────

    /**
     * تسجيل طالب في كورس — يُستدعى من StudentController.
     */
    public function enrollStudent(int $studentId, int $courseId): array
    {
        if ($studentId <= 0 || $studentId !== (int)($_SESSION['user_id'] ?? 0)) {
            return $this->fail('لا يمكنك التسجيل نيابةً عن مستخدم آخر');
        }
        $course = $this->courses->find($courseId);
        if (!$course || !$course['is_published']) {
            return $this->fail('الكورس غير متاح');
        }

        // Enrollment is tenant-bound even when the course is a public/global
        // catalogue item. Public courses may be enrolled in from any tenant,
        // but the enrollment row is recorded under the authenticated tenant.
        try {
            $tenantId = TenantContext::require();
        } catch (\RuntimeException) {
            return $this->fail('تعذّر تحديد المؤسسة الحالية');
        }
        if ($course['institution_id'] !== null && (int)$course['institution_id'] !== $tenantId) {
            Logger::warning('Cross-institution enrollment attempt', [
                'student_id' => $studentId, 'course_id' => $courseId,
                'course_inst' => $course['institution_id'], 'student_inst' => $tenantId,
            ]);
            return $this->fail('لا يمكنك التسجيل في كورس من مؤسسة أخرى');
        }

        try {
            $this->db->transaction(function () use ($studentId, $courseId, $tenantId) {
                // Advisory lock ضد race conditions
                $this->db->query('SELECT pg_advisory_xact_lock(?,?)', 'ii', $studentId, $courseId);
                $this->db->query(
                    'INSERT INTO enrollments (student_id, course_id, institution_id) VALUES (?,?,?)
                     ON CONFLICT DO NOTHING',
                    'iii', $studentId, $courseId, $tenantId
                );
            });
        } catch (\Throwable $e) {
            Logger::error('CourseService::enrollStudent failed', [
                'student_id' => $studentId,
                'course_id'  => $courseId,
                'error'      => $e->getMessage(),
            ]);
            return $this->fail('فشل التسجيل. حاول مرة أخرى.');
        }

        Auth::logActivity('enroll_course', 'course', $courseId);

        EventDispatcher::dispatch('course.enrolled', [
            'student_id'     => $studentId,
            'course_id'      => $courseId,
            'course_title'   => $course['title'],
            'institution_id' => $tenantId,
            'payment_status' => ($course['price'] > 0) ? 'pending' : 'free',
        ]);

        return $this->ok('🎉 تم التسجيل في الكورس بنجاح', $courseId);
    }

    // ─── Helpers ─────────────────────────────────────

    private function ok(string $message, ?int $id = null): array
    {
        return ['success' => true, 'message' => $message, 'id' => $id];
    }

    private function fail(string $message): array
    {
        return ['success' => false, 'message' => $message, 'id' => null];
    }
}
