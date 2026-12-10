<?php
use Ruya\Tenant\TenantContext;
// =====================================================
// app/Models/CourseModel.php
// =====================================================
require_once __DIR__ . '/BaseModel.php';

class CourseModel extends BaseModel {
    protected string $table      = 'courses';
    protected bool   $tenanted   = true;  // multi-tenant: courses مقيّدة بـ institution
    protected string $pk         = 'course_id';
    protected bool   $softDelete = true; // Phase 5: soft deletes مفعّل

    public function find(int $id): ?array {
        $tenantId = $this->tenantId();
        if ($tenantId === null) return parent::find($id);

        $isStudent = (int)($_SESSION['role_id'] ?? 0) === ROLE_STUDENT;
        $scope = $isStudent
            ? ' AND (institution_id=? OR (institution_id IS NULL AND is_published=TRUE))'
            : ' AND institution_id=?';
        return $this->db->fetchOne(
            "SELECT * FROM courses WHERE course_id=? AND deleted_at IS NULL{$scope} LIMIT 1",
            'ii', $id, $tenantId
        );
    }

    public function allWithInstructor(bool $publishedOnly = false, int $limit = 50, int $offset = 0): array {
        $where = [$publishedOnly ? 'c.is_published=TRUE' : '1=1', 'c.deleted_at IS NULL'];
        $tenantId = $this->tenantId();
        $types = 'ii';
        $params = [$limit, $offset];
        if ($tenantId !== null) {
            if ((int)($_SESSION['role_id'] ?? 0) === ROLE_STUDENT) {
                $where[] = '(c.institution_id=? OR (c.institution_id IS NULL AND c.is_published=TRUE))';
            } else {
                $where[] = 'c.institution_id=?';
            }
            $types = 'iii';
            $params = [$tenantId, $limit, $offset];
        }
        return $this->db->fetchAll(
            "SELECT c.*, u.username as instructor_name,
             c.cached_lesson_count as lesson_count,
             c.cached_enroll_count as enroll_count
             FROM courses c
             JOIN users u ON c.instructor_id=u.user_id
             WHERE " . implode(' AND ', $where) . "
             ORDER BY c.created_at DESC
             LIMIT ? OFFSET ?",
            $types, ...$params
        );
    }

    public function findWithDetails(int $id): ?array {
        $tenantId = $this->tenantId();
        $isStudent = (int)($_SESSION['role_id'] ?? 0) === ROLE_STUDENT;
        $tenantSql = $tenantId !== null
            ? ($isStudent
                ? ' AND (c.institution_id=? OR (c.institution_id IS NULL AND c.is_published=TRUE))'
                : ' AND c.institution_id=?')
            : '';
        $params = $tenantId !== null ? [$id, $tenantId] : [$id];
        $types = $tenantId !== null ? 'ii' : 'i';
        return $this->db->fetchOne(
            "SELECT c.*, u.username as instructor_name, u.email as instructor_email,
             c.cached_lesson_count as lesson_count,
             c.cached_enroll_count as enroll_count
             FROM courses c
             JOIN users u ON c.instructor_id=u.user_id
             WHERE c.course_id=? AND c.deleted_at IS NULL{$tenantSql} LIMIT 1",
            $types, ...$params
        );
    }

    public function invalidateCache(int $id): void
    {
        // Course details are intentionally uncached until tenant-aware
        // invalidation is available across all cache backends.
    }

    public function byInstructor(int $instructorId, int $limit = 50, int $offset = 0): array {
        $tenantId = $this->tenantId();
        $tenantSql = $tenantId !== null ? ' AND c.institution_id=?' : '';
        $params = [$instructorId, $limit, $offset];
        $types = 'iii';
        if ($tenantId !== null) { $params = [$instructorId, $tenantId, $limit, $offset]; $types = 'iiii'; }
        return $this->db->fetchAll(
            "SELECT c.*,
             c.cached_lesson_count as lesson_count,
             c.cached_enroll_count as enroll_count
             FROM courses c
             WHERE c.instructor_id=? AND c.deleted_at IS NULL{$tenantSql}
             ORDER BY c.created_at DESC
             LIMIT ? OFFSET ?",
            $types, ...$params
        );
    }

    public function isOwnedBy(int $courseId, int $instructorId): bool {
        $tenantId = $this->tenantId();
        $tenantSql = $tenantId !== null ? ' AND institution_id=?' : '';
        $params = [$courseId, $instructorId];
        $types = 'ii';
        if ($tenantId !== null) { $params[] = $tenantId; $types .= 'i'; }
        $r = $this->db->fetchOne(
            "SELECT course_id FROM courses WHERE course_id=? AND instructor_id=?{$tenantSql} LIMIT 1",
            $types, ...$params
        );
        return (bool)$r;
    }

    public function setPublished(int $id, bool $published): bool {
        $result = $this->update($id, ['is_published' => (int)$published]);
        if ($result) $this->invalidateCache($id);
        return $result;
    }

    public function enrolledByStudent(int $studentId): array {
        $tenantId = $this->tenantId();
        $progressTenantSql = $tenantId !== null ? ' AND (pc.institution_id=? OR pc.institution_id IS NULL)' : '';
        $enrollmentTenantSql = $tenantId !== null ? ' AND (e.institution_id=? OR (e.institution_id IS NULL AND c.institution_id IS NULL))' : '';
        $params = [$studentId];
        $types = 'i';
        if ($tenantId !== null) { $params[] = $tenantId; $types .= 'i'; }
        $params[] = $studentId;
        $types .= 'i';
        if ($tenantId !== null) { $params[] = $tenantId; $types .= 'i'; }
        return $this->db->fetchAll(
            "SELECT c.*, u.username as instructor_name,
             c.cached_lesson_count as total_lessons,
             COALESCE(prog.done_lessons, 0) as done_lessons,
             e.enrolled_at, e.certificate_issued
             FROM enrollments e
             JOIN courses c ON e.course_id=c.course_id
             JOIN users u ON c.instructor_id=u.user_id
             LEFT JOIN (
                 SELECT l.course_id, COUNT(*) as done_lessons
                 FROM lesson_progress lp
                 JOIN lessons l ON lp.lesson_id=l.lesson_id
                 JOIN courses pc ON pc.course_id=l.course_id
                 WHERE lp.student_id=? AND lp.completed=TRUE{$progressTenantSql}
                 GROUP BY l.course_id
             ) prog ON prog.course_id=c.course_id
             WHERE e.student_id=? AND c.deleted_at IS NULL{$enrollmentTenantSql}
             ORDER BY e.enrolled_at DESC
             LIMIT 200",
            $types, ...$params
        );
    }

    public function availableForStudent(int $studentId, int $limit = 50, int $offset = 0): array {
        $tenantId = $this->tenantId();
        if ($tenantId !== null) {
            return $this->db->fetchAll(
                "SELECT c.course_id, c.title, c.description, c.thumbnail_url,
                 c.price, c.level, c.category, c.is_published, c.created_at,
                 c.cached_lesson_count AS lesson_count,
                 c.cached_enroll_count AS enroll_count,
                 u.username AS instructor_name,
                 e.enrollment_id AS is_enrolled
                 FROM courses c
                 JOIN users u ON c.instructor_id = u.user_id
                 LEFT JOIN enrollments e ON e.course_id=c.course_id
                   AND e.student_id=? AND (e.institution_id=? OR (e.institution_id IS NULL AND c.institution_id IS NULL))
                 WHERE c.is_published=TRUE AND c.deleted_at IS NULL
                   AND (c.institution_id IS NULL OR c.institution_id=?)
                 ORDER BY c.created_at DESC
                 LIMIT ? OFFSET ?",
                'iiiii', $studentId, $tenantId, $tenantId, $limit, $offset
            );
        }

        // Explicit platform-admin/system scope: all published courses.
        return $this->db->fetchAll(
            "SELECT c.course_id, c.title, c.description, c.thumbnail_url,
             c.price, c.level, c.category, c.is_published, c.created_at,
             c.cached_lesson_count AS lesson_count,
             c.cached_enroll_count AS enroll_count,
             u.username AS instructor_name,
             e.enrollment_id AS is_enrolled
             FROM courses c
             JOIN users u ON c.instructor_id = u.user_id
             LEFT JOIN enrollments e ON e.course_id = c.course_id AND e.student_id = ?
             WHERE c.is_published=TRUE AND c.deleted_at IS NULL
             ORDER BY c.created_at DESC
             LIMIT ? OFFSET ?",
            'iii', $studentId, $limit, $offset
        );
    }

}
