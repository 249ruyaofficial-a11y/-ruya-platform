<?php
// =====================================================
// GET /api/v1/auth/me
// =====================================================
require_once __DIR__ . '/../api_bootstrap.php';

$request->requireMethod('GET');
$user = api_auth();

$db    = Database::getInstance();
$stats = [];

if ($user['role_id'] == ROLE_STUDENT) {
    // PostgreSQL: 3 COUNT queries → 1 query باستخدام FILTER
    $row = $db->fetchOne(
        "SELECT
         COUNT(DISTINCT e.enrollment_id)                                    AS enrolled_courses,
         COUNT(DISTINCT lp.lesson_id) FILTER (WHERE lp.completed = TRUE)   AS completed_lessons,
         COUNT(DISTINCT cert.certificate_id)                                AS certificates
         FROM users u
         LEFT JOIN enrollments    e    ON e.student_id    = u.user_id
         LEFT JOIN lesson_progress lp  ON lp.student_id   = u.user_id
         LEFT JOIN certificates   cert ON cert.student_id = u.user_id
         WHERE u.user_id = ?",
        'i', $user['user_id']
    );
    $stats = $row ?? ['enrolled_courses' => 0, 'completed_lessons' => 0, 'certificates' => 0];
} elseif ($user['role_id'] == ROLE_TEACHER) {
    // PostgreSQL: 2 COUNT queries → 1 query
    $row = $db->fetchOne(
        "SELECT
         COUNT(DISTINCT c.course_id)     AS courses,
         COUNT(DISTINCT e.student_id)    AS students
         FROM courses c
         LEFT JOIN enrollments e ON e.course_id = c.course_id
         WHERE c.instructor_id = ?",
        'i', $user['user_id']
    );
    $stats = $row ?? ['courses' => 0, 'students' => 0];
}

ApiResponse::ok([
    'id'         => $user['user_id'],
    'username'   => $user['username'],
    'email'      => $user['email'],
    'role'       => $user['role_name'],
    'role_id'    => $user['role_id'],
    'avatar'     => $user['avatar_url'] ?? null,
    'last_login' => $user['last_login'] ?? null,
    'stats'      => $stats,
]);
